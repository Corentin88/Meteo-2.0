<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\WeatherApiService;
use App\Service\WeatherRetrievalService;
use App\Tests\Support\FixtureCityResolver;
use App\Tests\Support\InMemoryTrackingStore;
use App\Weather\Meteosource\MeteosourceNormalizer;
use App\Weather\Meteosource\WeatherEndpoint;
use App\Weather\Tracking\WeatherApiTracker;
use App\Weather\Tracking\WeatherTrackingException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class WeatherCachePolicyTest extends TestCase
{
    /** @return iterable<string, array{WeatherEndpoint, int}> */
    public static function sections(): iterable
    {
        yield 'current' => [WeatherEndpoint::Current, 1800];
        yield 'hourly' => [WeatherEndpoint::Hourly, 3600];
        yield 'daily' => [WeatherEndpoint::Daily, 21600];
        yield 'astro' => [WeatherEndpoint::Astro, 86400];
        yield 'alerts' => [WeatherEndpoint::Alerts, 1800];
    }

    /** @param array<string, int> $ttls */
    private function api(MockHttpClient $http, ArrayAdapter $cache, InMemoryTrackingStore $store, array $ttls = []): WeatherApiService
    {
        return new WeatherApiService($http, $cache,
            new WeatherApiTracker($store, new LockFactory(new InMemoryStore()), $cache, new NullLogger()),
            new MeteosourceNormalizer(), useDefaultCityCoordinates: true, geocodingService: new FixtureCityResolver(), endpointTtls: $ttls);
    }

    private function response(WeatherEndpoint $endpoint): MockResponse
    {
        return new MockResponse(json_encode(MeteosourceReferenceTest::reference($endpoint->value), JSON_THROW_ON_ERROR));
    }

    #[DataProvider('sections')]
    public function testSectionTtlCacheHitAndExpiryWithDatedFallback(WeatherEndpoint $endpoint, int $ttl): void
    {
        $cache = new ArrayAdapter();
        $store = new InMemoryTrackingStore();
        $http = new MockHttpClient([$this->response($endpoint), new MockResponse('{}', ['http_code' => 503])]);
        $api = $this->api($http, $cache, $store);
        $first = $api->getSection($endpoint, 1, 2);
        $key = 'meteosource_v1_weather_section_'.$endpoint->value.'_1_2';
        $expiry = $cache->getItem($key)->getMetadata()['expiry'];
        self::assertEqualsWithDelta(time() + $ttl, $expiry, 2);
        self::assertSame($first, $api->getSection($endpoint, 1, 2));
        self::assertCount(1, $store->refreshes);
        self::assertCount(1, $store->attempts);
        self::assertSame(1, $http->getRequestsCount());

        // Expire exactly one section without sleeping or contacting a provider.
        $cache->save($cache->getItem($key)->expiresAfter(-1));
        $fallback = $api->getSection($endpoint, 1, 2);
        self::assertTrue($fallback['stale']);
        self::assertSame($first['fetchedAt'], $fallback['fetchedAt']);
        self::assertSame($fallback, $api->getSection($endpoint, 1, 2));
        self::assertSame(2, $http->getRequestsCount());
        self::assertSame(['succeeded', 'failed'], array_column($store->attempts, 'status'));
        self::assertSame(503, $store->attempts[1]['http_status']);
        self::assertSame($first, $cache->getItem($key.'_last_success')->get());
        if ($endpoint === WeatherEndpoint::Alerts) {
            $sections = $api->cachedSections(1, 2);
            self::assertSame([], $sections['alerts']);
            self::assertSame('unavailable', $sections['alertsStatus']);
            self::assertTrue($sections['sectionMetadata']['alerts']['stale']);
        }
    }

    #[DataProvider('sections')]
    public function testEverySectionSupportsConfiguredTtl(WeatherEndpoint $endpoint, int $defaultTtl): void
    {
        $cache = new ArrayAdapter();
        $api = $this->api(new MockHttpClient($this->response($endpoint)), $cache, new InMemoryTrackingStore(), [$endpoint->value => 123]);
        $api->getSection($endpoint, 1, 2);
        self::assertEqualsWithDelta(time() + 123, $cache->getItem('meteosource_v1_weather_section_'.$endpoint->value.'_1_2')->getMetadata()['expiry'], 2);
    }

    public function testCityCoordinatesAndExplicitDailyShareAllFiveCaches(): void
    {
        $cache = new ArrayAdapter();
        $store = new InMemoryTrackingStore();
        $http = new MockHttpClient(fn (string $method, string $url): MockResponse => $this->response(WeatherEndpoint::from(basename((string) parse_url($url, PHP_URL_PATH)))));
        $api = $this->api($http, $cache, $store);
        $weather = new WeatherRetrievalService($api, new FixtureCityResolver(), new NullLogger(), false, true);
        $weather->getWeatherByCity('Lyon');
        self::assertSame(5, $http->getRequestsCount());
        $weather->getWeatherByCoordinates(1, 2);
        $api->getSection(WeatherEndpoint::Daily, 1, 2);
        $weather->getWeatherByCity('LYON');
        self::assertSame(5, $http->getRequestsCount());
        self::assertCount(5, $store->refreshes);
        self::assertCount(5, $store->attempts);
    }

    public function testOnlyExpiredSectionRefreshesOnNextVisit(): void
    {
        $cache = new ArrayAdapter();
        $store = new InMemoryTrackingStore();
        $http = new MockHttpClient(fn (string $method, string $url): MockResponse => $this->response(WeatherEndpoint::from(basename((string) parse_url($url, PHP_URL_PATH)))));
        $weather = new WeatherRetrievalService($this->api($http, $cache, $store), new FixtureCityResolver(), new NullLogger(), false, true);
        $weather->getWeatherByCity('Lyon');
        foreach (self::sections() as [$endpoint]) {
            $key = 'meteosource_v1_weather_section_'.$endpoint->value.'_1_2';
            $cache->save($cache->getItem($key)->expiresAfter(-1));
            $before = $http->getRequestsCount();
            $weather->getWeatherByCity('Lyon');
            self::assertSame($before + 1, $http->getRequestsCount());
            self::assertSame($endpoint->value, $store->attempts[array_key_last($store->attempts)]['endpoint']);
            $weather->getWeatherByCity('Lyon');
            self::assertSame($before + 1, $http->getRequestsCount());
        }
    }

    public function testExpiresCanShortenButNeverExtendConfiguredFreshness(): void
    {
        foreach ([60, 7200] as $seconds) {
            $cache = new ArrayAdapter();
            $response = new MockResponse(json_encode(MeteosourceReferenceTest::reference('current'), JSON_THROW_ON_ERROR),
                ['response_headers' => ['expires: '.gmdate('D, d M Y H:i:s \G\M\T', time() + $seconds)]]);
            $this->api(new MockHttpClient($response), $cache, new InMemoryTrackingStore())->getSection(WeatherEndpoint::Current, 1, 2);
            self::assertEqualsWithDelta(time() + min($seconds, 1800), $cache->getItem('meteosource_v1_weather_section_current_1_2')->getMetadata()['expiry'], 2);
        }
    }

    public function testConcurrentCityAndCoordinateRefreshCannotReserveTwice(): void
    {
        $cache = new ArrayAdapter();
        $store = new InMemoryTrackingStore();
        $api = null;
        $http = new MockHttpClient(function () use (&$api, $store): MockResponse {
            self::assertInstanceOf(WeatherApiService::class, $api);
            try {
                $api->getWeatherCoord(1, 2);
                self::fail('Concurrent refresh must be rejected.');
            } catch (WeatherTrackingException $error) {
                self::assertSame('refresh_in_progress', $error->reason);
            }
            self::assertCount(1, $store->attempts);
            self::assertCount(1, $store->refreshes);
            return $this->response(WeatherEndpoint::Daily);
        });
        $api = $this->api($http, $cache, $store);
        $api->getWeatherData('Lyon');
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testCitySwitchAndFavoriteReplayKeepIndependentCaches(): void
    {
        $cache = new ArrayAdapter();
        $store = new InMemoryTrackingStore();
        $http = new MockHttpClient(fn (string $method, string $url): MockResponse => $this->response(WeatherEndpoint::from(basename((string) parse_url($url, PHP_URL_PATH)))));
        $weather = new WeatherRetrievalService($this->api($http, $cache, $store), new FixtureCityResolver(), new NullLogger(), false, true);
        $nancy = $weather->getWeatherByCity('Nancy');
        $lyon = $weather->getWeatherByCity('Lyon');
        self::assertNotSame($nancy['location'], $lyon['location']);
        self::assertSame($nancy, $weather->getWeatherByCity('nancy'));
        self::assertSame($lyon, $weather->getWeatherByCity('Lyon'));
        self::assertSame(10, $http->getRequestsCount());
        self::assertCount(10, $store->attempts);
    }

    public function testReducedConfigurationExpiresPreviouslyCachedData(): void
    {
        $cache = new ArrayAdapter();
        $store = new InMemoryTrackingStore();
        $http = new MockHttpClient([$this->response(WeatherEndpoint::Current), $this->response(WeatherEndpoint::Current)]);
        $api = $this->api($http, $cache, $store);
        $api->getSection(WeatherEndpoint::Current, 1, 2);
        $key = 'meteosource_v1_weather_section_current_1_2';
        $data = $cache->getItem($key)->get();
        $data['fetchedAt'] = gmdate('c', time() - 300);
        $cache->save($cache->getItem($key)->set($data));
        $this->api($http, $cache, $store, ['current' => 60])->getSection(WeatherEndpoint::Current, 1, 2);
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testInvalidOrPastExpiresDoesNotCauseRepeatedRequests(): void
    {
        foreach (['invalid', gmdate('D, d M Y H:i:s \G\M\T', time() - 60)] as $expires) {
            $cache = new ArrayAdapter();
            $http = new MockHttpClient(new MockResponse(json_encode(MeteosourceReferenceTest::reference('current'), JSON_THROW_ON_ERROR),
                ['response_headers' => ['expires: '.$expires]]));
            $api = $this->api($http, $cache, new InMemoryTrackingStore());
            $api->getSection(WeatherEndpoint::Current, 1, 2);
            $api->getSection(WeatherEndpoint::Current, 1, 2);
            self::assertSame(1, $http->getRequestsCount());
            self::assertEqualsWithDelta(time() + 1800, $cache->getItem('meteosource_v1_weather_section_current_1_2')->getMetadata()['expiry'], 2);
        }
    }

    public function testPreviousDailyCachesRemainAvailableWithoutNewQuota(): void
    {
        foreach (['weather_data_lyon', 'weather_coords_1_2'] as $oldKey) {
            foreach ([300, 22000] as $age) {
                $cache = new ArrayAdapter();
                $store = new InMemoryTrackingStore();
                $store->limit = 0;
                $http = new MockHttpClient([]);
                $previous = (new MeteosourceNormalizer())->endpoint(WeatherEndpoint::Daily,
                    MeteosourceReferenceTest::reference('daily'), new \DateTimeImmutable('-'.$age.' seconds'));
                $cache->save($cache->getItem('meteosource_v1_'.$oldKey.'_last_success')->set($previous)->expiresAfter(604800 - $age));
                $result = $this->api($http, $cache, $store)->getWeatherData('Lyon');
                self::assertSame($previous['fetchedAt'], $result['fetchedAt']);
                self::assertSame($previous['daily'], $result['daily']);
                self::assertSame($age > 21600, $result['stale'] ?? false);
                self::assertSame(0, $http->getRequestsCount());
                self::assertSame([], $store->attempts);
            }
        }
    }
}
