<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\WeatherApiService;
use App\Tests\Support\InMemoryTrackingStore;
use App\Weather\Meteosource\MeteosourceNormalizer;
use App\Weather\Meteosource\WeatherEndpoint;
use App\Weather\Tracking\WeatherApiTracker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class WeatherSectionsTest extends TestCase
{
    /** @return iterable<string, array{WeatherEndpoint}> */
    public static function routes(): iterable
    {
        foreach (WeatherEndpoint::cases() as $route) { if ($route->dashboard()) { yield $route->value => [$route]; } }
    }

    #[DataProvider('routes')]
    public function testExplicitEndpointIsReservedOnceAndCachedWithCoordinates(WeatherEndpoint $endpoint): void
    {
        $store = new InMemoryTrackingStore();
        $cache = new ArrayAdapter();
        $tracker = new WeatherApiTracker($store, new LockFactory(new InMemoryStore()), $cache, new NullLogger());
        $http = new MockHttpClient(function (string $method, string $url) use ($endpoint, $store): MockResponse {
            self::assertCount(1, $store->attempts);
            self::assertSame('/'.$endpoint->value, parse_url($url, PHP_URL_PATH));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('48.6921', $query['lat']);
            self::assertSame('6.1844', $query['lon']);
            if (!in_array($endpoint, [WeatherEndpoint::Astro, WeatherEndpoint::Alerts], true)) { self::assertSame('metric', $query['units']); }
            return new MockResponse(json_encode(MeteosourceReferenceTest::reference($endpoint->value), JSON_THROW_ON_ERROR));
        });
        $api = new WeatherApiService($http, $cache, $tracker, new MeteosourceNormalizer());
        self::assertSame([], $api->cachedSections(48.6921, 6.1844));
        self::assertSame(0, $http->getRequestsCount());
        $first = $api->getSection($endpoint, 48.6921, 6.1844);
        self::assertSame($first, $api->getSection($endpoint, 48.6921, 6.1844));
        self::assertSame(1, $http->getRequestsCount());
        self::assertCount(1, $store->attempts);
        $key = 'meteosource_v1_weather_section_'.$endpoint->value.'_48.6921_6.1844';
        if ($endpoint !== WeatherEndpoint::Daily) {
            $cache->delete($key);
            $fallback = $api->cachedSections(48.6921, 6.1844);
            self::assertTrue($fallback['sectionMetadata'][$endpoint->value]['stale']);
            self::assertSame($first['fetchedAt'], $fallback['sectionMetadata'][$endpoint->value]['fetchedAt']);
        }
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testHistoricalRoutesCannotBeRequestedFromTheDashboard(): void
    {
        $http = new MockHttpClient([]);
        $api = new WeatherApiService($http, new ArrayAdapter());
        $this->expectException(\InvalidArgumentException::class);
        try { $api->getSection(WeatherEndpoint::Historical, 1.0, 2.0); }
        finally { self::assertSame(0, $http->getRequestsCount()); }
    }

    public function testDailyDoesNotPopulateCachesForSectionsNotActuallyReceived(): void
    {
        $http = new MockHttpClient(new MockResponse(json_encode(MeteosourceReferenceTest::reference('daily'), JSON_THROW_ON_ERROR)));
        $api = new WeatherApiService($http, new ArrayAdapter(), normalizer: new MeteosourceNormalizer());
        $api->getWeatherCoord(1.0, 2.0);
        self::assertSame([], $api->cachedSections(1.0, 2.0));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testCompositeResponseFeedsHourlyCacheWithoutAnotherRequest(): void
    {
        $payload = MeteosourceReferenceTest::reference('daily');
        $payload['hourly'] = MeteosourceReferenceTest::reference('hourly')['hourly'];
        $http = new MockHttpClient(new MockResponse(json_encode($payload, JSON_THROW_ON_ERROR)));
        $store = new InMemoryTrackingStore();
        $cache = new ArrayAdapter();
        $tracker = new WeatherApiTracker($store, new LockFactory(new InMemoryStore()), $cache, new NullLogger());
        $api = new WeatherApiService($http, $cache, $tracker, new MeteosourceNormalizer());
        $daily = $api->getWeatherCoord(1.0, 2.0);
        self::assertSame($daily['hourly'], $api->getSection(WeatherEndpoint::Hourly, 1.0, 2.0)['hourly']);
        self::assertSame(1, $http->getRequestsCount());
        self::assertCount(1, $store->attempts);
    }
}
