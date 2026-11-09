<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use App\Kernel;
use App\Tests\Support\SimulatedWeatherProvider;
use App\Weather\WeatherProviderInterface;
use Symfony\Component\HttpFoundation\Request;

$pages = [];
foreach (['Nancy', 'Lyon', 'gps', 'Ancienne', 'Erreur', 'offline'] as $name) {
    $kernel = new Kernel('test', false);
    $kernel->boot();
    $provider = new class($name) implements WeatherProviderInterface {
        public function __construct(private string $name) {}
        public function getWeatherByCity(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array
        {
            if ($this->name === 'Erreur') { return ['data' => [], 'city' => $city]; }
            $data = (new SimulatedWeatherProvider())->getWeatherByCity($city);
            $data['fetchedAt'] = '2026-11-09T10:00:00Z';
            $data['stale'] = $this->name === 'Ancienne';
            $data['location'] = ['name' => $city, 'lat' => 48.6921, 'lon' => 6.1844];
            $data['alertsStatus'] = 'queried';
            $data['alerts'] = [['event' => 'Alerte de test', 'description' => 'Alerte fictive à masquer hors connexion.']];
            return $data;
        }
        public function getWeatherByCoordinates(float $lat, float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array
        {
            return $this->getWeatherByCity('Nancy GPS');
        }
    };
    $kernel->getContainer()->get('test.service_container')->set(WeatherProviderInterface::class, $provider);
    $url = match ($name) { 'offline' => '/offline', 'gps' => '/?lat=48.6921&lon=6.1844', default => '/?ville='.$name };
    $response = $kernel->handle(Request::create($url, server: ['REMOTE_ADDR' => '192.0.2.'.random_int(1, 254)]));
    if ($response->getStatusCode() !== ($name === 'Erreur' ? 503 : 200)) {
        throw new RuntimeException('Rendu PWA de test indisponible : '.$name);
    }
    $pages[$name] = (string) $response->getContent();
    $kernel->shutdown();
}
echo json_encode($pages, JSON_THROW_ON_ERROR);
