<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Weather\Meteosource\WeatherLabels;
use App\Weather\Meteosource\MeteosourceNormalizer;
use PHPUnit\Framework\TestCase;

final class WeatherLabelsTest extends TestCase
{
    public function testKnownUnknownAndFrenchConditions(): void
    {
        self::assertSame('Risque de pluie', WeatherLabels::condition('psbl_rain'));
        self::assertSame('Très nuageux', WeatherLabels::condition('Mostly cloudy'));
        self::assertSame('Nuageux', WeatherLabels::condition('Nuageux'));
        self::assertSame('Couvert', WeatherLabels::description('Couvert'));
        self::assertSame('Faibles averses', WeatherLabels::description('Faibles averses'));
        self::assertSame('Averses', WeatherLabels::description('Averses'));
        self::assertSame('Conditions météo non précisées', WeatherLabels::condition('new_provider_code'));
        self::assertSame('Ciel couvert avec pluie faible', WeatherLabels::description('Ciel couvert avec pluie faible'));
        self::assertSame('Description détaillée indisponible en français.', WeatherLabels::description('Rain expected this afternoon.'));
        self::assertSame('Pleine lune', WeatherLabels::term('full_moon', 'phase'));
        self::assertSame('Modérée', WeatherLabels::term('Moderate', 'severity'));
        self::assertSame('Ouest', WeatherLabels::term('W', 'direction'));
        self::assertSame('Aucune', WeatherLabels::term('none', 'precipitation'));
    }

    public function testEveryObservedFixtureConditionHasATranslation(): void
    {
        $codes = [];
        $visit = static function (mixed $value) use (&$visit, &$codes): void {
            if (!is_array($value)) { return; }
            foreach ($value as $key => $child) {
                if ($key === 'weather' && is_string($child)) { $codes[$child] = true; }
                $visit($child);
            }
        };
        foreach (glob(dirname(__DIR__).'/Fixtures/meteosource-reference/*.json') ?: [] as $path) {
            $visit(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
        }
        self::assertNotEmpty($codes);
        foreach (array_keys($codes) as $code) {
            self::assertArrayHasKey($code, WeatherLabels::CONDITIONS);
            self::assertNotSame($code, WeatherLabels::condition($code));
        }
    }

    public function testTranslationNeverChangesTheOriginalCodeOrIcon(): void
    {
        $payload = MeteosourceNormalizerTest::fixture();
        $payload['daily']['data'][0]['weather'] = 'psbl_rain';
        $row = (new MeteosourceNormalizer())->daily($payload)['daily']['data'][0];
        self::assertSame('Risque de pluie', WeatherLabels::condition($row['weather']));
        self::assertSame('psbl_rain', $row['weather']);
        self::assertSame('4', $row['icon']);
    }
}
