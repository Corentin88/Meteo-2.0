<?php

declare(strict_types=1);

namespace App\Weather\Tracking;

use App\Weather\Meteosource\InvalidWeatherDataException;

use Psr\Log\LoggerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class WeatherApiTracker
{
    public function __construct(
        private WeatherTrackingStore $store,
        private LockFactory $lockFactory,
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function errorCode(\Throwable $error): string
    {
        return match (true) {
            $error instanceof WeatherTrackingException => $error->reason,
            $error instanceof InvalidWeatherDataException => 'invalid_data',
            $error instanceof HttpExceptionInterface => 'http_'.$error->getResponse()->getStatusCode(),
            $error instanceof DecodingExceptionInterface || $error->getPrevious() instanceof \JsonException => 'invalid_json',
            $error instanceof TransportExceptionInterface => 'transport_error',
            default => 'provider_error',
        };
    }

    /**
     * @param callable(string): array<mixed> $fetch
     * @return array<mixed>
     */
    public function refresh(string $location, ?string $key, string $requester, callable $fetch): array
    {
        if ($requester === '' || strlen($requester) > 64 || ($key !== null && ($key === '' || strlen($key) > 512))) {
            throw new \InvalidArgumentException('Identité de demande ou clé d’idempotence invalide');
        }
        // Même ressource que le cache ville, y compris pour Nancy / nancy.
        $locationHash = hash('sha256', str_starts_with($location, 'city:') ? strtolower($location) : $location);
        $requestHash = hash('sha256', 'meteosource|daily|fr|metric|'.$location);
        $keyHash = $key === null ? null : hash('sha256', $key);
        $locks = [];
        try {
            $resources = $keyHash === null ? [] : ['weather-idempotency-'.hash('sha256', $requester.'|'.$keyHash)];
            $resources[] = 'weather-refresh-'.$locationHash;
            foreach ($resources as $resource) {
                // flock n'expire pas pendant un appel ; aucun verrou SQL pendant le réseau.
                $lock = $this->lockFactory->createLock($resource);
                if (!$lock->acquire()) {
                    throw new WeatherTrackingException('refresh_in_progress', 409);
                }
                $locks[] = $lock;
            }
            $uuid = bin2hex(random_bytes(16));
            $id = substr($uuid, 0, 8).'-'.substr($uuid, 8, 4).'-4'.substr($uuid, 13, 3).'-8'.substr($uuid, 17, 3).'-'.substr($uuid, 20);
            $row = $this->store->beginRefresh($id, $locationHash, $requestHash, $requester, $keyHash, $this->now());
            $resultKey = 'weather_refresh_result_'.$row['id'];
            if ($row['id'] !== $id) {
                if ($row['status'] !== 'succeeded') {
                    throw new WeatherTrackingException($row['status'] === 'running' ? 'refresh_in_progress' : 'refresh_previously_failed', 409);
                }
                $item = $this->cache->getItem($resultKey);
                $result = $item->get();
                if (!$item->isHit() || !is_array($result)) {
                    throw new WeatherTrackingException('refresh_result_unavailable', 409);
                }

                return $result;
            }
            try {
                $result = $fetch($id);
                $item = $this->cache->getItem($resultKey)->set($result)->expiresAfter(43200);
                if (!$this->cache->save($item)) {
                    throw new WeatherTrackingException('refresh_result_unavailable');
                }
                $this->store->finishRefresh($id, 'succeeded', null, $this->now());

                return $result;
            } catch (\Throwable $error) {
                try {
                    $this->store->finishRefresh($id, 'failed', self::errorCode($error), $this->now());
                } catch (\Throwable) {
                    $this->logger->error('Échec de finalisation du suivi météo.', ['refresh_id' => $id]);
                }
                throw $error;
            }
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * @param callable(): ResponseInterface $request
     * @param callable(ResponseInterface): array<mixed> $decode
     * @return array<mixed>
     */
    public function attempt(string $refreshId, string $endpoint, callable $request, callable $decode): array
    {
        if (!in_array($endpoint, ['current', 'daily', 'hourly', 'astro', 'alerts'], true)) {
            throw new \InvalidArgumentException('Endpoint météo non suivi');
        }
        $cooldown = $this->cache->getItem('weather_meteosource_cooldown')->get();
        if (is_int($cooldown) && $cooldown > $this->now()->getTimestamp()) {
            throw new WeatherTrackingException('provider_rate_limited', 429);
        }
        $id = $this->store->reserveAttempt($refreshId, $endpoint, $this->now(), in_array($endpoint, ['hourly', 'astro', 'alerts'], true) ? 2 : 0);
        $start = hrtime(true);
        $httpStatus = null;
        try {
            $response = $request();
            $httpStatus = $response->getStatusCode();
            $result = $decode($response);
        } catch (\Throwable $error) {
            try {
                $this->store->finishAttempt($id, 'failed', $httpStatus, (int) ((hrtime(true) - $start) / 1_000_000), self::errorCode($error), $this->now());
                if ($error instanceof HttpExceptionInterface && $httpStatus === 429) {
                    $retryAfter = $error->getResponse()->getHeaders(false)['retry-after'][0] ?? '';
                    $seconds = ctype_digit($retryAfter) ? max(1, (int) $retryAfter) : max(1, (strtotime($retryAfter) ?: ($this->now()->getTimestamp() + 60)) - $this->now()->getTimestamp());
                    $until = $this->now()->getTimestamp() + $seconds;
                    $item = $this->cache->getItem('weather_meteosource_cooldown');
                    $previous = $item->get();
                    if (is_int($previous)) {
                        $until = max($previous, $until);
                    }
                    $item->set($until)->expiresAt($this->now()->setTimestamp($until));
                    if (!$this->cache->save($item)) {
                        throw new WeatherTrackingException('cooldown_storage_unavailable');
                    }
                }
            } catch (\Throwable) {
                $this->logger->error('Échec de finalisation d’une tentative météo.', ['attempt_id' => $id]);
            }
            throw $error;
        }
        $this->store->finishAttempt($id, 'succeeded', $httpStatus, (int) ((hrtime(true) - $start) / 1_000_000), null, $this->now());

        return $result;
    }
}
