<?php

declare(strict_types=1);

use App\Service\WeatherApiService;
use App\Weather\Meteosource\MeteosourceNormalizer;
use App\Weather\Tracking\WeatherApiTracker;
use App\Weather\Tracking\WeatherTrackingStore;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Contracts\HttpClient\ResponseInterface;

require dirname(__DIR__).'/vendor/autoload.php';

$diagnostic = ($argv[1] ?? '') === '--run-approved-diagnostic';
if ((!$diagnostic && ($argv[1] ?? '') !== '--run-approved') || getenv('METEO_LIVE_ONE_REQUEST_APPROVED') !== 'yes'
    || ($diagnostic && getenv('METEO_DIAGNOSTIC_REQUEST_APPROVED') !== 'yes')) {
    echo "Appel réel désactivé. Accord explicite requis.\n";
    exit(0);
}

$sent = 0;
$status = null;
try {
    // Marqueur global exclusif : le premier essai ne peut pas être relancé.
    $directory = dirname(__DIR__).'/var/livechecks';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Répertoire privé indisponible.');
    }
    $run = $diagnostic ? 'diagnostic-live-request' : 'first-live-request';
    $markerName = $diagnostic ? 'meteosource-diagnostic-request' : 'meteosource-first-request';
    $marker = @fopen($directory.'/'.$markerName.'.started', 'x');
    if ($marker === false) {
        throw new RuntimeException('Premier essai déjà lancé. Aucune relance autorisée.');
    }
    fclose($marker);
    $params = (new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql']))->parse((string) getenv('DATABASE_URL'));
    if (($params['dbname'] ?? null) !== 'meteo_v2') {
        throw new RuntimeException('Base refusée.');
    }
    $_ENV['RAPIDAPI_KEY'] = (string) getenv('RAPIDAPI_KEY');
    $db = DriverManager::getConnection($params);
    $cache = new FilesystemAdapter('meteosource', 0, '/var/cache/meteo-weather');
    $store = new WeatherTrackingStore($db, 'rapidapi-main', true);
    $tracker = new WeatherApiTracker($store, new LockFactory(new FlockStore(dirname(__DIR__).'/var/lock/weather-tracking')), $cache, new NullLogger());
    // Client natif sans RetryableHttpClient ; les redirections sont interdites.
    $transport = HttpClient::create(['max_redirects' => 0, 'timeout' => 10, 'max_duration' => 15]);
    $requestOnce = static function (string $method, string $url, array $options) use ($transport, $directory, $run, &$sent, &$status): ResponseInterface {
        if ($sent !== 0) {
            throw new LogicException('Une seule tentative autorisée.');
        }
        ++$sent;
        $response = $transport->request($method, $url, $options);
        $status = $response->getStatusCode();
        // Conserver une réponse privée pour corriger/rejouer hors ligne sans nouvel appel.
        $path = $directory.'/'.$run.'.response.json';
        $saved = @fopen($path, 'x');
        if ($saved === false) {
            throw new RuntimeException('Archivage privé indisponible.');
        }
        chmod($path, 0600);
        fwrite($saved, $response->getContent(false));
        fclose($saved);

        return $response;
    };
    $singleRequest = new class($transport, $requestOnce) implements HttpClientInterface {
        public function __construct(private HttpClientInterface $transport, private Closure $requestOnce) {}

        /** @param array<string, mixed> $options */
        public function request(string $method, string $url, array $options = []): ResponseInterface
        {
            return ($this->requestOnce)($method, $url, $options);
        }

        public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
        {
            return $this->transport->stream($responses, $timeout);
        }

        /** @param array<string, mixed> $options */
        public function withOptions(array $options): static
        {
            throw new LogicException('La configuration de cet essai unique est fixe.');
        }
    };
    $service = new WeatherApiService($singleRequest, $cache, $tracker, new MeteosourceNormalizer(), true, true);
    $forecast = $service->getWeatherData('Nancy', $run, $run);
    echo json_encode(['http_calls' => $sent, 'http_status' => $status, 'days' => count($forecast['daily']['data']), 'cached_for_homepage' => true], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    // Ne jamais afficher les messages HTTP, les en-têtes ou les identifiants SQL.
    echo json_encode(['http_calls' => $sent, 'http_status' => $status, 'error_code' => WeatherApiTracker::errorCode($error), 'retry' => false], JSON_THROW_ON_ERROR)."\n";
    exit(1);
}
