<?php

declare(strict_types=1);

// Aperçu exclusivement automatisé : configuration test et aucun transport réel.
require __DIR__.'/bootstrap.php';

use App\Kernel;
use App\Weather\Meteosource\MeteosourceNormalizer;
use App\Weather\Meteosource\WeatherEndpoint;
use App\Weather\WeatherProviderInterface;
use Symfony\Component\HttpFoundation\Request;

$normalizer = new MeteosourceNormalizer();
$data = [];
foreach ([WeatherEndpoint::Daily, WeatherEndpoint::Current, WeatherEndpoint::Hourly, WeatherEndpoint::Astro, WeatherEndpoint::Alerts] as $route) {
    $payload = json_decode((string) file_get_contents(__DIR__.'/Fixtures/meteosource-reference/'.$route->value.'.json'), true, 512, JSON_THROW_ON_ERROR);
    $data = array_replace($data, $normalizer->endpoint($route, $payload, new DateTimeImmutable('2022-02-17T12:00:00Z')));
}
$data['data'] = $data['daily']['data'];
$data['city'] = 'Nancy';
$data['location'] = ['lat' => 37.81021, 'lon' => -122.42282];
$data['stale'] = true;
$provider = new class($data) implements WeatherProviderInterface {
    /** @param array<string, mixed> $data */
    public function __construct(private array $data) {}
    public function getWeatherByCity(string $city, ?string $idempotencyKey = null, string $requester = 'interactive'): array { return $this->data; }
    public function getWeatherByCoordinates(float $lat, float $lon, ?string $idempotencyKey = null, string $requester = 'interactive'): array { return $this->data; }
};
$kernel = new Kernel('test', false);
$kernel->boot();
$kernel->getContainer()->get('test.service_container')->set(WeatherProviderInterface::class, $provider);
$response = $kernel->handle(Request::create('/?ville=Nancy', 'GET', server: ['REMOTE_ADDR' => '192.0.2.251']));
if ($response->getStatusCode() !== 200) { throw new RuntimeException('Rendu de référence indisponible.'); }
echo str_replace(['<head>', '<body>'], ['<head><base href="http://localhost:8085/">', '<body><aside role="note">Aperçu automatique de test — exemples JSON anciens, pas la météo actuelle.</aside>'], (string) $response->getContent());
$kernel->shutdown();
