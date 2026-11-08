<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261108000000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 2).'/migrations/Version20261108000000.php';

final class InitialSchemaTest extends TestCase
{
    private function migration(string $database = 'meteo_v2'): Version20261108000000
    {
        // Aucun driver ni socket SQL : uniquement un double de connexion.
        $connection = $this->createMock(Connection::class);
        $connection->method('getParams')->willReturn(['dbname' => $database]);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->expects(self::never())->method('executeStatement');

        return new Version20261108000000($connection, new NullLogger());
    }

    public function testBuildsOnlyTechnicalTablesAndTheirConstraintsWithoutSql(): void
    {
        $schema = new Schema();
        // Doctrine peut avoir initialisé son suivi avant d'exécuter up().
        $schema->createTable('doctrine_migration_versions')->addColumn('version', 'string', ['length' => 191]);
        $migration = $this->migration();
        $migration->up($schema);

        self::assertCount(4, $schema->getTables());
        self::assertFalse($schema->hasTable('weather_data'));
        self::assertTrue($schema->getTable('weather_quota_period')->getIndex('uniq_weather_quota_period')->isUnique());
        self::assertTrue($schema->getTable('weather_refresh')->getIndex('uniq_weather_refresh_idempotency')->isUnique());
        $attempt = $schema->getTable('weather_api_attempt');
        self::assertSame(ReferentialAction::RESTRICT, $attempt->getForeignKey('fk_weather_attempt_quota')->getOnDeleteAction());
        self::assertSame(ReferentialAction::SET_NULL, $attempt->getForeignKey('fk_weather_attempt_refresh')->getOnDeleteAction());
        self::assertFalse($migration->isTransactional());

        $sql = implode("\n", $schema->toSql(new MariaDBPlatform()));
        self::assertStringContainsString('CREATE TABLE weather_quota_period', $sql);
        self::assertStringContainsString('CREATE TABLE weather_refresh', $sql);
        self::assertStringContainsString('CREATE TABLE weather_api_attempt', $sql);
        self::assertStringNotContainsString('DROP TABLE', $sql);
    }

    public function testRefusesAnotherDatabase(): void
    {
        $this->expectException(AbortMigration::class);
        $this->migration('other_database')->up(new Schema());
    }

    public function testRefusesAnExistingApplicationTable(): void
    {
        $schema = new Schema();
        $schema->createTable('weather_data');
        $this->expectException(AbortMigration::class);
        $this->migration()->up($schema);
    }

    public function testRollbackCannotEraseTheQuotaLedger(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $this->migration()->down(new Schema());
    }
}
