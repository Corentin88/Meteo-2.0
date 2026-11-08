<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\InputValidationService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InputValidationServiceTest extends TestCase
{
    #[DataProvider('validCities')]
    public function testValidCityPreservesPlainText(string $input, string $expected): void
    {
        self::assertSame($expected, (new InputValidationService())->validateCity($input));
    }

    /** @return iterable<string, array{string, string}> */
    public static function validCities(): iterable
    {
        yield 'ASCII' => ['Nancy', 'Nancy'];
        yield 'surrounding spaces' => ['  Nancy  ', 'Nancy'];
        yield 'accent' => ['Épinal', 'Épinal'];
        yield 'hyphen' => ['Saint-Dié', 'Saint-Dié'];
        yield 'two characters' => ['Eu', 'Eu'];
        yield 'fifty ASCII characters' => [str_repeat('a', 50), str_repeat('a', 50)];
    }

    #[DataProvider('invalidCities')]
    public function testInvalidCityIsRejected(?string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new InputValidationService())->validateCity($input);
    }

    /** @return iterable<string, array{?string}> */
    public static function invalidCities(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'whitespace only' => ['   '];
        yield 'one ASCII character' => ['a'];
        yield 'over fifty characters' => [str_repeat('a', 51)];
        yield 'HTML' => ['<script>'];
        yield 'digits' => ['City123'];
    }

    #[DataProvider('validCoordinates')]
    public function testCoordinatesIncludeZeroAndBounds(
        string $latitude,
        string $longitude,
        float $expectedLatitude,
        float $expectedLongitude,
    ): void {
        self::assertSame(
            ['lat' => $expectedLatitude, 'lon' => $expectedLongitude],
            (new InputValidationService())->validateCoordinates($latitude, $longitude),
        );
    }

    /** @return iterable<string, array{string, string, float, float}> */
    public static function validCoordinates(): iterable
    {
        // Synthetic boundary cases, never coordinates acquired from a user.
        yield 'origin' => ['0', '0', 0.0, 0.0];
        yield 'zero latitude' => ['0', '180', 0.0, 180.0];
        yield 'zero longitude' => ['90', '0', 90.0, 0.0];
        yield 'lower bounds' => ['-90', '-180', -90.0, -180.0];
        yield 'upper bounds' => ['90', '180', 90.0, 180.0];
    }

    #[DataProvider('missingCoordinates')]
    public function testMissingCoordinatesReturnNull(?string $latitude, ?string $longitude): void
    {
        self::assertNull((new InputValidationService())->validateCoordinates($latitude, $longitude));
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function missingCoordinates(): iterable
    {
        yield 'both missing' => [null, null];
    }

    #[DataProvider('invalidCoordinates')]
    public function testInvalidCoordinatesAreRejected(string $latitude, string $longitude): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new InputValidationService())->validateCoordinates($latitude, $longitude);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidCoordinates(): iterable
    {
        yield 'latitude below bounds' => ['-91', '0'];
        yield 'latitude above bounds' => ['91', '0'];
        yield 'longitude below bounds' => ['0', '-181'];
        yield 'longitude above bounds' => ['0', '181'];
        yield 'nonnumeric latitude' => ['north', '0'];
        yield 'nonnumeric longitude' => ['0', 'east'];
        yield 'empty latitude' => ['', '0'];
        yield 'empty longitude' => ['0', ''];
    }
}
