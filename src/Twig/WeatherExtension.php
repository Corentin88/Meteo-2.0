<?php

declare(strict_types=1);

namespace App\Twig;

use App\Weather\Meteosource\WeatherLabels;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class WeatherExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('weather_fr', WeatherLabels::condition(...)),
            new TwigFilter('weather_description_fr', WeatherLabels::description(...)),
            new TwigFilter('weather_term_fr', WeatherLabels::term(...)),
            new TwigFilter('weather_alert_fr', WeatherLabels::alertTitle(...))];
    }
}
