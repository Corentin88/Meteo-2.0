<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use App\Weather\Tracking\WeatherTrackingException;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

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
    public function getWeatherByCoordinates(float $lat, float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        try {
            $dailyData = $this->weatherApiService->getWeatherCoord($lat, $lon, $idempotencyKey, $requester);
            try {
                $city = $this->geocodingService->getCityFromCoords($lat, $lon) ?? 'Position actuelle';
            } catch (\Exception) {
                $this->logger->warning('Nom du lieu indisponible pour la météo GPS.');
                $city = 'Position actuelle';
            }
            
            return ['data' => $dailyData, 'city' => $city] + array_intersect_key($dailyData, array_flip(['stale', 'fetchedAt']));
            
        } catch (WeatherTrackingException|HttpExceptionInterface $e) {
            // Conserve le motif quota/idempotence et le Retry-After du fournisseur.
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Erreur getWeatherCoord: ' . $e->getMessage());
            throw new \RuntimeException('Impossible de récupérer la météo pour ces coordonnées');
        }
    }

    /**
     * Récupère les données météo par ville
     */
    public function getWeatherByCity(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        // WeatherApiService utilise le cache Symfony, sans second cache SQL.
        $apiResponse = $this->weatherApiService->getWeatherData($city, $idempotencyKey, $requester);
        $dailyData = $apiResponse['daily']['data'] ?? $apiResponse['daily'] ?? [];

        if (empty($dailyData)) {
            throw new \RuntimeException("Aucune donnée météo disponible pour {$city}");
        }
        
        return ['data' => $dailyData, 'city' => $apiResponse['location']['name'] ?? $city] + array_intersect_key($apiResponse, array_flip(['stale', 'fetchedAt']));
    }
}
