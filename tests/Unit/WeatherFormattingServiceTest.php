<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\WeatherFormattingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WeatherFormattingServiceTest extends TestCase
{
    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);
        parent::tearDown();
    }

    /**
     * @param array<mixed> $input
     * @param array<mixed> $expected
     */
    #[DataProvider('weatherShapes')]
    public function testNormalizesSupportedDailyShapes(array $input, array $expected): void
    {
        self::assertSame($expected, (new WeatherFormattingService())->normalizeWeatherData($input));
    }

    /** @return iterable<string, array{array<mixed>, array<mixed>}> */
    public static function weatherShapes(): iterable
    {
        $days = [['day' => '2024-01-01', 'temperature' => 0.0]];

        yield 'nested data' => [['daily' => ['data' => $days]], $days];
        yield 'daily list' => [['daily' => $days], $days];
        yield 'already normalized' => [$days, $days];
        yield 'empty input' => [[], []];
    }

    public function testFormatsFixedDatesWithoutLosingValues(): void
    {
        $input = [['day' => '2024-01-01', 'temperature' => 0.0]];
        $output = (new WeatherFormattingService())->formatDates($input);

        self::assertCount(1, $output);
        self::assertSame('2024-01-01', $output[0]['day']);
        self::assertSame(0.0, $output[0]['temperature']);
        self::assertStringContainsString('janvier', $output[0]['formattedDay']);
        self::assertStringContainsString('2024', $output[0]['formattedDay']);
        self::assertArrayNotHasKey('formattedDay', $input[0]);
    }

    public function testFormatsEmptyListAsEmptyList(): void
    {
        self::assertSame([], (new WeatherFormattingService())->formatDates([]));
    }

    public function testTemplateDataPreservesZeroMeasurements(): void
    {
        $today = [
            'temperature' => 0.0,
            'temperature_min' => 0.0,
            'temperature_max' => 0.0,
            'feels_like' => 0.0,
            'wind' => ['speed' => 0.0],
            'probability' => ['precipitation' => 0.0, 'storm' => 0.0, 'freeze' => 0.0],
            'humidity' => 0.0,
        ];
        $output = (new WeatherFormattingService())->prepareTemplateData($today, [$today]);

        foreach ([
            'temperature', 'temperatureMin', 'temperatureMax', 'feelsLike',
            'windSpeed', 'probabilityPrecipitation', 'probabilityStorm',
            'probabilityFreeze', 'humidity',
        ] as $field) {
            self::assertSame(0.0, $output[$field], $field);
        }
        self::assertSame([], $output['dailyData']);
    }

    public function testMissingMeasurementsStayNullInsteadOfBecomingZero(): void
    {
        $output = (new WeatherFormattingService())->prepareTemplateData([], []);

        foreach ([
            'temperature', 'temperatureMin', 'temperatureMax', 'feelsLike',
            'windSpeed', 'probabilityPrecipitation', 'probabilityStorm',
            'probabilityFreeze', 'humidity',
        ] as $field) {
            self::assertNull($output[$field], $field);
        }
        self::assertSame('', $output['summary']);
        self::assertSame('', $output['precipitationType']);
        self::assertSame([], $output['dailyData']);
    }

    public function testTemplateForecastIncludesAtMostSixDaysAfterToday(): void
    {
        $days = [];
        for ($day = 1; $day <= 8; ++$day) {
            $days[] = ['day' => sprintf('2024-01-%02d', $day)];
        }

        $output = (new WeatherFormattingService())->prepareTemplateData($days[0], $days);

        self::assertCount(6, $output['dailyData']);
        self::assertSame('2024-01-02', $output['dailyData'][0]['day']);
        self::assertSame('2024-01-07', $output['dailyData'][5]['day']);
    }
}
