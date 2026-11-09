<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Weather\Meteosource\MeteosourceNormalizer;
use App\Weather\Meteosource\WeatherEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MeteosourceReferenceTest extends TestCase
{
    /** @return array<string, mixed> */
    public static function reference(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/meteosource-reference/'.$name.'.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{WeatherEndpoint}> */
    public static function routes(): iterable
    {
        foreach (WeatherEndpoint::cases() as $route) { yield $route->value => [$route]; }
    }

    #[DataProvider('routes')]
    public function testParsesProvidedReferenceWithoutNetwork(WeatherEndpoint $route): void
    {
        $result = (new MeteosourceNormalizer())->endpoint($route, self::reference($route->value), new \DateTimeImmutable('2026-11-09T12:00:00Z'));
        self::assertSame('metric', $result['units']);
        self::assertSame('2026-11-09T12:00:00+00:00', $result['fetchedAt']);
    }

    public function testUsCurrentBecomesMetricWithoutInventingObservationTime(): void
    {
        $result = (new MeteosourceNormalizer())->endpoint(WeatherEndpoint::Current, self::reference('current'));
        self::assertNull($result['current']['observedAt']);
        self::assertEqualsWithDelta(10.3333, $result['current']['temperature'], .0001);
        self::assertEqualsWithDelta(8.37, $result['current']['wind']['speed'], .0001);
        self::assertEqualsWithDelta(1021.67, $result['current']['pressure'], .1);
        self::assertEqualsWithDelta(24.14016, $result['current']['visibility'], .0001);
        self::assertSame('29', $result['current']['icon']);
        self::assertSame(0.0, $result['current']['uv_index']);
    }

    public function testHourlyUsesCityTimezoneAndZeroRainIsNotMissing(): void
    {
        $result = (new MeteosourceNormalizer())->endpoint(WeatherEndpoint::Hourly, self::reference('hourly'));
        self::assertSame('America/Los_Angeles', $result['timezone']);
        self::assertStringEndsWith('-08:00', $result['hourly'][0]['date']);
        self::assertSame(0.0, $result['hourly'][0]['precipitation']['total']);
        self::assertCount(120, $result['hourly']);
    }

    public function testAstroKeepsMoonPhaseAndPolarFlags(): void
    {
        $normalizer = new MeteosourceNormalizer();
        $payload = self::reference('astro');
        $result = $normalizer->endpoint(WeatherEndpoint::Astro, $payload);
        self::assertCount(30, $result['astro']);
        self::assertSame($payload['astro']['data'][0]['moon']['phase'], $result['astro'][0]['moon']['phase']);
        self::assertSame($payload['astro']['data'][0]['sun']['always_up'], $result['astro'][0]['sun']['always_up']);
    }

    public function testAlertsRetainSeverityAndValidityButEmptyIsOnlyQueriedNotRiskFree(): void
    {
        $normalizer = new MeteosourceNormalizer();
        $payload = self::reference('alerts');
        $result = $normalizer->endpoint(WeatherEndpoint::Alerts, $payload);
        self::assertSame($payload['alerts']['data'][0]['severity'], $result['alerts'][0]['severity']);
        self::assertNotNull($result['alerts'][0]['expires']);
        $payload['alerts']['data'] = [];
        $empty = $normalizer->endpoint(WeatherEndpoint::Alerts, $payload);
        self::assertSame([], $empty['alerts']);
        self::assertSame('queried', $empty['alertsStatus']);
    }
}
