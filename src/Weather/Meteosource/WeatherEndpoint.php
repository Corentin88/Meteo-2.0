<?php

declare(strict_types=1);

namespace App\Weather\Meteosource;

enum WeatherEndpoint: string
{
    case Current = 'current';
    case Daily = 'daily';
    case Hourly = 'hourly';
    case Astro = 'astro';
    case Alerts = 'alerts';
    // Réservés aux futures vues, jamais préchargés par le dashboard.
    case Historical = 'historical_weather';
    case Statistics = 'weather_statistics';

    public function ttl(): int
    {
        return match ($this) {
            self::Current => 1800,
            self::Hourly => 3600,
            self::Alerts => 900,
            self::Astro => 86400,
            default => 43200,
        };
    }

    public function dashboard(): bool
    {
        return !in_array($this, [self::Historical, self::Statistics], true);
    }
}
