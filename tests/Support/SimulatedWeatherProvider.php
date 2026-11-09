<?php

namespace App\Tests\Support;

use App\Weather\WeatherProviderInterface;

final class SimulatedWeatherProvider implements WeatherProviderInterface
{
    public function getWeatherByCity(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris'));
        $days = [];
        for ($offset = 0; $offset < 7; ++$offset) {
            $days[] = [
                'day' => $today->modify('+'.$offset.' days')->format('Y-m-d'),
                'weather' => 'Éclaircies simulées',
                'icon' => '2',
                'summary' => 'Prévision fictive pour la démonstration locale.',
                'temperature' => 12 + $offset,
                'temperature_min' => 7 + $offset,
                'temperature_max' => 15 + $offset,
                'feels_like' => 11 + $offset,
                'wind' => ['speed' => 14],
                'precipitation' => ['type' => 'Pluie simulée'],
                'probability' => ['precipitation' => 20, 'storm' => 5, 'freeze' => 10],
                'humidity' => 72,
            ];
        }

        return ['data' => $days, 'city' => $city];
    }

    public function getWeatherByCoordinates(float $lat, float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        return $this->getWeatherByCity('Position simulée');
    }
}
