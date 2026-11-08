<?php

declare(strict_types=1);

namespace App\Tests\KnownRegression;

use App\Service\WeatherFormattingService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('known-regression')]
final class WeatherFormattingRegressionTest extends TestCase
{
    public function testMissingForecastDateIsRejectedInsteadOfInventingToday(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $rejected = false;

        try {
            (new WeatherFormattingService())->formatDates([['temperature' => 0.0]]);
        } catch (InvalidArgumentException) {
            $rejected = true;
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        self::assertTrue($rejected, 'A forecast without a day must be rejected, never dated using now.');
    }
}
