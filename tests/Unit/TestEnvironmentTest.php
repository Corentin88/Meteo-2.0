<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class TestEnvironmentTest extends TestCase
{
    public function testEveryEnvironmentApiSelectsTest(): void
    {
        self::assertSame('test', $_ENV['APP_ENV']);
        self::assertSame('test', $_SERVER['APP_ENV']);
        self::assertSame('test', getenv('APP_ENV'));
    }

    public function testProviderSettingsAreFictitiousRegardlessOfTheHost(): void
    {
        self::assertSame('meteo-test-fake-key', $_ENV['RAPIDAPI_KEY']);
        self::assertSame($_ENV['RAPIDAPI_KEY'], $_SERVER['RAPIDAPI_KEY']);
        self::assertSame($_ENV['RAPIDAPI_KEY'], getenv('RAPIDAPI_KEY'));
        self::assertSame('MeteoV2-UnitTests-Fake', $_ENV['USERAGENT']);
        self::assertSame('database.invalid', parse_url($_ENV['DATABASE_URL'], PHP_URL_HOST));
        self::assertSame($_ENV['DATABASE_URL'], getenv('DATABASE_URL'));
        self::assertSame('UTC', date_default_timezone_get());
    }
}
