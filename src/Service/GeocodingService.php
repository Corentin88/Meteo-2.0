<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Component\Lock\LockFactory;

class GeocodingService
{
    private HttpClientInterface $client;
    private string $UserAgent;

    public function __construct(HttpClientInterface $client, private ?CacheInterface $cache = null, private ?LockFactory $lockFactory = null, private string $baseUrl = 'https://nominatim.openstreetmap.org')
    {
        $this->client = $client;
        $this->UserAgent = $_ENV['USERAGENT'];
    }

    /** @return array{name: string, lat: float, lon: float, id: string} */
    public function resolveCity(string $city): array
    {
        $city = (new InputValidationService())->validateCity($city);
        $fetch = function () use ($city): array {
            $lock = $this->lockFactory?->createLock('nominatim-global');
            if ($lock !== null && !$lock->acquire()) {
                throw new \RuntimeException('Recherche de ville déjà en cours.');
            }
            try {
                if ($this->cache !== null) {
                    $reserved = false;
                    $this->cache->get('nominatim_global_second', static function (ItemInterface $item) use (&$reserved): int {
                        $item->expiresAfter(1);
                        $reserved = true;
                        return time();
                    }, 0);
                    if (!$reserved) { throw new \RuntimeException('Recherche de ville temporairement limitée.'); }
                }
                $rows = $this->client->request('GET', rtrim($this->baseUrl, '/').'/search', [
                    'query' => ['q' => $city, 'format' => 'jsonv2', 'limit' => 1, 'addressdetails' => 1, 'accept-language' => 'fr'],
                    'headers' => ['User-Agent' => $this->UserAgent], 'timeout' => 8, 'max_duration' => 10, 'max_redirects' => 0,
                ])->toArray();
                $row = $rows[0] ?? null;
                if (!is_array($row) || !is_numeric($row['lat'] ?? null) || !is_numeric($row['lon'] ?? null)) {
                    throw new \RuntimeException('Ville introuvable.');
                }
                $lat = (float) $row['lat'];
                $lon = (float) $row['lon'];
                if (!is_finite($lat) || !is_finite($lon) || abs($lat) > 90 || abs($lon) > 180) {
                    throw new \RuntimeException('Coordonnées du lieu invalides.');
                }
                return ['name' => $city, 'lat' => $lat, 'lon' => $lon, 'id' => isset($row['osm_type'], $row['osm_id']) ? 'osm:'.$row['osm_type'].':'.$row['osm_id'] : 'coordinates:'.$lat.','.$lon];
            } finally {
                $lock?->release();
            }
        };
        return $this->cache === null ? $fetch() : $this->cache->get('nominatim_city_'.hash('sha256', mb_strtolower($city)), static function (ItemInterface $item) use ($fetch): array {
            $item->expiresAfter(2592000);
            return $fetch();
        }, 0);
    }

    public function getCityFromCoords(float $lat, float $lon): ?string
    {
        $url = sprintf(
            'https://nominatim.openstreetmap.org/reverse?lat=%f&lon=%f&format=json&accept-language=fr',
            $lat,
            $lon
        );

        $response = $this->client->request('GET', $url, [
            'headers' => [
                'User-Agent' => $this->UserAgent
            ]
        ]);

        $data = $response->toArray();

        return $data['address']['city'] 
            ?? $data['address']['town'] 
            ?? $data['address']['village'] 
            ?? null;
    }
}
