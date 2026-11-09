<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\GeocodingService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class GeocodingServiceTest extends TestCase
{
    public function testValidatedCityUsesNominatimOnceAndRetainsStableIdentity(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
            self::assertSame('nominatim.openstreetmap.org', parse_url($url, PHP_URL_HOST));
            self::assertSame("L'Haÿ-les-Roses", $params['q']);
            self::assertSame(0, $options['max_redirects']);
            return new MockResponse('[{"lat":"48.78","lon":"2.33","osm_type":"relation","osm_id":123}]');
        });
        $service = new GeocodingService($http, new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $first = $service->resolveCity("L'Haÿ-les-Roses");
        self::assertSame($first, $service->resolveCity("l'haÿ-les-roses"));
        self::assertSame('osm:relation:123', $first['id']);
        self::assertSame(48.78, $first['lat']);
        self::assertSame(1, $http->getRequestsCount());
        $this->expectExceptionMessage('temporairement limitée');
        try { $service->resolveCity('Paris'); } finally { self::assertSame(1, $http->getRequestsCount()); }
    }

    public function testInvalidCityCannotReachNominatim(): void
    {
        $http = new MockHttpClient([]);
        $this->expectException(\InvalidArgumentException::class);
        try { (new GeocodingService($http))->resolveCity('<script>'); }
        finally { self::assertSame(0, $http->getRequestsCount()); }
    }
}
