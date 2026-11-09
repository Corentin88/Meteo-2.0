<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\GeocodingService;
use App\Service\InputValidationService;
use App\Service\WeatherApiService;
use App\Service\WeatherRetrievalService;
use App\Tests\Support\InMemoryTrackingStore;
use App\Weather\Meteosource\InvalidWeatherDataException;
use App\Weather\Meteosource\MeteosourceNormalizer;
use App\Weather\Meteosource\MeteosourceRapidApiProvider;
use App\Weather\Tracking\WeatherApiTracker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

final class MeteosourceRapidApiProviderTest extends TestCase
{
    private InMemoryTrackingStore $store;
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->store = new InMemoryTrackingStore();
        $this->cache = new ArrayAdapter();
    }

    private function provider(MockHttpClient $http, bool $enabled = true): MeteosourceRapidApiProvider
    {
        $tracker = new WeatherApiTracker($this->store, new LockFactory(new InMemoryStore()), $this->cache, new NullLogger());
        $api = new WeatherApiService($http, $this->cache, $tracker, new MeteosourceNormalizer(), $enabled, geocodingService: new \App\Tests\Support\FixtureCityResolver());
        $geocoding = new GeocodingService(new MockHttpClient(static function (): never {
            throw new TransportException('Synthetic geocoding outage');
        }));

        return new MeteosourceRapidApiProvider(new WeatherRetrievalService($api, $geocoding, new NullLogger()), new InputValidationService());
    }

    public function testCityForecastUsesTrackingCacheAndStablePlaceId(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame(10.0, (float) $options['timeout']);
            self::assertSame(15.0, (float) $options['max_duration']);
            self::assertCount(1, $this->store->attempts);
            self::assertSame('https://ai-weather-by-meteosource.p.rapidapi.com/daily?lat=1&lon=2&language=fr&units=metric', $url);
            return new MockResponse(json_encode(MeteosourceNormalizerTest::fixture(), JSON_THROW_ON_ERROR));
        });
        $provider = $this->provider($http);
        $first = $provider->getWeatherByCity(" L'Haÿ-les-Roses ", 'operation-1');
        self::assertSame($first, $provider->getWeatherByCity("L'Haÿ-les-Roses", 'operation-1'));
        self::assertSame($first, $provider->getWeatherByCity("L'Haÿ-les-Roses"));
        self::assertSame("L'Haÿ-les-Roses", $first['city']);
        self::assertSame(18.0, $first['data'][0]['wind']['speed']);
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame(['succeeded'], array_column($this->store->attempts, 'status'));
    }

    public function testCoordinatesKeepForecastWhenGeocodingFails(): void
    {
        $http = new MockHttpClient(new MockResponse(json_encode(MeteosourceNormalizerTest::fixture(), JSON_THROW_ON_ERROR)));
        $result = $this->provider($http)->getWeatherByCoordinates(0.0, 0.0);
        self::assertSame('Position actuelle', $result['city']);
        self::assertCount(2, $result['data']['daily']['data']);
        self::assertCount(1, $this->store->attempts);
    }

    public function testOneProviderResponseFeedsDailyCurrentHourlyAndAlertsWithoutAnotherCall(): void
    {
        $payload = MeteosourceNormalizerTest::fixture();
        $payload['current'] = ['date' => '2026-11-09T11:00:00Z', 'temperature' => 2];
        $payload['hourly'] = ['data' => [['date' => '2026-11-09T12:00:00Z', 'temperature' => 3]]];
        $payload['alerts'] = ['data' => []];
        $http = new MockHttpClient(new MockResponse(json_encode($payload, JSON_THROW_ON_ERROR)));
        $provider = $this->provider($http);
        $first = $provider->getWeatherByCoordinates(0.0, 0.0);
        self::assertSame($first, $provider->getWeatherByCoordinates(0.0, 0.0));
        self::assertSame(2.0, $first['current']['temperature']);
        self::assertCount(1, $first['hourly']);
        self::assertSame('queried', $first['alertsStatus']);
        self::assertCount(1, $this->store->attempts);
        self::assertSame(1, $http->getRequestsCount());
    }

    /** @return iterable<string, array{int}> */
    public static function httpFailures(): iterable
    {
        foreach ([401, 403, 429, 500, 503] as $status) {
            yield 'HTTP '.$status => [$status];
        }
    }

    #[DataProvider('httpFailures')]
    public function testHttpFailuresAreObservableAndCountedOnce(int $status): void
    {
        $http = new MockHttpClient(new MockResponse('{"message":"synthetic"}', ['http_code' => $status]));
        try {
            $this->provider($http)->getWeatherByCoordinates(0.0, 0.0);
            self::fail('Expected HTTP failure.');
        } catch (HttpExceptionInterface $error) {
            self::assertSame($status, $error->getResponse()->getStatusCode());
        }
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('http_'.$status, $this->store->attempts[0]['error_code']);
    }

    public function testInvalidDataIsTrackedAsFailureAndNeverCached(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"units":"metric","timezone":"Europe/Paris","daily":{"data":[]}}'),
        ]);
        $this->expectException(InvalidWeatherDataException::class);
        try {
            $this->provider($http)->getWeatherByCity('Nancy');
        } finally {
            self::assertSame('invalid_data', $this->store->attempts[0]['error_code']);
            self::assertSame('failed', $this->store->attempts[0]['status']);
            self::assertFalse($this->cache->getItem('meteosource_v1_weather_section_daily_1_2')->isHit());
        }
    }

    public function testTimeoutIsRecordedWithoutRetry(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('Synthetic timeout');
        });
        $this->expectException(\RuntimeException::class);
        try {
            $this->provider($http)->getWeatherByCoordinates(0.0, 0.0);
        } finally {
            self::assertCount(1, $this->store->attempts);
            self::assertSame('transport_error', $this->store->attempts[0]['error_code']);
        }
    }

    public function testDisabledCallsDoNotReserveQuotaOrSendHttp(): void
    {
        $http = new MockHttpClient([]);
        $this->expectExceptionMessage('real_calls_disabled');
        try {
            $this->provider($http, false)->getWeatherByCity('Nancy');
        } finally {
            self::assertSame(0, $http->getRequestsCount());
            self::assertSame([], $this->store->attempts);
        }
    }

    public function testInvalidCoordinatesAreRejectedBeforeTracking(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->provider(new MockHttpClient([]))->getWeatherByCoordinates(INF, 0.0);
        } finally {
            self::assertSame([], $this->store->refreshes);
        }
    }

    public function testMissingKeyDoesNotReserveQuotaOrSendHttp(): void
    {
        $previousKey = $_ENV['RAPIDAPI_KEY'];
        $_ENV['RAPIDAPI_KEY'] = '';
        $http = new MockHttpClient([]);
        $this->expectExceptionMessage('api_key_unavailable');
        try {
            $this->provider($http)->getWeatherByCity('Nancy');
        } finally {
            $_ENV['RAPIDAPI_KEY'] = $previousKey;
            self::assertSame(0, $http->getRequestsCount());
            self::assertSame([], $this->store->attempts);
        }
    }
}
