<?php

namespace App\Weather;

interface WeatherProviderInterface
{
    /** @return array<string, mixed> */
    public function getWeatherByCity(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array;

    /** @return array<string, mixed> */
    public function getWeatherByCoordinates(float $lat, float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array;
}
