<?php

declare(strict_types=1);

namespace App\Weather\Meteosource;

final class MeteosourceNormalizer
{
    /**
     * @param array<mixed> $payload
     * @return list<array<string, mixed>>
     */
    public function places(array $payload): array
    {
        if (!array_is_list($payload)) {
            throw new InvalidWeatherDataException();
        }
        $places = [];
        foreach ($payload as $place) {
            if (!is_array($place) || !is_string($place['place_id'] ?? null) || trim($place['place_id']) === '' || !is_string($place['name'] ?? null) || trim($place['name']) === '') {
                throw new InvalidWeatherDataException();
            }
            $places[] = array_intersect_key($place, array_flip(['place_id', 'name', 'country', 'adm_area1', 'adm_area2', 'timezone', 'lat', 'lon', 'type']));
        }

        return $places;
    }

    /**
     * @param array<mixed> $payload
     * @return array<string, mixed>
     */
    public function daily(array $payload): array
    {
        if (($payload['units'] ?? null) !== 'metric' || (isset($payload['timezone']) && !is_string($payload['timezone']))) {
            throw new InvalidWeatherDataException();
        }
        try {
            // /daily RapidAPI omet le fuseau. UTC sert seulement à valider les
            // dates calendaires ; aucun fuseau de lieu n'est inventé en sortie.
            $timezone = new \DateTimeZone($payload['timezone'] ?? 'UTC');
        } catch (\Exception) {
            throw new InvalidWeatherDataException();
        }
        $rawDays = $payload['daily']['data'] ?? null;
        if (!is_array($rawDays) || !array_is_list($rawDays) || $rawDays === []) {
            throw new InvalidWeatherDataException();
        }
        $days = [];
        foreach ($rawDays as $raw) {
            if (!is_array($raw) || !is_string($raw['day'] ?? null)) {
                throw new InvalidWeatherDataException();
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw['day'], $timezone);
            if ($date === false || $date->format('Y-m-d') !== $raw['day'] || isset($days[$raw['day']])) {
                throw new InvalidWeatherDataException();
            }
            $values = $raw['all_day'] ?? $raw;
            if (!is_array($values)) {
                throw new InvalidWeatherDataException();
            }
            foreach (['wind', 'probability', 'precipitation'] as $field) {
                if (isset($values[$field]) && !is_array($values[$field])) {
                    throw new InvalidWeatherDataException();
                }
            }
            $wind = $this->number($values['wind']['speed'] ?? $values['wind_speed'] ?? null, 0);
            $min = $this->number($values['temperature_min'] ?? null);
            $max = $this->number($values['temperature_max'] ?? null);
            if ($min !== null && $max !== null && $min > $max) {
                throw new InvalidWeatherDataException();
            }
            $icon = $raw['icon_num'] ?? $raw['icon'] ?? null;
            if ($icon !== null && (!is_int($icon) || $icon < 1 || $icon > 36)) {
                throw new InvalidWeatherDataException();
            }
            $days[$raw['day']] = [
                'day' => $raw['day'], 'timezone' => isset($payload['timezone']) ? $timezone->getName() : null,
                'weather' => $this->text($values['weather'] ?? $raw['weather'] ?? null),
                'icon' => $icon === null ? '' : (string) $icon,
                'summary' => $this->text($raw['summary'] ?? $values['summary'] ?? null),
                'temperature' => $this->number($values['temperature'] ?? null),
                'temperature_min' => $min, 'temperature_max' => $max,
                'feels_like' => $this->number($values['feels_like'] ?? null),
                // Le contrat metric utilise m/s ; l'interface existante affiche km/h.
                'wind' => ['speed' => $wind === null ? null : round($wind * 3.6, 2)],
                'precipitation' => ['type' => $this->text($values['precipitation']['type'] ?? null)],
                'probability' => [
                    'precipitation' => $this->number($values['probability']['precipitation'] ?? null, 0, 100),
                    'storm' => $this->number($values['probability']['storm'] ?? null, 0, 100),
                    'freeze' => $this->number($values['probability']['freeze'] ?? null, 0, 100),
                ],
                'humidity' => $this->number($values['humidity'] ?? null, 0, 100),
            ];
            $day = $days[$raw['day']];
            if ($day['temperature'] === null && $min === null && $max === null && $wind === null && $day['humidity'] === null && $day['summary'] === '' && $day['weather'] === '' && $day['icon'] === '') {
                throw new InvalidWeatherDataException();
            }
        }
        ksort($days);

        return [
            'daily' => ['data' => array_values($days)], 'timezone' => isset($payload['timezone']) ? $timezone->getName() : null,
            'units' => 'metric', 'source' => 'Meteosource RapidAPI',
            'measurementUnits' => ['temperature' => '°C', 'windSpeed' => 'km/h', 'probability' => '%', 'humidity' => '%'],
            'fetchedAt' => gmdate('c'),
            'alertsStatus' => 'unavailable',
        ];
    }

    private function number(mixed $value, ?float $minimum = null, ?float $maximum = null): ?float
    {
        if ($value === null) {
            return null;
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || ($minimum !== null && $value < $minimum) || ($maximum !== null && $value > $maximum)) {
            throw new InvalidWeatherDataException();
        }

        return (float) $value;
    }

    private function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new InvalidWeatherDataException();
        }

        return $value;
    }
}
