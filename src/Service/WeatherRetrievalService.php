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
        private LoggerInterface $logger,
        private bool $reverseGeocodingEnabled = true,
        private bool $autoLoadSections = false,
    ) {}

    /**
     * Récupère les données météo par coordonnées GPS
     */
    public function getWeatherByCoordinates(float $lat, float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        try {
            $dailyData = $this->weatherApiService->getWeatherCoord($lat, $lon, $idempotencyKey, $requester);
            try {
                $city = $this->reverseGeocodingEnabled ? ($this->geocodingService->getCityFromCoords($lat, $lon) ?? 'Position actuelle') : 'Position actuelle';
            } catch (\Exception) {
                $this->logger->warning('Nom du lieu indisponible pour la météo GPS.');
                $city = 'Position actuelle';
            }
            
            if (isset($dailyData['source'])) { $dailyData['location'] ??= ['lat' => $lat, 'lon' => $lon, 'name' => $city]; }
            return array_replace(['data' => $dailyData, 'city' => $city] + array_intersect_key($dailyData, array_flip(['stale', 'fetchedAt', 'current', 'hourly', 'astronomy', 'astro', 'alerts', 'alertsStatus', 'location', 'timezone'])), $this->sections($lat, $lon));
            
        } catch (WeatherTrackingException|HttpExceptionInterface $e) {
            // Conserve le motif quota/idempotence et le Retry-After du fournisseur.
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Impossible de récupérer la météo GPS.', ['exception_type' => $e::class]);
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
        
        $result = ['data' => $dailyData, 'city' => $apiResponse['location']['name'] ?? $city] + array_intersect_key($apiResponse, array_flip(['stale', 'fetchedAt', 'current', 'hourly', 'astronomy', 'astro', 'alerts', 'alertsStatus', 'location', 'timezone']));
        if (isset($apiResponse['location']['lat'], $apiResponse['location']['lon'])) {
            $result = array_replace($result, $this->sections((float) $apiResponse['location']['lat'], (float) $apiResponse['location']['lon']));
        }
        return $result;
    }
    /** @return array<string, mixed> */
    private function sections(float $lat, float $lon): array
    {
        return $this->autoLoadSections
            ? $this->weatherApiService->dashboardSections($lat, $lon)
            : $this->weatherApiService->cachedSections($lat, $lon);
    }

}
