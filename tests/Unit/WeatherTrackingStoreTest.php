<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Weather\Tracking\WeatherTrackingException;
use App\Weather\Tracking\WeatherTrackingStore;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WeatherTrackingStoreTest extends TestCase
{
    private function connection(): Connection&MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->method('getParams')->willReturn(['dbname' => 'meteo_v2']);
        $db->method('isTransactionActive')->willReturn(false);

        return $db;
    }

    public function testReservationLocksAndCommitsCounterAndAttemptTogether(): void
    {
        $db = $this->connection();
        $insideTransaction = false;
        $db->expects(self::once())->method('transactional')->willReturnCallback(static function (callable $callback) use ($db, &$insideTransaction): mixed {
            $insideTransaction = true;
            try {
                return $callback($db);
            } finally {
                $insideTransaction = false;
            }
        });
        $db->expects(self::once())->method('fetchAllAssociative')->willReturnCallback(static function (string $sql, array $params) use (&$insideTransaction): array {
            self::assertTrue($insideTransaction);
            self::assertStringContainsString('FOR UPDATE', $sql);
            self::assertStringContainsString('period_start <= ?', $sql);
            self::assertStringContainsString('period_end > ?', $sql);
            self::assertSame(['meteosource', 'test-budget', '2026-11-08 23:59:59', '2026-11-08 23:59:59'], $params);

            return [['id' => 7, 'request_limit' => 2, 'reserved_requests' => 1]];
        });
        $db->expects(self::once())->method('executeStatement')->with(self::stringContains('reserved_requests < request_limit'), ['2026-11-08 23:59:59', 7])->willReturn(1);
        $db->expects(self::once())->method('insert')->willReturnCallback(static function (string $table, array $values) use (&$insideTransaction): int {
            self::assertTrue($insideTransaction);
            self::assertSame('weather_api_attempt', $table);
            self::assertSame('reserved', $values['status']);
            self::assertSame(7, $values['quota_period_id']);
            self::assertSame('daily', $values['endpoint']);

            return 1;
        });
        $db->method('lastInsertId')->willReturn('11');
        $store = new WeatherTrackingStore($db, 'test-budget');
        self::assertSame('11', $store->reserveAttempt('refresh', 'daily', new \DateTimeImmutable('2026-11-08 23:59:59', new \DateTimeZone('UTC'))));
        self::assertFalse($insideTransaction);
    }

    public function testMissingPeriodFailsClosedWithoutCounterOrAttempt(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->method('fetchAllAssociative')->willReturn([]);
        $db->expects(self::never())->method('executeStatement');
        $db->expects(self::never())->method('insert');
        $this->expectExceptionMessage('quota_period_unavailable');
        (new WeatherTrackingStore($db, 'test-budget'))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable());
    }

    public function testOptionalSectionsCannotConsumeTheTwoRequestsReservedForCoreWeather(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->method('fetchAllAssociative')->willReturn([['id' => 1, 'request_limit' => 90, 'reserved_requests' => 88]]);
        $db->expects(self::never())->method('executeStatement');
        $db->expects(self::never())->method('insert');
        $this->expectExceptionMessage('quota_exhausted');
        (new WeatherTrackingStore($db, 'rapidapi-main'))->reserveAttempt('refresh', 'hourly', new \DateTimeImmutable(), 2);
    }

    public function testTwentyReservationsInRollingMinutePreventAnyNewAttempt(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->method('fetchAllAssociative')->willReturn([['id' => 1, 'request_limit' => 90, 'reserved_requests' => 20]]);
        $db->expects(self::once())->method('fetchOne')->with(self::stringContains('a.reserved_at > ?'), ['meteosource', 'test-budget', '2026-11-09 11:59:00'])->willReturn(20);
        $db->expects(self::never())->method('executeStatement');
        $db->expects(self::never())->method('insert');
        $this->expectExceptionMessage('provider_rate_limited');
        (new WeatherTrackingStore($db, 'test-budget'))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable('2026-11-09 12:00:00', new \DateTimeZone('UTC')));
    }

    public function testMonthlyPeriodIsCreatedWithNinetyWithoutResettingConsumption(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->expects(self::once())->method('executeStatement')->with(self::stringContains('ON DUPLICATE KEY UPDATE request_limit = LEAST(request_limit, 90)'), ['meteosource', 'rapidapi-main', '2026-11-01 00:00:00', '2026-12-01 00:00:00', '2026-11-09 12:00:00'])->willReturn(0);
        $db->method('fetchAllAssociative')->willReturn([['id' => 1, 'request_limit' => 90, 'reserved_requests' => 90]]);
        $db->expects(self::never())->method('insert');
        $this->expectExceptionMessage('quota_exhausted');
        (new WeatherTrackingStore($db, 'rapidapi-main', true))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable('2026-11-09 12:00:00', new \DateTimeZone('UTC')));
    }

    public function testHardMonthlyCeilingStillAppliesToALargerStoredLimit(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->method('fetchAllAssociative')->willReturn([['id' => 1, 'request_limit' => 100, 'reserved_requests' => 90]]);
        $db->expects(self::never())->method('executeStatement');
        $db->expects(self::never())->method('insert');
        $this->expectExceptionMessage('quota_exhausted');
        (new WeatherTrackingStore($db, 'rapidapi-main'))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable());
    }

    public function testRollingBudgetIncludesHistoricalProviderAttemptsBeforeNewReservation(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->expects(self::once())->method('executeStatement')->with(self::stringContains('ON DUPLICATE KEY UPDATE'), self::anything())->willReturn(0);
        $db->method('fetchAllAssociative')->willReturn([['id' => 1, 'request_limit' => 90, 'reserved_requests' => 0]]);
        $db->expects(self::once())->method('fetchOne')->with(self::stringContains('a.reserved_at >= ?'), ['meteosource', '2026-10-09 12:00:00'])->willReturn(90);
        $db->expects(self::never())->method('insert');
        $this->expectExceptionMessage('quota_exhausted');
        (new WeatherTrackingStore($db, 'rapidapi-main', true))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable('2026-11-09 12:00:00', new \DateTimeZone('UTC')));
    }

    public function testOverlappingPeriodsAreRejected(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->method('fetchAllAssociative')->willReturn([['id' => 1], ['id' => 2]]);
        $db->expects(self::never())->method('insert');
        $this->expectExceptionMessage('quota_period_unavailable');
        (new WeatherTrackingStore($db, 'test-budget'))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable());
    }

    public function testExhaustedPeriodDoesNotWriteOrCreateAttempt(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->method('fetchAllAssociative')->willReturn([['id' => 1, 'request_limit' => 2, 'reserved_requests' => 2]]);
        $db->expects(self::never())->method('executeStatement');
        $db->expects(self::never())->method('insert');
        $this->expectExceptionMessage('quota_exhausted');
        (new WeatherTrackingStore($db, 'test-budget'))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable());
    }

    public function testOuterTransactionIsRejectedBeforeAnySql(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('getParams')->willReturn(['dbname' => 'meteo_v2']);
        $db->method('isTransactionActive')->willReturn(true);
        $db->expects(self::never())->method('transactional');
        $this->expectExceptionMessage('tracking_connection_unavailable');
        (new WeatherTrackingStore($db, 'test-budget'))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable());
    }

    public function testAnotherDatabaseIsRejectedBeforeSql(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('getParams')->willReturn(['dbname' => 'another_database']);
        $db->expects(self::never())->method('transactional');
        $this->expectException(WeatherTrackingException::class);
        (new WeatherTrackingStore($db, 'test-budget'))->reserveAttempt('refresh', 'daily', new \DateTimeImmutable());
    }

    public function testIdempotencyLookupUsesUniqueKeyAndRowLockAndRejectsConflictingPayload(): void
    {
        $db = $this->connection();
        $db->method('transactional')->willReturnCallback(static fn (callable $callback): mixed => $callback($db));
        $db->expects(self::once())->method('executeStatement')->with(self::stringContains('ON DUPLICATE KEY UPDATE id = id'), self::anything())->willReturn(0);
        $db->expects(self::once())->method('fetchAssociative')->with(self::stringContains('FOR UPDATE'), ['scheduler', 'key-hash'])->willReturn([
            'id' => 'existing', 'request_hash' => 'other-payload', 'status' => 'succeeded', 'error_code' => null,
        ]);
        $this->expectExceptionMessage('idempotency_conflict');
        (new WeatherTrackingStore($db, 'test-budget'))->beginRefresh('new', 'location', 'payload', 'scheduler', 'key-hash', new \DateTimeImmutable());
    }
}
