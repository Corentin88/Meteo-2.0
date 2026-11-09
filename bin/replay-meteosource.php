<?php

declare(strict_types=1);

use App\Weather\Meteosource\MeteosourceNormalizer;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Contracts\Cache\ItemInterface;

require dirname(__DIR__).'/vendor/autoload.php';

/** @return mixed */
function forecastShape(mixed $value): mixed
{
    if (!is_array($value)) {
        return get_debug_type($value);
    }
    if (array_is_list($value)) {
        return ['count' => count($value), 'first' => $value === [] ? null : forecastShape($value[0])];
    }

    return array_map(forecastShape(...), $value);
}

try {
    // Aucun client HTTP : relecture exclusive de la réponse diagnostique privée.
    $path = dirname(__DIR__).'/var/livechecks/diagnostic-live-request.response.json';
    $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('Réponse JSON indisponible.');
    }
    if (($argv[1] ?? '') !== '--cache') {
        echo json_encode(forecastShape($data), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
        exit(0);
    }
    $result = (new MeteosourceNormalizer())->daily($data);
    $acquired = filemtime($path);
    if ($acquired === false || $acquired < time() - 604800) {
        throw new RuntimeException('Réponse trop ancienne pour le repli de sept jours.');
    }
    $result['fetchedAt'] = gmdate('c', $acquired);
    $result['location'] = ['name' => 'Nancy', 'lat' => 48.6921, 'lon' => 6.1844];
    $cache = new FilesystemAdapter('meteosource', 0, '/var/cache/meteo-weather');
    foreach (['meteosource_v1_weather_data_nancy' => 43200, 'meteosource_v1_weather_data_nancy_last_success' => 604800] as $key => $ttl) {
        if ($acquired + $ttl <= time()) {
            continue;
        }
        $cache->delete($key);
        $cache->get($key, static function (ItemInterface $item) use ($result, $acquired, $ttl): array {
            $item->expiresAt((new DateTimeImmutable())->setTimestamp($acquired + $ttl));

            return $result;
        });
    }
    echo json_encode(['network_calls' => 0, 'days' => count($result['daily']['data']), 'cached_for_homepage' => true], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Relecture interrompue : '.$error::class."\n");
    exit(1);
}
