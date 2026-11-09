<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Tests\Support\SimulatedWeatherProvider;
use App\Weather\Tracking\WeatherTrackingException;
use App\Weather\WeatherProviderInterface;
use App\Service\WeatherApiService;
use App\Weather\Meteosource\WeatherEndpoint;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class DashboardRenderingTest extends KernelTestCase
{
    public function testOfflineShellHasNoWeatherOrGeocodingSideEffects(): void
    {
        self::bootKernel();
        $provider = $this->createMock(WeatherProviderInterface::class);
        $provider->expects(self::never())->method('getWeatherByCity');
        $provider->expects(self::never())->method('getWeatherByCoordinates');
        self::getContainer()->set(WeatherProviderInterface::class, $provider);
        $response = self::$kernel->handle(Request::create('/offline'));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('manifest.webmanifest', (string) $response->getContent());
        self::assertStringContainsString('Prévisions indisponibles hors connexion', (string) $response->getContent());
        self::assertStringNotContainsString('data-weather-page="true"', (string) $response->getContent());
    }

    private function page(?WeatherProviderInterface $provider = null, string $query = 'Nancy'): Response
    {
        self::bootKernel();
        if ($provider !== null) {
            self::getContainer()->set(WeatherProviderInterface::class, $provider);
        } else {
            self::assertInstanceOf(SimulatedWeatherProvider::class, self::getContainer()->get(WeatherProviderInterface::class));
        }
        $request = Request::create('/?ville='.urlencode($query));
        $request->server->set('REMOTE_ADDR', '192.0.2.'.random_int(1, 254));

        return self::$kernel->handle($request);
    }

    public function testSimulatedDashboardRendersSevenDaysWithoutExternalResources(): void
    {
        $response = $this->page();
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertStringContainsString('Nancy', $html);
        self::assertStringNotContainsString('cdn.jsdelivr', $html);
        self::assertStringNotContainsString('fonts.googleapis', $html);
        self::assertStringNotContainsString('Aperçu simulé', $html);
        self::assertStringContainsString('7 jours', $html);
        self::assertStringContainsString('Prévisions horaires', $html);
        self::assertStringNotContainsString('mÃ©tÃ©o', $html);
    }

    public function testInvalidSearchReturnsAnErrorInsteadOfRedirectingToNancy(): void
    {
        $response = $this->page(null, '<script>');
        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($response->isRedirection());
        self::assertStringContainsString('Vérifiez votre recherche', (string) $response->getContent());
    }

    public function testStaleForecastKeepsItsActualAcquisitionTime(): void
    {
        $data = (new SimulatedWeatherProvider())->getWeatherByCity('Nancy');
        $data['stale'] = true;
        $data['fetchedAt'] = '2026-01-15T10:00:00Z';
        $provider = $this->createMock(WeatherProviderInterface::class);
        $provider->expects(self::once())->method('getWeatherByCity')->willReturn($data);
        $response = $this->page($provider);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('anciennes', (string) $response->getContent());
        self::assertStringContainsString('2026-01-15T10:00:00Z', (string) $response->getContent());
    }

    public function testEmptyForecastHasAnExplicitUnavailableState(): void
    {
        $provider = $this->createMock(WeatherProviderInterface::class);
        $provider->expects(self::once())->method('getWeatherByCity')->willReturn(['data' => [], 'city' => 'Nancy']);
        $response = $this->page($provider);
        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('Aucune prévision disponible', (string) $response->getContent());
    }

    public function testExhaustedQuotaRendersAnErrorWithoutRetryingTheProvider(): void
    {
        $provider = $this->createMock(WeatherProviderInterface::class);
        $provider->expects(self::once())->method('getWeatherByCity')->willThrowException(new WeatherTrackingException('quota_exhausted', 429));
        $response = $this->page($provider);
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('60', $response->headers->get('Retry-After'));
        self::assertStringContainsString('Limite météo atteinte', (string) $response->getContent());
    }

    public function testSectionRefreshRequiresPostAndCsrfBeforeAnyProviderCall(): void
    {
        self::bootKernel();
        $api = $this->createMock(WeatherApiService::class);
        $api->expects(self::never())->method('getSection');
        self::getContainer()->set(WeatherApiService::class, $api);
        $request = Request::create('/weather/sections/alerts', 'POST', ['lat' => '48', 'lon' => '6', '_token' => 'invalid']);
        self::assertSame(403, self::$kernel->handle($request)->getStatusCode());
    }

    public function testAuthorizedSectionRequestUsesCoordinatesAndReturnsToCity(): void
    {
        self::bootKernel();
        $api = $this->createMock(WeatherApiService::class);
        $api->expects(self::once())->method('getSection')->with(WeatherEndpoint::Alerts, 48.6921, 6.1844)->willReturn(['alerts' => []]);
        self::getContainer()->set(WeatherApiService::class, $api);
        $data = (new SimulatedWeatherProvider())->getWeatherByCity('Nancy');
        $data['location'] = ['lat' => 48.6921, 'lon' => 6.1844];
        $provider = $this->createMock(WeatherProviderInterface::class);
        $provider->expects(self::once())->method('getWeatherByCity')->willReturn($data);
        self::getContainer()->set(WeatherProviderInterface::class, $provider);
        // Le formulaire est produit par le même vrai moteur Twig que le dashboard.
        $get = Request::create('/?ville=Nancy', server: ['REMOTE_ADDR' => '192.0.2.249']);
        $html = (string) self::$kernel->handle($get)->getContent();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//form[contains(@action,"/weather/sections/alerts")]//input[@name="_token"]');
        self::assertNotFalse($nodes);
        $input = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $input);
        $post = Request::create('/weather/sections/alerts', 'POST', ['lat' => '48.6921', 'lon' => '6.1844', 'ville' => 'Nancy', '_token' => $input->getAttribute('value')]);
        $post->setSession($get->getSession());
        $response = self::$kernel->handle($post);
        self::assertTrue($response->isRedirect('/?ville=Nancy'));
    }

    public function testFrenchLabelsReplaceTechnicalCodesAndObsoleteControlsAreAbsent(): void
    {
        $data = (new SimulatedWeatherProvider())->getWeatherByCity('Nancy');
        $data['data'][0]['weather'] = 'psbl_rain';
        $data['data'][0]['summary'] = 'Mostly cloudy.';
        $data['data'][1]['weather'] = 'unknown_provider_code';
        $data['location'] = ['lat' => 48.6921, 'lon' => 6.1844];
        $provider = $this->createMock(WeatherProviderInterface::class);
        $provider->expects(self::once())->method('getWeatherByCity')->willReturn($data);
        $html = (string) $this->page($provider)->getContent();
        self::assertStringContainsString('Risque de pluie', $html);
        self::assertStringContainsString('Conditions météo non précisées', $html);
        self::assertStringNotContainsString('psbl_rain', $html);
        self::assertStringNotContainsString('unknown_provider_code', $html);
        self::assertStringNotContainsString('Mostly cloudy', $html);
        self::assertStringNotContainsString('minutely', $html);
        foreach (['current', 'hourly', 'astro'] as $section) {
            self::assertStringNotContainsString('/weather/sections/'.$section, $html);
        }
    }

    public function testRemovedMinutelyRouteCannotTriggerAnyRequest(): void
    {
        self::bootKernel();
        $api = $this->createMock(WeatherApiService::class);
        $api->expects(self::never())->method('getSection');
        self::getContainer()->set(WeatherApiService::class, $api);
        self::assertSame(404, self::$kernel->handle(Request::create('/weather/sections/minutely', 'POST'))->getStatusCode());
    }
}
