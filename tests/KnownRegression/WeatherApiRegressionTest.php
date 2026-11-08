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
        $calls = 0;
        $city = "L'Haÿ-les-Roses";
        $client = new MockHttpClient(static function (string $method, string $url) use (&$calls, $city): MockResponse {
            $index = $calls++;
            self::assertTrue($index < 2, 'Unexpected additional simulated HTTP request.');
            self::assertTrue($method === 'GET', 'Unexpected simulated HTTP method.');
            self::assertTrue(parse_url($url, PHP_URL_SCHEME) === 'https', 'Unexpected simulated scheme.');
            self::assertTrue(
                parse_url($url, PHP_URL_HOST) === 'ai-weather-by-meteosource.p.rapidapi.com',
                'Unexpected simulated HTTP host.',
            );
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if ($index === 0) {
                self::assertTrue(parse_url($url, PHP_URL_PATH) === '/find_places', 'Expected a place lookup.');
                self::assertSame('fr', $query['language'] ?? null);
                self::assertSame($city, $query['text'] ?? null, 'Search text must not contain HTML entities.');

                return new MockResponse('[{"place_id":"synthetic-place"}]');
            }

            self::assertTrue(parse_url($url, PHP_URL_PATH) === '/daily', 'Expected a forecast lookup.');
            self::assertSame('synthetic-place', $query['place_id'] ?? null);
            self::assertSame('fr', $query['language'] ?? null);
            self::assertSame('metric', $query['units'] ?? null);

            return new MockResponse('{"daily":{"data":[{"day":"2026-01-15","temperature":0}]}}');
        });
        $service = new WeatherApiService($client, new ArrayAdapter());

        $service->getWeatherData($city);

        self::assertSame(2, $calls);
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
        $service = new WeatherApiService($client, new ArrayAdapter());

        $this->expectException(DecodingExceptionInterface::class);

        try {
            $service->getWeatherCoord(0.0, 0.0);
        } finally {
            self::assertSame(1, $calls);
        }
    }
}
