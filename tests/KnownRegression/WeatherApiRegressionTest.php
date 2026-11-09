<?php

declare(strict_types=1);

namespace App\Tests\KnownRegression;

use App\Service\WeatherApiService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;

/** Desired behavior: these regressions intentionally fail until the application is fixed. */
#[Group('known-regression')]
final class WeatherApiRegressionTest extends TestCase
{
    public function testPlaceSearchReceivesTheOriginalApostropheAndAccents(): void
    {
        $city = "L'Haÿ-les-Roses";
        $nominatim = new MockHttpClient(static function (string $method, string $url): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame('nominatim.openstreetmap.org', parse_url($url, PHP_URL_HOST));
            self::assertSame("L'Haÿ-les-Roses", $query['q']);
            return new MockResponse('[{"lat":"1","lon":"2","osm_type":"relation","osm_id":123}]');
        });
        $client = new MockHttpClient(static function (string $method, string $url): MockResponse {
            self::assertSame('https://ai-weather-by-meteosource.p.rapidapi.com/daily?lat=1&lon=2&language=fr&units=metric', $url);
            return new MockResponse('{"daily":{"data":[{"day":"2026-01-15","temperature":0}]}}');
        });
        $service = new WeatherApiService($client, new ArrayAdapter(), geocodingService: new \App\Service\GeocodingService($nominatim));
        $service->getWeatherData($city);
        self::assertSame(1, $nominatim->getRequestsCount());
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testInvalidCoordinateForecastRaisesAnObservableDecodingError(): void
    {
        $calls = 0;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$calls): MockResponse {
            ++$calls;
            self::assertTrue($calls === 1, 'Unexpected additional simulated HTTP request.');
            self::assertTrue($method === 'GET', 'Unexpected simulated HTTP method.');
            self::assertTrue(
                $url === 'https://ai-weather-by-meteosource.p.rapidapi.com/daily?lat=0&lon=0&language=fr&units=metric',
                'Unexpected simulated HTTP destination or query.',
            );

            return new MockResponse('{invalid-json', ['response_headers' => ['content-type: application/json']]);
        });
        $service = new WeatherApiService($client, new ArrayAdapter(), geocodingService: new \App\Tests\Support\FixtureCityResolver());

        $this->expectException(DecodingExceptionInterface::class);

        try {
            $service->getWeatherCoord(0.0, 0.0);
        } finally {
            self::assertSame(1, $calls);
        }
    }
}
