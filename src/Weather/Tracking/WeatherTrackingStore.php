<?php

declare(strict_types=1);

namespace App\Weather\Tracking;

use Doctrine\DBAL\Connection;

class WeatherTrackingStore
{
    public function __construct(private Connection $connection, private string $budgetKey, private bool $automaticMonthlyPeriod = false)
    {
    }

    private function guard(): void
    {
        if (($this->connection->getParams()['dbname'] ?? null) !== 'meteo_v2' || $this->connection->isTransactionActive()) {
            throw new WeatherTrackingException('tracking_connection_unavailable');
        }
    }

    /** @return array{id: string, status: string, request_hash: string, error_code: ?string} */
    public function beginRefresh(string $id, string $location, string $requestHash, string $requester, ?string $keyHash, \DateTimeImmutable $now): array
    {
        $this->guard();

        return $this->connection->transactional(function (Connection $db) use ($id, $location, $requestHash, $requester, $keyHash, $now): array {
            $values = [
                'id' => $id, 'location_key' => $location, 'category' => 'daily', 'requester' => $requester,
                'idempotency_key_hash' => $keyHash, 'request_hash' => $requestHash, 'status' => 'running',
                'created_at' => $now->format('Y-m-d H:i:s'), 'started_at' => $now->format('Y-m-d H:i:s'),
                'retain_until' => $now->modify('+7 days')->format('Y-m-d H:i:s'),
            ];
            $db->executeStatement(
                'INSERT INTO weather_refresh ('.implode(', ', array_keys($values)).') VALUES ('.implode(', ', array_fill(0, count($values), '?')).') ON DUPLICATE KEY UPDATE id = id',
                array_values($values),
            );
            $row = $keyHash === null
                ? $db->fetchAssociative('SELECT id, status, request_hash, error_code FROM weather_refresh WHERE id = ? FOR UPDATE', [$id])
                : $db->fetchAssociative('SELECT id, status, request_hash, error_code FROM weather_refresh WHERE requester = ? AND idempotency_key_hash = ? FOR UPDATE', [$requester, $keyHash]);
            if ($row === false) {
                throw new WeatherTrackingException('refresh_unavailable');
            }
            if (!hash_equals($requestHash, (string) $row['request_hash'])) {
                throw new WeatherTrackingException('idempotency_conflict', 409);
            }

            return ['id' => (string) $row['id'], 'status' => (string) $row['status'], 'request_hash' => (string) $row['request_hash'], 'error_code' => $row['error_code'] === null ? null : (string) $row['error_code']];
        });
    }

    public function reserveAttempt(string $refreshId, string $endpoint, \DateTimeImmutable $now, int $minimumRemaining = 0): string
    {
        $this->guard();

        return $this->connection->transactional(function (Connection $db) use ($refreshId, $endpoint, $now, $minimumRemaining): string {
            $timestamp = $now->format('Y-m-d H:i:s');
            if ($this->automaticMonthlyPeriod) {
                $start = $now->modify('first day of this month')->setTime(0, 0);
                // L'index unique et l'upsert sérialisent aussi la création concurrente.
                // Ne jamais remettre le compteur à zéro, même après redémarrage.
                $db->executeStatement(
                    'INSERT INTO weather_quota_period (provider, budget_key, period_start, period_end, request_limit, reserved_requests, updated_at) VALUES (?, ?, ?, ?, 90, 0, ?) ON DUPLICATE KEY UPDATE request_limit = LEAST(request_limit, 90)',
                    ['meteosource', $this->budgetKey, $start->format('Y-m-d H:i:s'), $start->modify('+1 month')->format('Y-m-d H:i:s'), $timestamp],
                );
            }
            $periods = $db->fetchAllAssociative(
                'SELECT id, request_limit, reserved_requests FROM weather_quota_period WHERE provider = ? AND budget_key = ? AND period_start <= ? AND period_end > ? ORDER BY id FOR UPDATE',
                ['meteosource', $this->budgetKey, $timestamp, $timestamp],
            );
            // Une période absente ou ambiguë ne permet pas de garantir le budget.
            if (count($periods) !== 1) {
                throw new WeatherTrackingException('quota_period_unavailable');
            }
            $period = $periods[0];
            if ((int) $period['reserved_requests'] >= min(90, (int) $period['request_limit']) - $minimumRemaining) {
                throw new WeatherTrackingException('quota_exhausted', 429);
            }
            // Inclure aussi les anciens essais sur d'autres clés de budget.
            // Cette borne glissante protège une période de facturation décalée.
            if ($this->automaticMonthlyPeriod && (int) $db->fetchOne(
                'SELECT COUNT(*) FROM weather_api_attempt a INNER JOIN weather_quota_period q ON q.id = a.quota_period_id WHERE q.provider = ? AND a.reserved_at >= ?',
                ['meteosource', $now->modify('-31 days')->format('Y-m-d H:i:s')],
            ) >= 90 - $minimumRemaining) {
                throw new WeatherTrackingException('quota_exhausted', 429);
            }
            // Le verrou de période sérialise toutes les réservations du budget.
            // Fenêtre glissante SQL durable, commune à tous les visiteurs/endpoints.
            $recent = (int) $db->fetchOne(
                'SELECT COUNT(*) FROM weather_api_attempt a INNER JOIN weather_quota_period q ON q.id = a.quota_period_id WHERE q.provider = ? AND q.budget_key = ? AND a.reserved_at > ?',
                ['meteosource', $this->budgetKey, $now->modify('-60 seconds')->format('Y-m-d H:i:s')],
            );
            if ($recent >= 20) {
                throw new WeatherTrackingException('provider_rate_limited', 429);
            }
            $updated = $db->executeStatement(
                'UPDATE weather_quota_period SET reserved_requests = reserved_requests + 1, updated_at = ? WHERE id = ? AND reserved_requests < request_limit AND period_start <= UTC_TIMESTAMP() AND period_end > UTC_TIMESTAMP()',
                [$timestamp, $period['id']],
            );
            if ($updated !== 1) {
                throw new WeatherTrackingException('quota_exhausted', 429);
            }
            $db->insert('weather_api_attempt', [
                'quota_period_id' => $period['id'], 'refresh_id' => $refreshId, 'endpoint' => $endpoint,
                'status' => 'reserved', 'reserved_at' => $timestamp,
            ]);

            return (string) $db->lastInsertId();
        });
    }

    public function finishAttempt(string $id, string $status, ?int $httpStatus, int $durationMs, ?string $error, \DateTimeImmutable $now): void
    {
        $this->guard();
        if ($this->connection->update('weather_api_attempt', [
            'status' => $status, 'http_status' => $httpStatus, 'duration_ms' => $durationMs,
            'error_code' => $error, 'finished_at' => $now->format('Y-m-d H:i:s'),
        ], ['id' => $id, 'status' => 'reserved']) !== 1) {
            throw new WeatherTrackingException('attempt_completion_unavailable');
        }
    }

    public function finishRefresh(string $id, string $status, ?string $error, \DateTimeImmutable $now): void
    {
        $this->guard();
        if ($this->connection->update('weather_refresh', [
            'status' => $status, 'error_code' => $error, 'finished_at' => $now->format('Y-m-d H:i:s'),
        ], ['id' => $id, 'status' => 'running']) !== 1) {
            throw new WeatherTrackingException('refresh_completion_unavailable');
        }
    }
}
