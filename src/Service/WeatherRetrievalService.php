<?php

namespace App\Service;

use Psr\Log\LoggerInterface;

class WeatherRetrievalService implements \App\Weather\WeatherProviderInterface
{
    public function __construct(
        private WeatherApiService $weatherApiService,
        private GeocodingService $geocodingService,
        private LoggerInterface $logger
    ) {}

    /**
     * Récupère les données météo par coordonnées GPS
     */
    public function getWeatherByCoordinates(float $lat, float $lon): array
    {
        try {
            $dailyData = $this->weatherApiService->getWeatherCoord($lat, $lon);
            $city = $this->geocodingService->getCityFromCoords($lat, $lon) ?? 'Position actuelle';
            
            return ['data' => $dailyData, 'city' => $city];
            
        } catch (\Exception $e) {
            $this->logger->error('Erreur getWeatherCoord: ' . $e->getMessage());
            throw new \RuntimeException('Impossible de récupérer la météo pour ces coordonnées');
        }
    }

    /**
     * Récupère les données météo par ville
     */
    public function getWeatherByCity(string $city): array
    {
        // WeatherApiService utilise le cache Symfony, sans second cache SQL.
        $apiResponse = $this->weatherApiService->getWeatherData($city);
        $dailyData = $apiResponse['daily']['data'] ?? $apiResponse['daily'] ?? [];

        if (empty($dailyData)) {
            throw new \RuntimeException("Aucune donnée météo disponible pour {$city}");
        }
        
        return ['data' => $dailyData, 'city' => $city];
    }
}
