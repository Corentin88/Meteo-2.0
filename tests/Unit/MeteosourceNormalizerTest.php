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

    public function testPreservesRealDailyDetailsAndZeroPrecipitation(): void
    {
        $payload = self::fixture();
        $payload['daily']['data'][0] += ['pressure' => 1021.4, 'visibility' => 23.5, 'cloud_cover' => 40, 'dew_point' => -3.2, 'uv_index' => 1.2];
        $payload['daily']['data'][0]['wind'] += ['gusts' => 7, 'dir' => 'W', 'angle' => 270];
        $day = (new MeteosourceNormalizer())->daily($payload)['daily']['data'][0];
        self::assertSame(1021.4, $day['pressure']);
        self::assertSame(0.0, $day['precipitation']['total']);
        self::assertSame(25.2, $day['wind']['gusts']);
        self::assertSame('W', $day['wind']['dir']);
        self::assertSame(23.5, $day['visibility']);
        self::assertSame(-3.2, $day['dew_point']);
    }

    public function testNormalizesEverySectionOfASingleResponseWithoutCreatingMissingData(): void
    {
        $payload = self::fixture();
        $payload['current'] = ['date' => '2026-11-08T10:30:00+01:00', 'temperature' => 0, 'humidity' => 75];
        $payload['hourly'] = ['data' => [['date' => '2026-11-08T11:00:00+01:00', 'temperature' => 2]]];
        $payload['daily']['data'][0]['astro']['sun'] = ['rise' => '2026-11-08T07:30:00+01:00', 'set' => '17:30:00'];
        $payload['alerts'] = ['data' => [['event' => 'Alerte fictive de test', 'description' => '<script>test</script>']]];
        $result = (new MeteosourceNormalizer())->daily($payload);
        self::assertSame(0.0, $result['current']['temperature']);
        self::assertNull($result['current']['feels_like']);
        self::assertSame('2026-11-08T10:30:00+01:00', $result['current']['observedAt']);
        self::assertCount(1, $result['hourly']);
        self::assertSame('2026-11-08T17:30:00', $result['astronomy']['set']);
        self::assertSame('queried', $result['alertsStatus']);
        self::assertCount(1, $result['alerts']);
    }

    public function testAbsentSectionsStayUnavailableAndUnstampedObservationIsNotInvented(): void
    {
        $payload = self::fixture();
        $payload['current'] = ['temperature' => 12];
        $result = (new MeteosourceNormalizer())->daily($payload);
        self::assertNull($result['current']);
        self::assertSame([], $result['hourly']);
        self::assertNull($result['astronomy']);
        self::assertSame('unavailable', $result['alertsStatus']);
        self::assertNull($result['daily']['data'][1]['pressure']);
        self::assertNull($result['daily']['data'][1]['precipitation']['total']);
    }
}
