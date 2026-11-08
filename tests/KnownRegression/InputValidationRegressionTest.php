<?php

declare(strict_types=1);

namespace App\Tests\KnownRegression;

use App\Service\InputValidationService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('known-regression')]
final class InputValidationRegressionTest extends TestCase
{
    #[DataProvider('partialCoordinates')]
    public function testPartialCoordinatesAreRejected(?string $latitude, ?string $longitude): void
    {
        $rejected = false;

        try {
            (new InputValidationService())->validateCoordinates($latitude, $longitude);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }

        self::assertTrue($rejected, 'A partially supplied coordinate pair must be rejected.');
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function partialCoordinates(): iterable
    {
        yield 'latitude missing' => [null, '0'];
        yield 'longitude missing' => ['0', null];
    }

    public function testApostropheRemainsPlainTextUntilRendering(): void
    {
        // Desired behavior: HTML escaping belongs to the output boundary.
        self::assertSame("L'Isle", (new InputValidationService())->validateCity("L'Isle"));
    }

    public function testCityLengthIsMeasuredInCharactersInsteadOfBytes(): void
    {
        $city = str_repeat('é', 26);

        try {
            $actual = (new InputValidationService())->validateCity($city);
        } catch (InvalidArgumentException) {
            self::fail('A valid city of 26 Unicode characters must not be rejected as over 50 bytes.');
        }

        self::assertSame($city, $actual);
    }
}
