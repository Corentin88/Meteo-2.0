<?php

declare(strict_types=1);

use App\Service\WeatherApiService;
use App\Weather\Tracking\WeatherApiTracker;
use App\Weather\Tracking\WeatherTrackingException;
use App\Weather\Tracking\WeatherTrackingStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Tools\DsnParser;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

require dirname(__DIR__).'/vendor/autoload.php';

/** Vérification opt-in : aucune migration, aucun client HTTP réel. */
final class MariaDbTrackingCheck
{
    private Connection $db;
    private string $requester;
    private string $lockDirectory;

    public function __construct(private string $run)
    {
        if (getenv('METEO_SQL_TEST_WRITES') !== 'approved' || !preg_match('/^sqltest_tracking_[a-f0-9]{16}$/D', $run)) {
            throw new RuntimeException('Accord SQL explicite et identifiant de test requis.');
        }
        $dsn = getenv('DATABASE_URL');
        if (!is_string($dsn) || $dsn === '') {
            throw new RuntimeException('Connexion locale absente.');
        }
        $params = (new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql']))->parse($dsn);
        self::check(($params['dbname'] ?? null) === 'meteo_v2', 'Base configurée meteo_v2');
        $this->db = DriverManager::getConnection($params);
        self::check($this->db->fetchOne('SELECT DATABASE()') === 'meteo_v2', 'Base connectée meteo_v2');
        // Limite les attentes des workers ; réglage de session, sans DDL.
        $this->db->executeStatement('SET SESSION innodb_lock_wait_timeout = 5');
        $this->requester = $run;
        $this->lockDirectory = dirname(__DIR__).'/var/lock/'.$run;
    }

    private static function check(bool $condition, string $label): void
    {
        if (!$condition) {
            throw new RuntimeException($label);
        }
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-8'.substr($hex, 17, 3).'-'.substr($hex, 20);
    }

    private function store(string $suffix): WeatherTrackingStore
    {
        return new WeatherTrackingStore($this->db, $this->run.'_'.$suffix);
    }

    private function refresh(string $id, ?string $key = null): void
    {
        $this->store('normal')->beginRefresh($id, hash('sha256', $this->run), hash('sha256', 'synthetic-payload'), $this->requester, $key, self::now());
    }

    private function countRows(string $table, string $suffix): int
    {
        // Noms de table exclusivement constants ; le marqueur de test est paramétré.
        return match ($table) {
            'quota' => (int) $this->db->fetchOne('SELECT reserved_requests FROM weather_quota_period WHERE provider = ? AND budget_key = ?', ['meteosource', $this->run.'_'.$suffix]),
            'attempt' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM weather_api_attempt a INNER JOIN weather_quota_period q ON q.id = a.quota_period_id WHERE q.provider = ? AND q.budget_key = ?', ['meteosource', $this->run.'_'.$suffix]),
            default => throw new LogicException('Table non autorisée.'),
        };
    }

    /** @return array{process: resource, pipes: array<int, resource>} */
    private function startWorker(string $action, string $id): array
    {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', $this->run, $action, $id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), [
            'DATABASE_URL' => (string) getenv('DATABASE_URL'),
            'METEO_SQL_TEST_WRITES' => 'approved',
        ]);
        self::check(is_resource($process), 'Démarrage worker');
        if (!is_resource($process)) {
            throw new RuntimeException('Worker indisponible.');
        }
        stream_set_timeout($pipes[1], 10);
        if (fgets($pipes[1]) !== "READY\n") {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
            throw new RuntimeException('Worker non prêt.');
        }

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $worker
     * @return array<string, mixed>
     */
    private function finishWorker(array $worker): array
    {
        $line = fgets($worker['pipes'][1]);
        foreach ($worker['pipes'] as $pipe) {
            fclose($pipe);
        }
        $exit = proc_close($worker['process']);
        self::check($exit === 0 && is_string($line), 'Worker terminé sans erreur');
        $result = json_decode((string) $line, true, 512, JSON_THROW_ON_ERROR);
        self::check(is_array($result), 'Résultat worker');

        return $result;
    }

    public function worker(string $action, string $id): void
    {
        echo "READY\n";
        flush();
        self::check(fgets(STDIN) === "GO\n", 'Barrière de départ');
        try {
            $result = match ($action) {
                'reserve' => ['status' => 'reserved', 'id' => $this->store('one')->reserveAttempt($id, 'daily', self::now())],
                'begin' => $this->store('normal')->beginRefresh($id, hash('sha256', $this->run), hash('sha256', 'synthetic-payload'), $this->requester, hash('sha256', 'concurrent-key'), self::now()),
                'flock' => $this->tryLock($id),
                default => throw new LogicException('Action non autorisée.'),
            };
        } catch (WeatherTrackingException $error) {
            $result = ['status' => $error->reason];
        }
        echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
    }

    /** @return array{acquired: bool} */
    private function tryLock(string $resource): array
    {
        $lock = (new LockFactory(new FlockStore($this->lockDirectory)))->createLock($resource);
        $acquired = $lock->acquire();
        if ($acquired) {
            $lock->release();
        }

        return ['acquired' => $acquired];
    }

