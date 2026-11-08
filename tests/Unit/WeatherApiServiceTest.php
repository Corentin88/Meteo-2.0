<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\WeatherApiService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

final class WeatherApiServiceTest extends TestCase
{
    private const HOST = 'https://ai-weather-by-meteosource.p.rapidapi.com';
    private const FIND_PLACE = self::HOST.'/find_places?text=Nancy&language=fr';
    private const DAILY = self::HOST.'/daily?place_id=synthetic-place&language=fr&units=metric';
    private const PLACES = '[{"place_id":"synthetic-place"}]';

    public function testInvalidPlaceJsonStopsBeforeFetchingForecast(): void
    {
        $calls = 0;
        $client = $this->scriptedClient([
            [self::FIND_PLACE, '{invalid-json', 200],
        ], $calls);
        $service = new WeatherApiService($client, new ArrayAdapter());

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Aucun emplacement trouvé pour cette ville');

        try {
            $service->getWeatherData('Nancy');
        } finally {
            self::assertSame(1, $calls);
        }
    }

    public function testInvalidForecastJsonRaisesDecodingError(): void
    {
        $calls = 0;
        $client = $this->scriptedClient([
            [self::FIND_PLACE, self::PLACES, 200],
            [self::DAILY, '{invalid-json', 200],
        ], $calls);
        $service = new WeatherApiService($client, new ArrayAdapter());

        $this->expectException(DecodingExceptionInterface::class);

        try {
            $service->getWeatherData('Nancy');
        } finally {
            self::assertSame(2, $calls);
        }
    }

    #[DataProvider('providerHttpFailures')]
    public function testProviderHttpFailureIsObservable(int $status, bool $duringLookup): void
    {
        $calls = 0;
        $steps = $duringLookup
            ? [[self::FIND_PLACE, '{"error":"synthetic failure"}', $status]]
            : [
                [self::FIND_PLACE, self::PLACES, 200],
                [self::DAILY, '{"error":"synthetic failure"}', $status],
            ];
        $client = $this->scriptedClient($steps, $calls);
        $service = new WeatherApiService($client, new ArrayAdapter());

        try {
            $service->getWeatherData('Nancy');
            self::fail('The provider HTTP failure must be observable by the caller.');
        } catch (HttpExceptionInterface $exception) {
            self::assertSame($status, $exception->getResponse()->getStatusCode());
        }

        self::assertSame(count($steps), $calls);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function providerHttpFailures(): iterable
    {
        yield 'lookup unauthorized' => [401, true];
        yield 'lookup quota exhausted' => [429, true];
        yield 'forecast unauthorized' => [401, false];
        yield 'forecast quota exhausted' => [429, false];
    }

    #[DataProvider('missingCoordinates')]
    public function testMissingCoordinatesAreRejectedWithoutHttp(?float $latitude, ?float $longitude): void
    {
        $calls = 0;
        $client = $this->scriptedClient([], $calls);
        $service = new WeatherApiService($client, new ArrayAdapter());

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Coordonnées manquantes');

        try {
            $service->getWeatherCoord($latitude, $longitude);
        } finally {
            self::assertSame(0, $calls);
        }
    }

    /** @return iterable<string, array{?float, ?float}> */
    public static function missingCoordinates(): iterable
    {
        yield 'latitude missing' => [null, 1.0];
        yield 'longitude missing' => [1.0, null];
        yield 'both missing' => [null, null];
    }

    public function testRepeatedLookupUsesCachedResultWithoutMoreHttp(): void
    {
        // Entirely synthetic: this is not a captured or verified provider contract.
        $forecast = ['daily' => ['data' => [
            ['day' => '2026-01-15', 'temperature' => 0.0, 'summary' => 'Synthetic forecast'],
        ]]];
        $calls = 0;
        $client = $this->scriptedClient([
            [self::FIND_PLACE, self::PLACES, 200],
            [self::DAILY, json_encode($forecast, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 200],
        ], $calls);
        $service = new WeatherApiService($client, new ArrayAdapter());

        self::assertSame($forecast, $service->getWeatherData('Nancy'));
        self::assertSame($forecast, $service->getWeatherData('Nancy'));
        self::assertSame(2, $calls, 'A repeated lookup must not consume additional provider requests.');
    }

    /** @param list<array{string, string, int}> $steps */
    private function scriptedClient(array $steps, int &$calls): MockHttpClient
    {
        // No real client exists behind this callback. Extra or different requests fail closed.
        return new MockHttpClient(static function (string $method, string $url) use ($steps, &$calls): MockResponse {
            $index = $calls++;
            self::assertTrue(isset($steps[$index]), 'Unexpected additional simulated HTTP request.');
            self::assertTrue($method === 'GET', 'Unexpected simulated HTTP method.');
            self::assertTrue($url === $steps[$index][0], 'Unexpected simulated HTTP destination or query.');

            return new MockResponse($steps[$index][1], [
                'http_code' => $steps[$index][2],
                'response_headers' => ['content-type: application/json'],
            ]);
        });
    }
}
