<?php

namespace App\Service;

use App\Weather\Tracking\WeatherApiTracker;
use App\Weather\Tracking\WeatherTrackingException;
use App\Weather\Meteosource\MeteosourceNormalizer;
use App\Weather\Meteosource\WeatherEndpoint;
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
        private ?GeocodingService $geocodingService = null,
    ) {
        $this->apiKey = $_ENV['RAPIDAPI_KEY'];
    }

    /** @return array<mixed> */
    public function getWeatherData(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array
    {
        $city = mb_substr(trim($city), 0, 50);

        return $this->forecast('weather_data_'.mb_strtolower($city), 'city:'.$city, $idempotencyKey, $requester, function (?string $refreshId) use ($city): array {
            // Ville d'accueil connue : une seule requête, sans recherche de lieu.
            if ($this->useDefaultCityCoordinates && mb_strtolower($city) === 'nancy') {
                $forecast = $this->request('daily', 'lat=48.6921&lon=6.1844&language=fr&units=metric', $refreshId);
                if ($this->normalizer !== null) {
                    $forecast['location'] = ['name' => 'Nancy', 'lat' => 48.6921, 'lon' => 6.1844];
                }

                return $forecast;
            }
            if ($this->geocodingService === null) {
                throw new \RuntimeException('Résolution Nominatim indisponible.');
            }
            $location = $this->geocodingService->resolveCity($city);
            $forecast = $this->request('daily', 'lat='.$location['lat'].'&lon='.$location['lon'].'&language=fr&units=metric', $refreshId);
            if ($this->normalizer !== null) {
                $forecast['location'] = $location;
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

    /** @return array<mixed> */
    public function getSection(WeatherEndpoint $endpoint, float $lat, float $lon): array
    {
        if (!$endpoint->dashboard() || !is_finite($lat) || !is_finite($lon) || abs($lat) > 90 || abs($lon) > 180) {
            throw new \InvalidArgumentException('Section ou coordonnées invalides');
        }
        $lat = round($lat, 4);
        $lon = round($lon, 4);
        $key = 'weather_section_'.$endpoint->value.'_'.$lat.'_'.$lon;
        $query = "lat={$lat}&lon={$lon}&language=fr";
        if (!in_array($endpoint, [WeatherEndpoint::Alerts, WeatherEndpoint::Astro], true)) {
            $query .= '&units=metric';
        }
        return $this->forecast($key, $endpoint->value.':'.$lat.','.$lon, null, 'dashboard-section',
            fn (?string $id): array => $this->request($endpoint->value, $query, $id), $endpoint->ttl());
    }

    /** Chargement automatique borné : les échecs secondaires ne bloquent pas la journée.
     * @return array<string, mixed>
     */
    public function dashboardSections(float $lat, float $lon): array
    {
        $cached = $this->cachedSections($lat, $lon);
        if (!$this->realCallsEnabled) { return $cached; }
        foreach ([WeatherEndpoint::Current, WeatherEndpoint::Hourly, WeatherEndpoint::Astro, WeatherEndpoint::Alerts] as $endpoint) {
            if (isset($cached['sectionMetadata'][$endpoint->value]) && !$cached['sectionMetadata'][$endpoint->value]['stale']) { continue; }
            // Les alertes sont interrogées au plus toutes les six heures automatiquement.
            // Une courte pause empêche les erreurs froides de consommer le quota à chaque navigation.
            $backoff = match ($endpoint) { WeatherEndpoint::Alerts => 21600, WeatherEndpoint::Astro => 3600, default => 120 };
            $gate = 'weather_auto_'.$endpoint->value.'_'.round($lat, 4).'_'.round($lon, 4);
            $this->cache->get($gate, function (ItemInterface $item) use ($endpoint, $lat, $lon, $backoff): bool {
                $item->expiresAfter($backoff);
                try { $this->getSection($endpoint, $lat, $lon); } catch (\Throwable) { return false; }
                return true;
            }, 0);
        }
        return $this->cachedSections($lat, $lon);
    }

    /** Lecture seule des compléments : aucun callback ne contacte le fournisseur.
     * @phpstan-impure
     * @return array<string, mixed>
     */
    public function cachedSections(float $lat, float $lon): array
    {
        $result = [];
        foreach ([WeatherEndpoint::Current, WeatherEndpoint::Hourly, WeatherEndpoint::Astro, WeatherEndpoint::Alerts] as $endpoint) {
            $key = 'meteosource_v1_weather_section_'.$endpoint->value.'_'.round($lat, 4).'_'.round($lon, 4);
            $read = function (string $key): mixed {
                return $this->cache->get($key, static function (ItemInterface $item): mixed {
                    $item->expiresAfter(0);
                    return null;
                }, 0);
            };
            /** @var mixed $data */
            $data = $read($key);
            $stale = !is_array($data);
            if ($stale) {
                /** @var mixed $data */
                $data = $read($key.'_last_success');
            }
            if (!is_array($data)) {
                continue;
            }
            $stamp = isset($data['fetchedAt']) && is_string($data['fetchedAt']) ? strtotime($data['fetchedAt']) : false;
            if ($stamp === false || $stamp < time() - 604800) {
                continue;
            }
            $stale = $stale || ($data['stale'] ?? false) || $stamp + $endpoint->ttl() <= time();
            $fields = match ($endpoint) {
                WeatherEndpoint::Current => ['current'], WeatherEndpoint::Hourly => ['hourly'],
                WeatherEndpoint::Astro => ['astronomy', 'astro'], WeatherEndpoint::Alerts => ['alerts', 'alertsStatus'],
            };
            $result = array_replace($result, array_intersect_key($data, array_flip($fields)));
            $result['sectionMetadata'][$endpoint->value] = ['fetchedAt' => $data['fetchedAt'], 'stale' => $stale];
            $result['timezone'] ??= $data['timezone'] ?? null;
        }
        return $result;
    }

    /**
     * @param callable(?string): array<mixed> $fetch
     * @return array<mixed>
     */
    private function forecast(string $cacheKey, string $location, ?string $key, string $requester, callable $fetch, int $ttl = 43200): array
    {
        if ($this->normalizer !== null) {
            // N'utilise pas les anciennes entrées brutes ou leurs clés d'idempotence.
            $cacheKey = 'meteosource_v1_'.$cacheKey;
            $location = 'meteosource_v1:'.$location;
        }
        $staleKey = $cacheKey.'_last_success';
        $cached = fn (?string $refreshId): array => $this->cache->get($cacheKey, function (ItemInterface $item) use ($refreshId, $location, $requester, $fetch, $staleKey, $ttl): array {
            $item->expiresAfter($ttl);

            $result = $this->tracker !== null && $refreshId === null
                ? $this->tracker->refresh($location, null, $requester, $fetch)
                : $fetch($refreshId);
            $this->cache->delete($staleKey);
            $this->cache->get($staleKey, function (ItemInterface $item) use ($result): array {
                $item->expiresAfter(604800);

                return $result;
            });

            return $result;
        }, 0);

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
            $data = $response->toArray();
            return $this->normalizer?->endpoint(WeatherEndpoint::from($endpoint), $data) ?? $data;
        };

        $result = $this->tracker !== null && $refreshId !== null
            ? $this->tracker->attempt($refreshId, $endpoint, $request, $decode)
            : $decode($request());
        // Si une route renvoie plusieurs sections, les répartir dans leurs caches
        // sans nouvel appel ni fausse date d'acquisition.
        foreach ([WeatherEndpoint::Current, WeatherEndpoint::Hourly, WeatherEndpoint::Astro, WeatherEndpoint::Alerts] as $section) {
            if ($section->value === $endpoint || !in_array($section->value, $result['availableSections'] ?? [], true)) { continue; }
            parse_str($query, $params);
            if (!isset($params['lat'], $params['lon'])) { continue; }
            $key = 'meteosource_v1_weather_section_'.$section->value.'_'.round((float) $params['lat'], 4).'_'.round((float) $params['lon'], 4);
            $this->cache->get($key, static function (ItemInterface $item) use ($result, $section): array {
                $item->expiresAfter($section->ttl());
                return $result;
            }, 0);
            $this->cache->get($key.'_last_success', static function (ItemInterface $item) use ($result): array {
                $item->expiresAfter(604800);
                return $result;
            }, 0);
        }
        return $result;
    }
}
