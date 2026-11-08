<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261108000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Socle technique meteo_v2 : budgets, actualisations idempotentes et tentatives fournisseur ; aucune prévision SQL.';
    }

    public function isTransactional(): bool
    {
        // MariaDB/MySQL effectuent des commits implicites lors des CREATE TABLE.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            ($this->connection->getParams()['dbname'] ?? null) !== 'meteo_v2',
            'Cette migration est réservée à la base meteo_v2.',
        );
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,
            'Cette migration nécessite MariaDB ou MySQL.',
        );
        foreach ($schema->getTables() as $table) {
            $this->abortIf($table->getName() !== 'doctrine_migration_versions', 'Le schéma applicatif doit être vide.');
        }

        // Horodatages en UTC ; budget_key est un identifiant opaque, jamais une clé API.
        $quota = $schema->createTable('weather_quota_period');
        $quota->addColumn('id', 'bigint', ['autoincrement' => true, 'unsigned' => true]);
        $quota->addColumn('provider', 'string', ['length' => 64]);
        $quota->addColumn('budget_key', 'string', ['length' => 64]);
        $quota->addColumn('period_start', 'datetime_immutable');
        $quota->addColumn('period_end', 'datetime_immutable');
        $quota->addColumn('request_limit', 'integer', ['unsigned' => true]);
        $quota->addColumn('reserved_requests', 'integer', ['unsigned' => true, 'default' => 0]);
        $quota->addColumn('updated_at', 'datetime_immutable');
        $quota->setPrimaryKey(['id']);
        $quota->addUniqueIndex(['provider', 'budget_key', 'period_start', 'period_end'], 'uniq_weather_quota_period');

        // Une opération peut dédupliquer une demande et agréger plusieurs tentatives.
        $refresh = $schema->createTable('weather_refresh');
        $refresh->addColumn('id', 'guid');
        $refresh->addColumn('location_key', 'string', ['length' => 64]);
        $refresh->addColumn('category', 'string', ['length' => 32]);
        $refresh->addColumn('requester', 'string', ['length' => 64]);
        $refresh->addColumn('idempotency_key_hash', 'string', ['length' => 64, 'notnull' => false]);
        $refresh->addColumn('request_hash', 'string', ['length' => 64]);
        $refresh->addColumn('status', 'string', ['length' => 24]);
        $refresh->addColumn('created_at', 'datetime_immutable');
        $refresh->addColumn('started_at', 'datetime_immutable', ['notnull' => false]);
        $refresh->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $refresh->addColumn('retain_until', 'datetime_immutable');
        $refresh->addColumn('error_code', 'string', ['length' => 64, 'notnull' => false]);
        $refresh->setPrimaryKey(['id']);
        $refresh->addUniqueIndex(['requester', 'idempotency_key_hash'], 'uniq_weather_refresh_idempotency');
        $refresh->addIndex(['location_key', 'category', 'created_at'], 'idx_weather_refresh_location');
        $refresh->addIndex(['retain_until'], 'idx_weather_refresh_retention');

        // Une ligne par tentative physique, y compris timeout ou résultat inconnu.
        // Pas de corps météo, URL complète, secret ou coordonnées personnelles.
        $attempt = $schema->createTable('weather_api_attempt');
        $attempt->addColumn('id', 'bigint', ['autoincrement' => true, 'unsigned' => true]);
        $attempt->addColumn('quota_period_id', 'bigint', ['unsigned' => true]);
        $attempt->addColumn('refresh_id', 'guid', ['notnull' => false]);
        $attempt->addColumn('endpoint', 'string', ['length' => 64]);
        $attempt->addColumn('status', 'string', ['length' => 24]);
        $attempt->addColumn('reserved_at', 'datetime_immutable');
        $attempt->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $attempt->addColumn('http_status', 'smallint', ['unsigned' => true, 'notnull' => false]);
        $attempt->addColumn('duration_ms', 'integer', ['unsigned' => true, 'notnull' => false]);
        $attempt->addColumn('error_code', 'string', ['length' => 64, 'notnull' => false]);
        $attempt->setPrimaryKey(['id']);
        $attempt->addIndex(['quota_period_id', 'reserved_at'], 'idx_weather_attempt_quota');
        $attempt->addIndex(['reserved_at', 'status'], 'idx_weather_attempt_statistics');
        $attempt->addForeignKeyConstraint('weather_quota_period', ['quota_period_id'], ['id'], ['onDelete' => 'RESTRICT'], 'fk_weather_attempt_quota');
        $attempt->addForeignKeyConstraint('weather_refresh', ['refresh_id'], ['id'], ['onDelete' => 'SET NULL'], 'fk_weather_attempt_refresh');

        foreach ([$quota, $refresh, $attempt] as $table) {
            $table->addOption('engine', 'InnoDB');
            $table->addOption('charset', 'utf8mb4');
            $table->addOption('collation', 'utf8mb4_bin');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Le registre durable des quotas ne doit pas être supprimé par un rollback automatique.');
    }
}
