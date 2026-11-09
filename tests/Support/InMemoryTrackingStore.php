<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Weather\Tracking\WeatherTrackingException;
use App\Weather\Tracking\WeatherTrackingStore;

/** Double du registre SQL ; aucune connexion n'est construite. */
final class InMemoryTrackingStore extends WeatherTrackingStore
{
    /** @var array<string, array{id: string, status: string, request_hash: string, error_code: ?string}> */
    public array $refreshes = [];
    /** @var array<string, string> */
    private array $keys = [];
    /** @var list<array<string, mixed>> */
    public array $attempts = [];
    public int $limit = 100;
    public bool $unavailable = false;

    public function __construct()
    {
    }

    public function beginRefresh(string $id, string $location, string $requestHash, string $requester, ?string $keyHash, \DateTimeImmutable $now): array
    {
        if ($this->unavailable) {
            throw new WeatherTrackingException('storage_unavailable');
        }
        $key = $keyHash === null ? $id : $requester.'|'.$keyHash;
        if (isset($this->keys[$key])) {
            $row = $this->refreshes[$this->keys[$key]];
            if ($row['request_hash'] !== $requestHash) {
                throw new WeatherTrackingException('idempotency_conflict', 409);
            }

            return $row;
        }
        $this->keys[$key] = $id;

        return $this->refreshes[$id] = ['id' => $id, 'status' => 'running', 'request_hash' => $requestHash, 'error_code' => null];
    }

    public function reserveAttempt(string $refreshId, string $endpoint, \DateTimeImmutable $now, int $minimumRemaining = 0): string
    {
        if (count($this->attempts) >= $this->limit - $minimumRemaining) {
            throw new WeatherTrackingException('quota_exhausted', 429);
        }
        $this->attempts[] = ['refresh_id' => $refreshId, 'endpoint' => $endpoint, 'status' => 'reserved'];

        return (string) (count($this->attempts) - 1);
    }

    public function finishAttempt(string $id, string $status, ?int $httpStatus, int $durationMs, ?string $error, \DateTimeImmutable $now): void
    {
        $this->attempts[(int) $id] += ['http_status' => $httpStatus, 'error_code' => $error];
        $this->attempts[(int) $id]['status'] = $status;
    }

    public function finishRefresh(string $id, string $status, ?string $error, \DateTimeImmutable $now): void
    {
        $this->refreshes[$id]['status'] = $status;
        $this->refreshes[$id]['error_code'] = $error;
    }
}
