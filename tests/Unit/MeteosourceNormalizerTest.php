<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Weather\Meteosource\InvalidWeatherDataException;
use App\Weather\Meteosource\MeteosourceNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MeteosourceNormalizerTest extends TestCase
{
    /** @return array<string, mixed> */
    public static function fixture(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/meteosource-daily.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testNormalizesFlatAndAllDayDataWithoutInventingMeasurements(): void
    {
        $result = (new MeteosourceNormalizer())->daily(self::fixture());
        $days = $result['daily']['data'];
        self::assertCount(2, $days);
        self::assertSame('2026-11-08', $days[0]['day']);
        self::assertSame('Europe/Paris', $days[0]['timezone']);
        self::assertSame('4', $days[0]['icon']);
        self::assertSame(0.0, $days[0]['temperature']);
        self::assertSame(18.0, $days[0]['wind']['speed']);
        self::assertSame(['precipitation' => 0.0, 'storm' => 1.0, 'freeze' => 100.0], $days[0]['probability']);
        self::assertSame(0.0, $days[0]['humidity']);
        self::assertSame(0.0, $days[1]['wind']['speed']);
        self::assertNull($days[1]['temperature']);
        self::assertNull($days[1]['humidity']);
        self::assertNull($days[1]['probability']['storm']);
        self::assertSame('unavailable', $result['alertsStatus']);
        self::assertSame('km/h', $result['measurementUnits']['windSpeed']);
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidPayloads(): iterable
    {
        yield 'empty' => [[]];
        $payload = self::fixture();
        $payload['units'] = 'us';
        yield 'unexpected units' => [$payload];
        $payload = self::fixture();
        unset($payload['timezone']);
        $payload['timezone'] = 'Not/A_Timezone';
        yield 'invalid timezone' => [$payload];
        $payload = self::fixture();
        $payload['daily']['data'] = [];
        yield 'empty days' => [$payload];
        $payload['daily']['data'] = ['day' => '2026-11-08'];
        yield 'object instead of days' => [$payload];
        $payload['daily']['data'] = [['day' => '2026-11-08']];
        yield 'date without any weather data' => [$payload];
        foreach (['day' => null, 'temperature' => '0', 'humidity' => 101, 'wind' => 'bad', 'icon' => 999, 'probability' => ['storm' => -1]] as $field => $value) {
            $payload = self::fixture();
            $payload['daily']['data'][0][$field] = $value;
            yield 'invalid '.$field => [$payload];
        }
        $payload = self::fixture();
        $payload['daily']['data'][0]['day'] = '2026-02-30';
        yield 'impossible date' => [$payload];
        $payload = self::fixture();
        $payload['daily']['data'][0]['temperature_min'] = 20;
        yield 'inverted temperatures' => [$payload];
        $payload = self::fixture();
        $payload['daily']['data'][] = $payload['daily']['data'][0];
        yield 'duplicate date' => [$payload];
    }

    /** @param array<mixed> $payload */
    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidPayload(array $payload): void
    {
        $this->expectException(InvalidWeatherDataException::class);
        (new MeteosourceNormalizer())->daily($payload);
    }

    public function testRetainsStablePlaceIdentityAndPlainText(): void
    {
        $places = (new MeteosourceNormalizer())->places([['place_id' => 'synthetic-id', 'name' => "L'Haÿ-les-Roses", 'country' => 'France', 'timezone' => 'Europe/Paris', 'unused' => 'discarded']]);
        self::assertSame('synthetic-id', $places[0]['place_id']);
        self::assertSame("L'Haÿ-les-Roses", $places[0]['name']);
        self::assertArrayNotHasKey('unused', $places[0]);
        self::assertSame([], (new MeteosourceNormalizer())->places([]));
    }

    public function testRapidApiDailyMayOmitTimezoneWithoutInventingOne(): void
    {
        $payload = self::fixture();
        unset($payload['timezone']);
        $result = (new MeteosourceNormalizer())->daily($payload);
        self::assertNull($result['timezone']);
        self::assertNull($result['daily']['data'][0]['timezone']);
        self::assertSame('2026-11-08', $result['daily']['data'][0]['day']);
    }

    public function testRejectsMalformedPlaceIdentity(): void
    {
        $this->expectException(InvalidWeatherDataException::class);
        (new MeteosourceNormalizer())->places([['name' => 'Nancy', 'place_id' => 123]]);
    }
}
