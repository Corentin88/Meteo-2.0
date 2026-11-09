<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\GeocodingService;
use App\Service\WeatherApiService;
use App\Service\WeatherRetrievalService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WeatherRetrievalServiceTest extends TestCase
{
    public function testCityRetrievalUsesSymfonyCacheWithoutSql(): void
    {
        $days = [['day' => '2026-11-08', 'temperature' => 0]];
        $http = new MockHttpClient([
            new MockResponse(json_encode(['daily' => ['data' => $days]], JSON_THROW_ON_ERROR)),
        ]);
        $geocodingHttp = new MockHttpClient(static function (): never {
            self::fail('Une recherche par ville ne doit pas appeler le géocodage.');
        });
        $service = new WeatherRetrievalService(
            new WeatherApiService($http, new ArrayAdapter(), geocodingService: new \App\Tests\Support\FixtureCityResolver()),
            new GeocodingService($geocodingHttp),
            new NullLogger(),
        );

        self::assertSame(['data' => $days, 'city' => "L'Isle"], $service->getWeatherByCity("L'Isle"));
        self::assertSame(['data' => $days, 'city' => "L'Isle"], $service->getWeatherByCity("L'Isle"));
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testCoordinatesPreserveForecastAndCityWithoutSql(): void
    {
        $forecast = ['daily' => ['data' => [['day' => '2026-11-08', 'temperature' => 0]]]];
        $http = new MockHttpClient(new MockResponse(json_encode($forecast, JSON_THROW_ON_ERROR)));
        $geocodingHttp = new MockHttpClient(new MockResponse('{"address":{"city":"Synthetic city"}}'));
        $service = new WeatherRetrievalService(
            new WeatherApiService($http, new ArrayAdapter(), geocodingService: new \App\Tests\Support\FixtureCityResolver()),
            new GeocodingService($geocodingHttp),
            new NullLogger(),
        );

        self::assertSame(['data' => $forecast, 'city' => 'Synthetic city'], $service->getWeatherByCoordinates(0.0, 0.0));
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame(1, $geocodingHttp->getRequestsCount());
    }

    public function testEmptyCityForecastRemainsAnError(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"daily":{"data":[]}}'),
        ]);
        $service = new WeatherRetrievalService(
            new WeatherApiService($http, new ArrayAdapter(), geocodingService: new \App\Tests\Support\FixtureCityResolver()),
            new GeocodingService(new MockHttpClient([])),
            new NullLogger(),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Aucune donnée météo disponible');
        $service->getWeatherByCity('Synthetic city');
    }
}