    private function concurrentReservations(): void
    {
        $ids = [self::uuid(), self::uuid()];
        foreach ($ids as $id) {
            $this->refresh($id);
        }
        $workers = [];
        try {
            $this->db->beginTransaction();
            $this->db->fetchOne('SELECT id FROM weather_quota_period WHERE provider = ? AND budget_key = ? FOR UPDATE', ['meteosource', $this->run.'_one']);
            foreach ($ids as $id) {
                $workers[] = $this->startWorker('reserve', $id);
            }
            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "GO\n");
            }
            // Les deux connexions sont retenues par le verrou de ligne coordinateur.
            usleep(200000);
            foreach ($workers as $worker) {
                self::check(proc_get_status($worker['process'])['running'], 'Réservation en attente du verrou');
            }
            $this->db->commit();
            $results = [];
            while ($workers !== []) {
                $worker = array_shift($workers);
                $results[] = $this->finishWorker($worker)['status'];
            }
            sort($results);
            self::check($results === ['quota_exhausted', 'reserved'], 'Une seule réservation concurrente autorisée');
            self::check($this->countRows('quota', 'one') === 1 && $this->countRows('attempt', 'one') === 1, 'Compteur et tentative uniques');
            echo "OK concurrence quota=1 : un succès, un refus, compteur=1, tentative=1\n";
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            foreach ($workers as $worker) {
                proc_terminate($worker['process']);
                foreach ($worker['pipes'] as $pipe) {
                    fclose($pipe);
                }
                proc_close($worker['process']);
            }
        }
    }

    private function concurrentIdempotency(): void
    {
        $workers = [];
        try {
            $workers[] = $this->startWorker('begin', self::uuid());
            $workers[] = $this->startWorker('begin', self::uuid());
            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "GO\n");
            }
            $rows = [];
            while ($workers !== []) {
                $worker = array_shift($workers);
                $rows[] = $this->finishWorker($worker);
            }
            self::check(isset($rows[0]['id']) && $rows[0]['id'] === ($rows[1]['id'] ?? null), 'Identifiant idempotent unique');
            self::check((int) $this->db->fetchOne('SELECT COUNT(*) FROM weather_refresh WHERE requester = ? AND idempotency_key_hash = ?', [$this->requester, hash('sha256', 'concurrent-key')]) === 1, 'Une seule ligne idempotente');
            echo "OK idempotence concurrente : une seule actualisation\n";
        } finally {
            foreach ($workers as $worker) {
                proc_terminate($worker['process']);
                foreach ($worker['pipes'] as $pipe) {
                    fclose($pipe);
                }
                proc_close($worker['process']);
            }
        }
    }

    private function rollback(): void
    {
        try {
            // Une référence inexistante force l'échec de l'INSERT après l'UPDATE quota.
            $this->store('rollback')->reserveAttempt(self::uuid(), 'daily', self::now());
            throw new RuntimeException('La contrainte étrangère aurait dû refuser la tentative.');
        } catch (ForeignKeyConstraintViolationException) {
            self::check(!$this->db->isTransactionActive(), 'Transaction annulée');
            self::check($this->countRows('quota', 'rollback') === 0 && $this->countRows('attempt', 'rollback') === 0, 'Rollback compteur et tentative');
        }
        echo "OK rollback réel : aucune réservation partielle\n";
    }

    private function providerAndLocks(): void
    {
        $_ENV['RAPIDAPI_KEY'] = 'sqltest-no-network';
        $cache = new ArrayAdapter();
        $locks = new LockFactory(new FlockStore($this->lockDirectory));
        $tracker = new WeatherApiTracker($this->store('normal'), $locks, $cache, new NullLogger());
        $http = new MockHttpClient(new MockResponse('{"daily":{"data":[{"day":"2026-11-08","temperature":0}]}}'));
        $api = new WeatherApiService($http, $cache, $tracker);
        $result = $api->getWeatherCoord(0.0, 0.0, 'replay', $this->requester);
        $cache->delete('weather_coords_0_0');
        self::check($result === $api->getWeatherCoord(0.0, 0.0, 'replay', $this->requester) && $http->getRequestsCount() === 1, 'Rejeu sans nouvel HTTP');
        try {
            $api->getWeatherCoord(1.0, 0.0, 'replay', $this->requester);
            throw new RuntimeException('Conflit idempotent non détecté.');
        } catch (WeatherTrackingException $error) {
            self::check($error->reason === 'idempotency_conflict', 'Conflit de contenu');
        }
        $failingHttp = new MockHttpClient(new MockResponse('{}', ['http_code' => 429, 'response_headers' => ['retry-after: 60']]));
        $api = new WeatherApiService($failingHttp, $cache, $tracker);
        try {
            $api->getWeatherCoord(2.0, 0.0, 'failure', $this->requester);
            throw new RuntimeException('HTTP 429 non observé.');
        } catch (HttpExceptionInterface $error) {
            self::check($error->getResponse()->getStatusCode() === 429, 'HTTP 429 préservé');
        }
        self::check($this->countRows('quota', 'normal') === 2 && $this->countRows('attempt', 'normal') === 2, 'Échec non recrédité');
        $statuses = $this->db->fetchAllAssociative('SELECT a.status, a.http_status, a.error_code FROM weather_api_attempt a INNER JOIN weather_quota_period q ON q.id = a.quota_period_id WHERE q.budget_key = ? ORDER BY a.id', [$this->run.'_normal']);
        self::check($statuses[0]['status'] === 'succeeded' && (int) $statuses[0]['http_status'] === 200 && $statuses[1]['error_code'] === 'http_429', 'Résultats SQL des tentatives');
        $location = 'sqltest:'.$this->run;
        $tracker->refresh($location, 'lock-test', $this->requester, function () use ($location): array {
            $worker = $this->startWorker('flock', 'weather-refresh-'.hash('sha256', $location));
            fwrite($worker['pipes'][0], "GO\n");
            self::check($this->finishWorker($worker)['acquired'] === false, 'Verrou flock interprocessus');

            return [];
        });
        echo "OK fournisseur simulé : rejeu, conflit, HTTP 429, consommation conservée et flock interprocessus\n";
    }

    private function cleanup(): void
    {
        $keys = [$this->run.'_one', $this->run.'_normal', $this->run.'_rollback'];
        $this->db->transactional(function (Connection $db) use ($keys): void {
            $db->executeStatement('DELETE a FROM weather_api_attempt a INNER JOIN weather_quota_period q ON q.id = a.quota_period_id WHERE q.provider = ? AND q.budget_key IN (?, ?, ?)', ['meteosource', ...$keys]);
            $db->executeStatement('DELETE FROM weather_refresh WHERE requester = ?', [$this->requester]);
            $db->executeStatement('DELETE FROM weather_quota_period WHERE provider = ? AND budget_key IN (?, ?, ?)', ['meteosource', ...$keys]);
        });
        self::check((int) $this->db->fetchOne('SELECT COUNT(*) FROM weather_refresh WHERE requester = ?', [$this->requester]) === 0, 'Nettoyage actualisations');
        self::check((int) $this->db->fetchOne('SELECT COUNT(*) FROM weather_quota_period WHERE provider = ? AND budget_key IN (?, ?, ?)', ['meteosource', ...$keys]) === 0, 'Nettoyage quotas');
        // Ne touche qu'aux fichiers de verrou de ce lancement.
        foreach (glob($this->lockDirectory.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->lockDirectory)) {
            rmdir($this->lockDirectory);
        }
        echo 'OK nettoyage : aucune donnée du lancement '.$this->run." restante\n";
    }

    public function run(): void
    {
        self::check((int) $this->db->fetchOne('SELECT COUNT(*) FROM weather_refresh WHERE requester = ?', [$this->requester]) === 0, 'Marqueur de lancement neuf');
        self::check((int) $this->db->fetchOne('SELECT COUNT(*) FROM weather_quota_period WHERE budget_key IN (?, ?, ?)', [$this->run.'_one', $this->run.'_normal', $this->run.'_rollback']) === 0, 'Budgets de lancement neufs');
        echo 'Lancement SQL identifié : '.$this->run."\n";
        try {
            foreach (['one' => 1, 'normal' => 10, 'rollback' => 1] as $suffix => $limit) {
                $now = self::now();
                $this->db->insert('weather_quota_period', [
                    'provider' => 'meteosource', 'budget_key' => $this->run.'_'.$suffix,
                    'period_start' => $now->modify('-1 hour')->format('Y-m-d H:i:s'),
                    'period_end' => $now->modify('+1 hour')->format('Y-m-d H:i:s'),
                    'request_limit' => $limit, 'reserved_requests' => 0, 'updated_at' => $now->format('Y-m-d H:i:s'),
                ]);
            }
            $this->concurrentReservations();
            $this->concurrentIdempotency();
            $this->rollback();
            $this->providerAndLocks();
        } finally {
            $this->cleanup();
        }
    }
}

try {
    $mode = $argv[1] ?? '';
    if ($mode === '--run-approved') {
        (new MariaDbTrackingCheck('sqltest_tracking_'.bin2hex(random_bytes(8))))->run();
    } elseif ($mode === '--worker') {
        (new MariaDbTrackingCheck($argv[2] ?? ''))->worker($argv[3] ?? '', $argv[4] ?? '');
    } else {
        fwrite(STDOUT, "Validation SQL opt-in uniquement. Accord explicite requis avant --run-approved et METEO_SQL_TEST_WRITES=approved.\n");
    }
} catch (Throwable $error) {
    // Aucun DSN, paramètre SQL, clé ou message de driver dans la sortie.
    fwrite(STDERR, 'ÉCHEC : '.($error instanceof WeatherTrackingException ? $error->reason : get_class($error))."\n");
    exit(1);
}
