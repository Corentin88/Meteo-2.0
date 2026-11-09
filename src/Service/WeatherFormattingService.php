<?php

namespace App\Service;

class WeatherFormattingService
{
    private \IntlDateFormatter $formatter;

    public function __construct()
    {
        $this->formatter = new \IntlDateFormatter(
            'fr_FR', 
            \IntlDateFormatter::FULL, 
            \IntlDateFormatter::NONE
        );
    }

    /**
     * Normalise les données météo pour avoir toujours le même format
     *
     * @param array<mixed> $dailyData
     * @return array<mixed>
     */
    public function normalizeWeatherData(array $dailyData): array
    {
        // Gère les différents formats de réponse API
        if (isset($dailyData['daily']['data'])) {
            return $dailyData['daily']['data'];
        }
        
        if (isset($dailyData['daily'])) {
            return $dailyData['daily'];
        }
        
        return $dailyData;
    }

    /**
     * Formate les dates pour tous les jours
     *
     * @param array<array<string, mixed>> $dailyData
     * @return array<array<string, mixed>>
     */
    public function formatDates(array $dailyData): array
    {
        $shortFormatter = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, 'EEE d MMM');
        foreach ($dailyData as &$day) {
            if (!isset($day['day']) || !is_string($day['day']) || trim($day['day']) === '') {
                throw new \InvalidArgumentException('La date de prévision est requise');
            }

            $date = new \DateTime($day['day']);
            $day['formattedDay'] = ucfirst($this->formatter->format($date));
            $day['shortDay'] = ucfirst($shortFormatter->format($date));
        }
        
        return $dailyData;
    }

    /**
     * Prépare les données pour le template
     *
     * @param array<string, mixed> $todayWeather
     * @param array<array<string, mixed>> $dailyData
     * @param array<string, mixed> $sections
     * @return array<string, mixed>
     */
    public function prepareTemplateData(array $todayWeather, array $dailyData, array $sections = []): array
    {
        $current = $sections['current'] ?? null;
        if (is_array($current)) {
            foreach (['temperature', 'weather', 'icon', 'summary', 'feels_like', 'wind', 'precipitation', 'probability', 'humidity', 'pressure', 'visibility', 'cloud_cover', 'dew_point', 'uv_index'] as $field) {
                $todayWeather[$field] = $current[$field] ?? null;
            }
        }
        $astro = $sections['astronomy'] ?? $dailyData[0]['sun'] ?? null;
        $timezone = $sections['timezone'] ?? null;
        $localDay = (new \DateTimeImmutable('now', new \DateTimeZone($timezone ?? 'UTC')))->format('Y-m-d');
        foreach ($sections['astro'] ?? [] as $item) {
            if ($item['day'] === $localDay) { $astro = ['day' => $item['day']] + $item['sun'] + ['moon' => $item['moon']]; break; }
        }
        return [
            'day' => $todayWeather['formattedDay'] ?? '',
            'weather' => $todayWeather['weather'] ?? '',
            'icon' => $todayWeather['icon'] ?? '',
            'summary' => $todayWeather['summary'] ?? '',
            'temperature' => $todayWeather['temperature'] ?? null,
            'temperatureMin' => $todayWeather['temperature_min'] ?? null,
            'temperatureMax' => $todayWeather['temperature_max'] ?? null,
            'feelsLike' => $todayWeather['feels_like'] ?? null,
            'windSpeed' => $todayWeather['wind']['speed'] ?? null,
            'precipitationType' => $todayWeather['precipitation']['type'] ?? '',
            'probabilityPrecipitation' => $todayWeather['probability']['precipitation'] ?? null,
            'probabilityStorm' => $todayWeather['probability']['storm'] ?? null,
            'probabilityFreeze' => $todayWeather['probability']['freeze'] ?? null,
            'humidity' => $todayWeather['humidity'] ?? null,
            'dailyData' => array_slice($dailyData, 1, 6),
            'weekForecast' => array_slice($dailyData, 0, 7),
            // Le fournisseur actuel ne retourne que des données quotidiennes.
            'currentObserved' => is_array($current),
            'observedAt' => $current['observedAt'] ?? null,
            'currentFetchedAt' => $current['fetchedAt'] ?? $sections['sectionMetadata']['current']['fetchedAt'] ?? null,
            'timezone' => $timezone,
            'pressure' => $todayWeather['pressure'] ?? null,
            'precipitationTotal' => $todayWeather['precipitation']['total'] ?? null,
            'windGusts' => $todayWeather['wind']['gusts'] ?? null,
            'windDirection' => $todayWeather['wind']['dir'] ?? '',
            'visibility' => $todayWeather['visibility'] ?? null,
            'cloudCover' => $todayWeather['cloud_cover'] ?? null,
            'dewPoint' => $todayWeather['dew_point'] ?? null,
            'uvIndex' => $todayWeather['uv_index'] ?? null,
            'hourlyForecast' => array_slice($sections['hourly'] ?? [], 0, 24),
            'astronomy' => $astro,
            'sectionMetadata' => $sections['sectionMetadata'] ?? [],
            'alerts' => $sections['alerts'] ?? [],
            'alertsStatus' => $sections['alertsStatus'] ?? 'unavailable',
        ];
    }
}
