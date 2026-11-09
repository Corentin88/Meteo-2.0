<?php

namespace App\Service;

use App\Weather\Tracking\WeatherApiTracker;
use App\Weather\Tracking\WeatherTrackingException;
use App\Weather\Meteosource\MeteosourceNormalizer;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class WeatherApiService
{
    private string $apiKey;

    public function __construct(
        private HttpClientInterface $client,
        private CacheInterface $cache,
        private ?WeatherApiTracker $tracker = null,
        private ?MeteosourceNormalizer $normalizer = null,
        private bool $realCallsEnabled = true,
        private bool $useDefaultCityCoordinates = false,
    ) {
        $this->apiKey = $_ENV['RAPIDAPI_KEY'];
    }

    /** @return array<mixed> */
    public function getWeatherData(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        $city = mb_substr(trim($city), 0, 50);

        return $this->forecast('weather_data_'.strtolower($city), 'city:'.$city, $idempotencyKey, $requester, function (?string $refreshId) use ($city): array {
            // Ville d'accueil connue : une seule requête, sans recherche de lieu.
            if ($this->useDefaultCityCoordinates && $this->normalizer !== null && mb_strtolower($city) === 'nancy') {
                $forecast = $this->request('daily', 'lat=48.6921&lon=6.1844&language=fr&units=metric', $refreshId);
                $forecast['location'] = ['name' => 'Nancy', 'lat' => 48.6921, 'lon' => 6.1844];

                return $forecast;
            }
            $locations = $this->cache->get('meteosource_places_'.hash('sha256', mb_strtolower($city)), function (ItemInterface $item) use ($city, $refreshId): array {
                $item->expiresAfter(2592000);

                return $this->request('find_places', 'text='.urlencode($city).'&language=fr', $refreshId);
            });
            if (empty($locations) || !isset($locations[0]['place_id'])) {
                throw new \Exception('Aucun emplacement trouvé pour cette ville');
            }

            $forecast = $this->request('daily', 'place_id='.urlencode($locations[0]['place_id']).'&language=fr&units=metric', $refreshId);
            if ($this->normalizer !== null) {
                $forecast['location'] = $locations[0];
            }

            return $forecast;
        });
    }

    /** @return array<mixed> */
    public function getWeatherCoord(?float $lat, ?float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        if ($lat === null || $lon === null) {
            throw new \Exception('Coordonnées manquantes');
        }
        $lat = round($lat, 4);
        $lon = round($lon, 4);

        return $this->forecast('weather_coords_'.$lat.'_'.$lon, 'coordinates:'.$lat.','.$lon, $idempotencyKey, $requester,
            fn (?string $refreshId): array => $this->request('daily', "lat={$lat}&lon={$lon}&language=fr&units=metric", $refreshId),
        );
    }

    /**
     * @param callable(?string): array<mixed> $fetch
     * @return array<mixed>
     */
    private function forecast(string $cacheKey, string $location, ?string $key, string $requester, callable $fetch): array
    {
        if ($this->normalizer !== null) {
            // N'utilise pas les anciennes entrées brutes ou leurs clés d'idempotence.
            $cacheKey = 'meteosource_v1_'.$cacheKey;
            $location = 'meteosource_v1:'.$location;
        }
        $staleKey = $cacheKey.'_last_success';
        $cached = fn (?string $refreshId): array => $this->cache->get($cacheKey, function (ItemInterface $item) use ($refreshId, $location, $requester, $fetch, $staleKey): array {
            $item->expiresAfter(43200);

            $result = $this->tracker !== null && $refreshId === null
                ? $this->tracker->refresh($location, null, $requester, $fetch)
                : $fetch($refreshId);
            $this->cache->delete($staleKey);
            $this->cache->get($staleKey, function (ItemInterface $item) use ($result): array {
                $item->expiresAfter(604800);

                return $result;
            });

            return $result;
        });

        // Le cache reste consultable sans SQL. Une clé explicite est toujours vérifiée.
        try {
            return $key !== null && $this->tracker !== null
                ? $this->tracker->refresh($location, $key, $requester, $cached)
                : $cached(null);
        } catch (\Throwable $error) {
            // Une clé explicite conserve les garanties d'idempotence et ses erreurs.
            if ($key !== null) {
                throw $error;
            }
            /** @var array<mixed>|null $stale */
            $stale = $this->cache->get($staleKey, function (ItemInterface $item): ?array {
                $item->expiresAfter(0);

                return null;
            });
            if (!is_array($stale)) {
                throw $error;
            }
            $stale['stale'] = true;
            // Évite qu'une visite répétée martèle la source indisponible.
            $this->cache->get($cacheKey, function (ItemInterface $item) use ($stale): array {
                $item->expiresAfter(60);

                return $stale;
            });

            return $stale;
        }
    }

    /** @return array<mixed> */
    private function request(string $endpoint, string $query, ?string $refreshId): array
    {
        if (!$this->realCallsEnabled) {
            throw new WeatherTrackingException('real_calls_disabled');
        }
        if ($this->apiKey === '') {
            throw new WeatherTrackingException('api_key_unavailable');
        }
        $request = fn (): ResponseInterface => $this->client->request('GET', 'https://ai-weather-by-meteosource.p.rapidapi.com/'.$endpoint.'?'.$query, [
            'headers' => [
                'x-rapidapi-host' => 'ai-weather-by-meteosource.p.rapidapi.com',
                'x-rapidapi-key' => $this->apiKey,
            ],
            'max_redirects' => 0,
            'timeout' => 10,
            'max_duration' => 15,
        ]);
        $decode = function (ResponseInterface $response) use ($endpoint): array {
            if ($endpoint !== 'find_places') {
                $data = $response->toArray();

                return $this->normalizer?->daily($data) ?? $data;
            }
            $content = $response->getContent();
            try {
                $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw new \Exception('Aucun emplacement trouvé pour cette ville', 0, $error);
            }
            if (!is_array($data)) {
                throw new \Exception('Aucun emplacement trouvé pour cette ville');
            }

            return $this->normalizer?->places($data) ?? $data;
        };

        return $this->tracker !== null && $refreshId !== null
            ? $this->tracker->attempt($refreshId, $endpoint, $request, $decode)
            : $decode($request());
    }
}
