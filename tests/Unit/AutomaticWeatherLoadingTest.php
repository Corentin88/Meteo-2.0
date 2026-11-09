<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\WeatherApiService;
use App\Service\WeatherRetrievalService;
use App\Tests\Support\FixtureCityResolver;
use App\Tests\Support\InMemoryTrackingStore;
use App\Weather\Meteosource\MeteosourceNormalizer;
use App\Weather\Tracking\WeatherApiTracker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class AutomaticWeatherLoadingTest extends TestCase
{
    /** @return array{WeatherRetrievalService, MockHttpClient, InMemoryTrackingStore} */
    private function service(int $limit = 90, bool $hourlyFailure = false): array
    {
        $store = new InMemoryTrackingStore();
        $store->limit = $limit;
        $cache = new ArrayAdapter();
        $tracker = new WeatherApiTracker($store, new LockFactory(new InMemoryStore()), $cache, new NullLogger());
        $http = new MockHttpClient(static function (string $method, string $url) use ($hourlyFailure): MockResponse {
            $route = basename((string) parse_url($url, PHP_URL_PATH));
            self::assertNotSame('minutely', $route);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('fr', $query['language']);
            if ($route === 'hourly' && $hourlyFailure) { return new MockResponse('{}', ['http_code' => 503]); }
            return new MockResponse(json_encode(MeteosourceReferenceTest::reference($route), JSON_THROW_ON_ERROR));
        });
        $geo = new FixtureCityResolver();
        $api = new WeatherApiService($http, $cache, $tracker, new MeteosourceNormalizer(), geocodingService: $geo);
        return [new WeatherRetrievalService($api, $geo, new NullLogger(), false, true), $http, $store];
    }

    public function testCitySearchLoadsCoreAndComplementsOnceThenUsesTheirCaches(): void
    {
        [$weather, $http, $store] = $this->service();
        $result = $weather->getWeatherByCity('Lyon');
        self::assertNotEmpty($result['current']);
        self::assertNotEmpty($result['hourly']);
        self::assertNotEmpty($result['astronomy']);
        self::assertNotEmpty($result['alerts']);
        self::assertSame(['daily', 'current', 'hourly', 'astro', 'alerts'], array_column($store->attempts, 'endpoint'));
        self::assertSame($result, $weather->getWeatherByCity('Lyon'));
        self::assertSame(5, $http->getRequestsCount());
    }

    public function testInsufficientBudgetPreservesDailyAndCurrentWithoutBlockingDashboard(): void
    {
        [$weather, $http, $store] = $this->service(2);
        $result = $weather->getWeatherByCity('Lyon');
        self::assertNotEmpty($result['data']);
        self::assertNotEmpty($result['current']);
        self::assertEmpty($result['hourly']);
        self::assertSame(['daily', 'current'], array_column($store->attempts, 'endpoint'));
        $weather->getWeatherByCity('Lyon');
        self::assertSame(2, $http->getRequestsCount());
    }

    public function testUnavailableHourlyDoesNotBlockAstronomyAndDoesNotRetryAtEachNavigation(): void
    {
        [$weather, $http] = $this->service(hourlyFailure: true);
        $result = $weather->getWeatherByCity('Lyon');
        self::assertNotEmpty($result['current']);
        self::assertNotEmpty($result['astronomy']);
        self::assertEmpty($result['hourly']);
        $weather->getWeatherByCity('Lyon');
        self::assertSame(5, $http->getRequestsCount());
    }
}
