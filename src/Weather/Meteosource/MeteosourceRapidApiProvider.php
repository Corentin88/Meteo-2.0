<?php

declare(strict_types=1);

namespace App\Weather\Meteosource;

use App\Service\InputValidationService;
use App\Service\WeatherRetrievalService;
use App\Weather\WeatherProviderInterface;

final class MeteosourceRapidApiProvider implements WeatherProviderInterface
{
    public function __construct(private WeatherRetrievalService $weather, private InputValidationService $validation)
    {
    }

    public function getWeatherByCity(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        return $this->weather->getWeatherByCity($this->validation->validateCity($city), $idempotencyKey, $requester);
    }

    public function getWeatherByCoordinates(float $lat, float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        if (!is_finite($lat) || !is_finite($lon) || abs($lat) > 90 || abs($lon) > 180) {
            throw new \InvalidArgumentException('Coordonnées invalides');
        }

        return $this->weather->getWeatherByCoordinates($lat, $lon, $idempotencyKey, $requester);
    }
}
