<?php

namespace App\Weather;

interface WeatherProviderInterface
{
    /** @return array{data: array<mixed>, city: string, stale?: bool, fetchedAt?: ?string} */
    public function getWeatherByCity(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array;

    /** @return array{data: array<mixed>, city: string, stale?: bool, fetchedAt?: ?string} */
    public function getWeatherByCoordinates(float $lat, float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array;
}
