<?php

namespace App\Weather;

interface WeatherProviderInterface
{
    /** @return array{data: array<mixed>, city: string} */
    public function getWeatherByCity(string $city): array;

    /** @return array{data: array<mixed>, city: string} */
    public function getWeatherByCoordinates(float $lat, float $lon): array;
}
