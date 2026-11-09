<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\GeocodingService;

/** Résolution géographique fixe pour les tests du transport météo, sans réseau. */
final class FixtureCityResolver extends GeocodingService
{
    public function __construct() {}

    public function resolveCity(string $city): array
    {
        return ['name' => $city, 'lat' => 1.0, 'lon' => 2.0, 'id' => 'fixture:'.mb_strtolower($city)];
    }
}
