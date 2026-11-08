<?php

namespace App\Service;

use App\Weather\Tracking\WeatherApiTracker;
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
    ) {
        $this->apiKey = $_ENV['RAPIDAPI_KEY'];
    }

    /** @return array<mixed> */
    public function getWeatherData(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        $city = mb_substr(trim($city), 0, 50);

        return $this->forecast('weather_data_'.strtolower($city), 'city:'.$city, $idempotencyKey, $requester, function (?string $refreshId) use ($city): array {
            $locations = $this->request('find_places', 'text='.urlencode($city).'&language=fr', $refreshId);
            if (empty($locations) || !isset($locations[0]['place_id'])) {
                throw new \Exception('Aucun emplacement trouvé pour cette ville');
            }

            return $this->request('daily', 'place_id='.urlencode($locations[0]['place_id']).'&language=fr&units=metric', $refreshId);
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
        $cached = fn (?string $refreshId): array => $this->cache->get($cacheKey, function (ItemInterface $item) use ($refreshId, $location, $requester, $fetch): array {
            $item->expiresAfter(43200);

            return $this->tracker !== null && $refreshId === null
                ? $this->tracker->refresh($location, null, $requester, $fetch)
                : $fetch($refreshId);
        });

        // Le cache reste consultable sans SQL. Une clé explicite est toujours vérifiée.
        return $key !== null && $this->tracker !== null
            ? $this->tracker->refresh($location, $key, $requester, $cached)
            : $cached(null);
    }

    /** @return array<mixed> */
    private function request(string $endpoint, string $query, ?string $refreshId): array
    {
        $request = fn (): ResponseInterface => $this->client->request('GET', 'https://ai-weather-by-meteosource.p.rapidapi.com/'.$endpoint.'?'.$query, [
            'headers' => [
                'x-rapidapi-host' => 'ai-weather-by-meteosource.p.rapidapi.com',
                'x-rapidapi-key' => $this->apiKey,
            ],
            'max_redirects' => 0,
            'timeout' => 10,
            'max_duration' => 15,
        ]);
        $decode = static function (ResponseInterface $response) use ($endpoint): array {
            if ($endpoint !== 'find_places') {
                return $response->toArray();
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

            return $data;
        };

        return $this->tracker !== null && $refreshId !== null
            ? $this->tracker->attempt($refreshId, $endpoint, $request, $decode)
            : $decode($request());
    }
}
