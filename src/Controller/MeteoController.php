<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Request;
use Psr\Log\LoggerInterface;
use App\Weather\WeatherProviderInterface;
use App\Service\WeatherFormattingService;
use App\Service\InputValidationService;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use App\Service\WeatherApiService;
use App\Weather\Meteosource\WeatherEndpoint;

class MeteoController extends AbstractController
{
    public function __construct(
        private WeatherProviderInterface $weatherRetrievalService,
        private WeatherFormattingService $weatherFormattingService,
        private InputValidationService $inputValidationService,
        private LoggerInterface $logger,
        private RateLimiterFactoryInterface $weatherSearchLimiter,
        private WeatherApiService $weatherApiService,
    ) {}

    #[Route('/', name: 'meteo')]
    public function index(Request $request): Response
    {
        $response = new Response();
        $response->headers->set('X-Robots-Tag', 'index, follow');
        // Récupération de l'IP du client
        $clientIp = $request->getClientIp();

        // Création d'un limiter pour cette IP
        $limiter = $this->weatherSearchLimiter->create($clientIp);

        // Tentative de consommation d'un token
        $limit = $limiter->consume(1);

        // Si la limite est atteinte
        if (!$limit->isAccepted()) {

            // Log de l'abus potentiel
            $this->logger->warning('Rate limit atteint', [
                'ip' => $clientIp,
                'retry_after' => $limit->getRetryAfter()->getTimestamp()
            ]);

            // Retourne une erreur 429 avec le temps d'attente
            return $this->unavailable('Trop de recherches', 'Vous avez effectué trop de recherches en peu de temps. Veuillez patienter avant de réessayer.', 429, max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
        try {
            // Validation et récupération des paramètres
            $coords = $this->inputValidationService->validateCoordinates(
                $request->query->get('lat'),
                $request->query->get('lon')
            );

            // Récupération des données météo
            if ($coords) {
                $result = $this->weatherRetrievalService->getWeatherByCoordinates(
                    $coords['lat'],
                    $coords['lon']
                );
            } else {
                $city = $this->inputValidationService->validateCity(
                    $request->query->get('ville', 'Nancy')
                );
                $result = $this->weatherRetrievalService->getWeatherByCity($city);
            }

            // Normalisation et formatage des données
            $dailyData = $this->weatherFormattingService->normalizeWeatherData($result['data']);

            if (empty($dailyData)) {
                return $this->unavailable('Aucune prévision disponible', 'Aucune donnée météo n’est disponible pour ce lieu. Essayez une autre ville.', 503);
            }

            $dailyData = $this->weatherFormattingService->formatDates($dailyData);
            $todayWeather = $dailyData[0] ?? null;

            if (!$todayWeather) {
                throw new \RuntimeException("Données du jour manquantes");
            }

            // Préparation des données pour le template
            $templateData = $this->weatherFormattingService->prepareTemplateData($todayWeather, $dailyData, $result);
            $templateData['ville'] = $result['city'];
            $templateData['stale'] = $result['stale'] ?? false;
            $templateData['fetchedAt'] = $result['fetchedAt'] ?? null;
            $templateData['locationLabel'] = $result['city'];
            $templateData['currentDateLabel'] = $todayWeather['formattedDay'] ?? '';
            $templateData['canFavorite'] = $coords === null;
            $templateData['favoriteId'] = $result['location']['id'] ?? 'city:'.mb_strtolower($result['city']);
            $templateData['location'] = $result['location'] ?? null;

            return $this->render('meteo/index.html.twig', $templateData, $response);
        } catch (\InvalidArgumentException $e) {
            return $this->unavailable('Vérifiez votre recherche', $e->getMessage(), 400);
        } catch (\Exception $e) {
            $this->logger->error('Source météo indisponible.', ['exception_type' => $e::class]);
            $status = $e instanceof \App\Weather\Tracking\WeatherTrackingException ? $e->httpStatus : 503;

            $quota = $status === 429;

            return $this->unavailable($quota ? 'Limite météo atteinte' : 'Météo momentanément indisponible', $quota ? 'Le quota météo est atteint. Les prévisions seront à nouveau disponibles plus tard.' : 'La source météo est indisponible et aucune prévision en cache ne peut être affichée. Réessayez plus tard ou recherchez une autre ville.', $status, $quota ? 60 : null);
        }
    }

    #[Route('/weather/sections/{endpoint}', name: 'meteo_section', methods: ['POST'])]
    public function section(string $endpoint, Request $request): Response
    {
        $type = WeatherEndpoint::tryFrom($endpoint);
        if ($type !== WeatherEndpoint::Alerts) {
            return $this->unavailable('Section indisponible', 'Cette section ne fait pas partie du dashboard.', 404);
        }
        if (!$this->isCsrfTokenValid('weather-section-'.$endpoint, $request->request->get('_token'))) {
            return $this->unavailable('Formulaire expiré', 'Rechargez la page avant de réessayer.', 403);
        }
        try {
            $coords = $this->inputValidationService->validateCoordinates($request->request->get('lat'), $request->request->get('lon'));
            if ($coords === null) { throw new \InvalidArgumentException('Les coordonnées sont requises.'); }
            $city = $request->request->get('ville');
            $target = $city ? ['ville' => $this->inputValidationService->validateCity($city)] : $coords;
        } catch (\InvalidArgumentException $error) {
            return $this->unavailable('Vérifiez votre recherche', $error->getMessage(), 400);
        }
        try {
            $this->weatherApiService->getSection($type, $coords['lat'], $coords['lon']);
        } catch (\Throwable $error) {
            $this->logger->warning('Complément météo indisponible.', ['section' => $endpoint, 'exception_type' => $error::class]);
            $this->addFlash('error', 'Ce complément météo est indisponible. Les autres prévisions restent affichées.');
        }
        return $this->redirectToRoute('meteo', $target);
    }

    private function unavailable(string $title, string $message, int $status, ?int $retryAfter = null): Response
    {
        $response = new Response('', $status);
        if ($retryAfter !== null) {
            $response->headers->set('Retry-After', (string) $retryAfter);
        }

        return $this->render('meteo/unavailable.html.twig', [
            'errorTitle' => $title,
            'errorMessage' => $message,
            'retryAfter' => $retryAfter,
            'searchCity' => '',
        ], $response);
    }
}
