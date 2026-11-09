<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\WeatherApiService;
use App\Tests\Support\InMemoryTrackingStore;
use App\Tests\Support\SimulatedWeatherProvider;
use App\Weather\Tracking\WeatherApiTracker;
use App\Weather\Tracking\WeatherTrackingException;
use App\Weather\Tracking\WeatherTrackingStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

final class WeatherApiTrackingTest extends TestCase
{
    private InMemoryTrackingStore $store;
    private ArrayAdapter $cache;
    private WeatherApiTracker $tracker;
    private LockFactory $locks;

    protected function setUp(): void
    {
        $this->store = new InMemoryTrackingStore();
        $this->cache = new ArrayAdapter();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->tracker = new WeatherApiTracker($this->store, $this->locks, $this->cache, new NullLogger());
    }

    public function testEveryPhysicalCallIsReservedBeforeHttpAndCacheHitsConsumeNothing(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertCount(1, $this->store->attempts);
            self::assertSame(0, $options['max_redirects']);
            return new MockResponse('{"daily":{"data":[{"day":"2026-11-08"}]}}');
        });
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        self::assertSame($api->getWeatherData('Nancy'), $api->getWeatherData('Nancy'));
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame(['daily'], array_column($this->store->attempts, 'endpoint'));
        self::assertSame(['succeeded'], array_column($this->store->attempts, 'status'));
        self::assertSame(['succeeded'], array_column($this->store->refreshes, 'status'));
    }

    public function testCityCachesAreIndependentAndFavoritesCanReplayWithoutNewCalls(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"daily":{"data":[{"day":"2026-11-09","temperature":10}]}}'),
            new MockResponse('{"daily":{"data":[{"day":"2026-11-09","temperature":15}]}}'),
        ]);
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $epinal = $api->getWeatherData('Épinal');
        $lyon = $api->getWeatherData('Lyon');
        self::assertNotSame($epinal, $lyon);
        self::assertSame($epinal, $api->getWeatherData('épinal'));
        self::assertSame($lyon, $api->getWeatherData('Lyon'));
        self::assertSame(2, $http->getRequestsCount());
        self::assertCount(2, $this->store->attempts);
    }

    public function testExpiredForecastFallsBackToLastSuccessWithoutChangingAcquisitionDate(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"daily":{"data":[{"day":"2026-11-09"}]},"fetchedAt":"2026-11-09T00:00:00Z"}'),
            new MockResponse('{}', ['http_code' => 503]),
        ]);
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $first = $api->getWeatherCoord(0.0, 0.0);
        $this->cache->delete('weather_coords_0_0');
        $fallback = $api->getWeatherCoord(0.0, 0.0);
        self::assertTrue($fallback['stale']);
        self::assertSame($first['fetchedAt'], $fallback['fetchedAt']);
        self::assertSame($fallback, $api->getWeatherCoord(0.0, 0.0));
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testExpiredForecastRemainsAvailableWhenQuotaLedgerFails(): void
    {
        $http = new MockHttpClient(new MockResponse('{"daily":{"data":[{"day":"2026-11-09"}]}}'));
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $api->getWeatherCoord(0.0, 0.0);
        $this->cache->delete('weather_coords_0_0');
        $this->store->unavailable = true;
        self::assertTrue($api->getWeatherCoord(0.0, 0.0)['stale']);
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testForecastSurvivesAdapterRestartAndIsFreshForAtLeastAnHour(): void
    {
        $namespace = 'weather_test_'.bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir().'/'.$namespace;
        $cache = new FilesystemAdapter($namespace, 0, $directory);
        $http = new MockHttpClient(new MockResponse('{"daily":{"data":[{"day":"2026-11-09"}]}}'));
        try {
            $expected = (new WeatherApiService($http, $cache, geocodingService: new \App\Tests\Support\FixtureCityResolver()))->getWeatherCoord(0.0, 0.0);
            $restartedCache = new FilesystemAdapter($namespace, 0, $directory);
            $offline = new MockHttpClient([]);
            self::assertSame($expected, (new WeatherApiService($offline, $restartedCache, geocodingService: new \App\Tests\Support\FixtureCityResolver()))->getWeatherCoord(0.0, 0.0));
            self::assertSame(0, $offline->getRequestsCount());
            $metadata = $restartedCache->getItem('weather_coords_0_0')->getMetadata();
            self::assertGreaterThan(time() + 3600, $metadata['expiry']);
        } finally {
            $cache->clear();
        }
    }

    public function testQuotaExhaustionBetweenDailyAndHourlyStopsTheSecondCall(): void
    {
        $this->store->limit = 1;
        $http = new MockHttpClient(new MockResponse('{"daily":{"data":[{"day":"2026-11-09"}]}}'));
        $api = new WeatherApiService($http, $this->cache, $this->tracker);
        $api->getWeatherCoord(1.0, 2.0);
        $this->expectExceptionMessage('quota_exhausted');
        try { $api->getSection(\App\Weather\Meteosource\WeatherEndpoint::Hourly, 1.0, 2.0); }
        finally { self::assertSame(1, $http->getRequestsCount()); self::assertCount(1, $this->store->attempts); }
    }

    /** @return iterable<string, array{int}> */
    public static function failures(): iterable
    {
        yield 'unauthorized' => [401];
        yield 'forbidden' => [403];
        yield 'not found' => [404];
        yield 'rate limited' => [429];
        yield 'provider unavailable' => [503];
    }

    #[DataProvider('failures')]
    public function testHttpErrorsAreRecordedWithoutRetryOrRefund(int $status): void
    {
        $http = new MockHttpClient(new MockResponse('{"error":"synthetic"}', ['http_code' => $status, 'response_headers' => ['retry-after: 60']]));
        try {
            (new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver()))->getWeatherCoord(0.0, 0.0);
            self::fail('Expected an HTTP error.');
        } catch (HttpExceptionInterface $error) {
            self::assertSame($status, $error->getResponse()->getStatusCode());
            self::assertSame(['60'], $error->getResponse()->getHeaders(false)['retry-after']);
        }
        self::assertSame(1, $http->getRequestsCount());
        self::assertCount(1, $this->store->attempts);
        self::assertSame('http_'.$status, $this->store->attempts[0]['error_code']);
        self::assertSame($status, $this->store->attempts[0]['http_status']);
    }

    public function testTransportFailureRemainsConsumed(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('Synthetic timeout');
        });
        $this->expectException(TransportException::class);
        try {
            (new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver()))->getWeatherCoord(0.0, 0.0);
        } finally {
            self::assertCount(1, $this->store->attempts);
            self::assertSame('transport_error', $this->store->attempts[0]['error_code']);
            self::assertNull($this->store->attempts[0]['http_status']);
        }
    }

    /** @return iterable<string, array{?string}> */
    public static function retryAfterValues(): iterable
    {
        yield 'seconds' => ['120'];
        yield 'HTTP date' => [gmdate('D, d M Y H:i:s \G\M\T', time() + 120)];
        yield 'missing header' => [null];
    }

    #[DataProvider('retryAfterValues')]
    public function testRetryAfterPreventsAnotherPhysicalAttempt(?string $retryAfter): void
    {
        $http = new MockHttpClient(new MockResponse('{}', ['http_code' => 429, 'response_headers' => $retryAfter === null ? [] : ['retry-after: '.$retryAfter]]));
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        try {
            $api->getWeatherCoord(0.0, 0.0);
        } catch (HttpExceptionInterface) {
        }
        $this->expectExceptionMessage('provider_rate_limited');
        try {
            $api->getWeatherCoord(1.0, 0.0);
        } finally {
            self::assertSame(1, $http->getRequestsCount());
            self::assertCount(1, $this->store->attempts);
        }
    }

    public function testInvalidJsonIsRecorded(): void
    {
        $http = new MockHttpClient(new MockResponse('{invalid'));
        $this->expectException(\Exception::class);
        try {
            (new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver()))->getWeatherData('Nancy');
        } finally {
            self::assertSame('invalid_json', $this->store->attempts[0]['error_code']);
        }
    }

    public function testIdempotencyReplaysWithoutHttpEvenAfterForecastCacheEviction(): void
    {
        $http = new MockHttpClient(new MockResponse('{"daily":{"data":[{"day":"2026-11-08"}]}}'));
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $result = $api->getWeatherCoord(0.0, 0.0, 'operation-1', 'scheduler');
        $this->cache->delete('weather_coords_0_0');
        self::assertSame($result, $api->getWeatherCoord(0.0, 0.0, 'operation-1', 'scheduler'));
        self::assertSame(1, $http->getRequestsCount());
        self::assertCount(1, $this->store->refreshes);
    }

    public function testIdempotencyKeyCannotBeReusedForAnotherLocation(): void
    {
        $http = new MockHttpClient(new MockResponse('{"daily":[]}'));
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $api->getWeatherCoord(0.0, 0.0, 'operation-1');
        $this->expectExceptionMessage('idempotency_conflict');
        try {
            $api->getWeatherCoord(1.0, 0.0, 'operation-1');
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testFailedIdempotentOperationIsNotRetried(): void
    {
        $http = new MockHttpClient(new MockResponse('{}', ['http_code' => 503]));
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        try {
            $api->getWeatherCoord(0.0, 0.0, 'operation-1');
        } catch (HttpExceptionInterface) {
        }
        $this->expectExceptionMessage('refresh_previously_failed');
        try {
            $api->getWeatherCoord(0.0, 0.0, 'operation-1');
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testMissingReplayResultCannotTriggerAnotherProviderCall(): void
    {
        $http = new MockHttpClient(new MockResponse('{"daily":[]}'));
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $api->getWeatherCoord(0.0, 0.0, 'operation-1');
        $this->cache->clear();
        $this->expectExceptionMessage('refresh_result_unavailable');
        try {
            $api->getWeatherCoord(0.0, 0.0, 'operation-1');
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testConcurrentLocationRefreshIsRejectedBeforeSqlOrHttp(): void
    {
        $lock = $this->locks->createLock('weather-refresh-'.hash('sha256', 'coordinates:0,0'));
        self::assertTrue($lock->acquire());
        $http = new MockHttpClient([]);
        $this->expectExceptionMessage('refresh_in_progress');
        try {
            (new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver()))->getWeatherCoord(0.0, 0.0);
        } finally {
            self::assertSame(0, $http->getRequestsCount());
            self::assertCount(0, $this->store->refreshes);
            $lock->release();
        }
    }

    public function testCacheStillWorksWhenLedgerIsUnavailableButMissFailsClosed(): void
    {
        $http = new MockHttpClient(new MockResponse('{"daily":[]}'));
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $expected = $api->getWeatherCoord(0.0, 0.0);
        $this->store->unavailable = true;
        self::assertSame($expected, $api->getWeatherCoord(0.0, 0.0));
        $this->expectExceptionMessage('storage_unavailable');
        try {
            $api->getWeatherCoord(1.0, 0.0);
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testLocalSimulationDoesNotRecordRapidApiConsumption(): void
    {
        $provider = new SimulatedWeatherProvider();
        self::assertCount(7, $provider->getWeatherByCity('Nancy', 'simulation-1', 'demo')['data']);
        self::assertCount(7, $provider->getWeatherByCoordinates(0.0, 0.0, 'simulation-2', 'demo')['data']);
        self::assertSame([], $this->store->attempts);
        self::assertSame([], $this->store->refreshes);
    }

    public function testSameIdempotencyKeyIsScopedToItsRequester(): void
    {
        $http = new MockHttpClient(new MockResponse('{"daily":[]}'));
        $api = new WeatherApiService($http, $this->cache, $this->tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $api->getWeatherCoord(0.0, 0.0, 'operation-1', 'scheduler-a');
        $api->getWeatherCoord(0.0, 0.0, 'operation-1', 'scheduler-b');
        self::assertCount(2, $this->store->refreshes);
        self::assertSame(1, $http->getRequestsCount());
        self::assertCount(1, $this->store->attempts);
    }

    public function testRunningOperationIsNeverRestartedAfterItsLockWasReleased(): void
    {
        $first = true;
        $fetch = static function (string $id) use (&$first): array {
            self::assertTrue($first);
            $first = false;

            return [];
        };
        $this->tracker->refresh('city:Nancy', 'operation-1', 'scheduler', $fetch);
        $id = array_key_first($this->store->refreshes);
        $this->store->refreshes[$id]['status'] = 'running';
        $this->expectExceptionMessage('refresh_in_progress');
        $this->tracker->refresh('city:Nancy', 'operation-1', 'scheduler', $fetch);
    }

    public function testDatabaseReservationFailurePreventsHttp(): void
    {
        $store = $this->createMock(WeatherTrackingStore::class);
        $store->method('beginRefresh')->willReturnCallback(static fn (string $id): array => ['id' => $id, 'status' => 'running', 'request_hash' => 'hash', 'error_code' => null]);
        $store->expects(self::once())->method('reserveAttempt')->willThrowException(new \RuntimeException('Synthetic database outage'));
        $store->expects(self::never())->method('finishAttempt');
        $store->expects(self::once())->method('finishRefresh')->with(self::anything(), 'failed', 'provider_error', self::anything());
        $tracker = new WeatherApiTracker($store, $this->locks, $this->cache, new NullLogger());
        $http = new MockHttpClient([]);
        $this->expectExceptionMessage('Synthetic database outage');
        try {
            (new WeatherApiService($http, $this->cache, $tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver()))->getWeatherCoord(0.0, 0.0);
        } finally {
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    public function testFailedAttemptFinalizationStopsTheNextPhysicalCall(): void
    {
        $store = $this->createMock(WeatherTrackingStore::class);
        $store->method('beginRefresh')->willReturnCallback(static fn (string $id): array => ['id' => $id, 'status' => 'running', 'request_hash' => 'hash', 'error_code' => null]);
        $store->expects(self::once())->method('reserveAttempt')->willReturn('attempt-1');
        $store->expects(self::once())->method('finishAttempt')->willThrowException(new \RuntimeException('Synthetic write failure'));
        $store->expects(self::once())->method('finishRefresh')->with(self::anything(), 'failed', 'provider_error', self::anything());
        $tracker = new WeatherApiTracker($store, $this->locks, $this->cache, new NullLogger());
        $http = new MockHttpClient(new MockResponse('[{"place_id":"synthetic"}]'));
        $this->expectExceptionMessage('Synthetic write failure');
        try {
            (new WeatherApiService($http, $this->cache, $tracker, geocodingService: new \App\Tests\Support\FixtureCityResolver()))->getWeatherData('Nancy');
        } finally {
            self::assertSame(1, $http->getRequestsCount());
        }
    }
}
