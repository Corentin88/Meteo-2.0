<?php

declare(strict_types=1);

namespace App\Weather\Meteosource;

final class MeteosourceNormalizer
{
    /** Les routes RapidAPI sont distinctes ; une réponse éventuellement enrichie
     * est néanmoins exploitée entièrement sans autre requête.
     * @param array<mixed> $payload
     * @return array<string, mixed>
     */
    public function endpoint(WeatherEndpoint $endpoint, array $payload, ?\DateTimeImmutable $acquired = null): array
    {
        $acquired ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $timezone = $payload['timezone'] ?? null;
        if ($timezone !== null) {
            if (!is_string($timezone)) {
                throw new InvalidWeatherDataException();
            }
            try { new \DateTimeZone($timezone); } catch (\Exception) { throw new InvalidWeatherDataException(); }
        }
        if (!in_array($endpoint, [WeatherEndpoint::Alerts, WeatherEndpoint::Astro], true)) {
            if (($payload['units'] ?? null) === 'us') {
                $payload = $this->metric($payload);
                $payload['units'] = 'metric';
            } elseif (($payload['units'] ?? null) !== 'metric') {
                throw new InvalidWeatherDataException();
            }
        }
        $result = ['fetchedAt' => $acquired->format('c'), 'timezone' => $timezone, 'source' => 'Meteosource RapidAPI', 'units' => 'metric'];
        $names = [$endpoint];
        foreach ([WeatherEndpoint::Current, WeatherEndpoint::Hourly, WeatherEndpoint::Astro, WeatherEndpoint::Alerts] as $other) {
            if ($other !== $endpoint && isset($payload[$other->value])) { $names[] = $other; }
        }
        foreach ($names as $section) {
            $raw = $payload[$section->value] ?? match ($section) {
                WeatherEndpoint::Historical => ['data' => $payload['data'] ?? null],
                WeatherEndpoint::Statistics => $payload['statistics'] ?? null,
                default => null,
            };
            if ($section === WeatherEndpoint::Daily) {
                $result = array_replace($this->daily($payload), $result);
                continue;
            }
            if (!is_array($raw)) { throw new InvalidWeatherDataException(); }
            switch ($section) {
                case WeatherEndpoint::Current:
                    $row = $this->row($raw, $acquired->format('Y-m-d'), $timezone);
                    $row['observedAt'] = $this->timestamp($raw['date'] ?? $raw['observation_time'] ?? null);
                    $row['fetchedAt'] = $acquired->format('c');
                    $result['current'] = $row;
                    break;
                case WeatherEndpoint::Hourly:
                    $result['hourly'] = [];
                    foreach ($this->rows($raw) as $hour) {
                        $date = $this->localTimestamp($hour['date'] ?? null, $timezone);
                        if ($date === null) { throw new InvalidWeatherDataException(); }
                        $row = $this->row($hour, substr($date, 0, 10), $timezone);
                        $row['date'] = $date;
                        $result['hourly'][] = $row;
                    }
                    break;
                case WeatherEndpoint::Alerts:
                    $result['alerts'] = [];
                    foreach ($this->rows($raw) as $alert) {
                        if (!is_string($alert['event'] ?? null) || !is_string($alert['description'] ?? null)) { throw new InvalidWeatherDataException(); }
                        $result['alerts'][] = ['event' => $alert['event'], 'description' => $alert['description'],
                            'headline' => $this->text($alert['headline'] ?? null), 'severity' => $this->text($alert['severity'] ?? null),
                            'certainty' => $this->text($alert['certainty'] ?? null), 'sender' => $this->text($alert['sender'] ?? null),
                            'onset' => $this->localTimestamp($alert['onset'] ?? null, $timezone), 'expires' => $this->localTimestamp($alert['expires'] ?? null, $timezone)];
                    }
                    $result['alertsStatus'] = 'queried';
                    break;
                case WeatherEndpoint::Astro:
                    $result['astro'] = [];
                    foreach ($this->rows($raw) as $day) {
                        if (!is_string($day['day'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day['day']) || $this->timestamp($day['day'].'T00:00:00') === null) { throw new InvalidWeatherDataException(); }
                        $row = ['day' => $day['day'], 'sun' => [], 'moon' => []];
                        foreach (['sun', 'moon'] as $body) {
                            $values = $day[$body] ?? [];
                            if (!is_array($values)) { throw new InvalidWeatherDataException(); }
                            foreach (['rise', 'set'] as $field) {
                                $time = $values[$field] ?? null;
                                if (is_string($time) && preg_match('/^\d{2}:\d{2}:\d{2}$/D', $time)) { $time = $day['day'].'T'.$time; }
                                $row[$body][$field] = $this->localTimestamp($time, $timezone);
                            }
                            foreach (['always_up', 'always_down'] as $field) {
                                if (isset($values[$field]) && !is_bool($values[$field])) { throw new InvalidWeatherDataException(); }
                                $row[$body][$field] = $values[$field] ?? null;
                            }
                        }
                        $row['moon']['phase'] = $this->text($day['moon']['phase'] ?? null);
                        $result['astro'][] = $row;
                    }
                    $first = $result['astro'][0] ?? null;
                    $result['astronomy'] = $first === null ? null : ['day' => $first['day']] + $first['sun'] + ['moon' => $first['moon']];
                    break;
                default:
                    // Extension de contrat seulement : pas de route dashboard ni d'appel automatique.
                    $result[$section->value] = $payload['data'] ?? $payload['statistics'] ?? null;
            }
        }
        $result['availableSections'] = array_map(static fn (WeatherEndpoint $section): string => $section->value, $names);
        return $result;
    }

    /** @param array<mixed> $raw
     * @return list<array<string, mixed>>
     */
    private function rows(array $raw): array
    {
        $data = $raw['data'] ?? null;
        if (!is_array($data) || !array_is_list($data)) { throw new InvalidWeatherDataException(); }
        foreach ($data as $row) { if (!is_array($row)) { throw new InvalidWeatherDataException(); } }
        return $data;
    }

    /** @param array<mixed> $raw
     * @return array<string, mixed>
     */
    private function row(array $raw, string $day, ?string $timezone): array
    {
        $raw['day'] = $day;
        $raw['weather'] ??= is_string($raw['icon'] ?? null) ? $raw['icon'] : ($raw['summary'] ?? null);
        $payload = ['units' => 'metric', 'daily' => ['data' => [$raw]]];
        if ($timezone !== null) { $payload['timezone'] = $timezone; }
        return $this->daily($payload)['daily']['data'][0];
    }

    private function localTimestamp(mixed $value, ?string $timezone): ?string
    {
        $valid = $this->timestamp($value);
        if ($valid === null || $timezone === null) { return $valid; }
        return (new \DateTimeImmutable($valid, new \DateTimeZone($timezone)))->format('c');
    }

    /** Conversion explicite des exemples US ; les requêtes météo demandent metric.
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function metric(array $data, string $parent = ''): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) { $data[$key] = $this->metric($value, is_string($key) ? $key : $parent); continue; }
            if (!is_int($value) && !is_float($value)) { continue; }
            $key = (string) $key;
            if (preg_match('/^(temperature|feels_like|wind_chill|dew_point)(_|$)/', $key) || $parent === 'temperature') { $data[$key] = ($value - 32) / 1.8; }
            elseif ($parent === 'wind' && str_contains($key, 'speed') || $parent === 'wind' && str_contains($key, 'gust')) { $data[$key] = $value * 0.44704; }
            elseif (($parent === 'precipitation' && in_array($key, ['total', 'avg'], true)) || ($key === 'precipitation' && $parent !== 'probability')) { $data[$key] = $value * 25.4; }
            elseif ($key === 'pressure') { $data[$key] = $value * 33.8638866667; }
            elseif ($key === 'visibility') { $data[$key] = $value * 1.609344; }
        }
        return $data;
    }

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
                'wind' => ['speed' => $wind === null ? null : round($wind * 3.6, 2),
                    'gusts' => ($gust = $this->number($values['wind']['gusts'] ?? null, 0)) === null ? null : round($gust * 3.6, 2),
                    'dir' => $this->text($values['wind']['dir'] ?? null),
                    'angle' => $this->number($values['wind']['angle'] ?? null, 0, 360)],
                'precipitation' => ['type' => $this->text($values['precipitation']['type'] ?? null), 'total' => $this->number($values['precipitation']['total'] ?? null, 0)],
                'probability' => [
                    'precipitation' => $this->number($values['probability']['precipitation'] ?? null, 0, 100),
                    'storm' => $this->number($values['probability']['storm'] ?? null, 0, 100),
                    'freeze' => $this->number($values['probability']['freeze'] ?? null, 0, 100),
                ],
                'humidity' => $this->number($values['humidity'] ?? null, 0, 100),
                'pressure' => $this->number($values['pressure'] ?? null, 0),
                'visibility' => $this->number($values['visibility'] ?? null, 0),
                'cloud_cover' => $this->number($values['cloud_cover'] ?? null, 0, 100),
                'dew_point' => $this->number($values['dew_point'] ?? null),
                'uv_index' => $this->number($values['uv_index'] ?? null, 0),
                'sun' => $this->sun($raw['astro']['sun'] ?? $raw['sun'] ?? null, $raw['day']),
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
        ] + $this->sections($payload);
    }

    /** @param array<mixed> $payload
     * @return array<string, mixed>
     */
    private function sections(array $payload): array
    {
        $current = null;
        $raw = $payload['current'] ?? null;
        // Une observation doit porter son horodatage fournisseur, pas celui du téléchargement.
        if (is_array($raw) && ($observed = $this->timestamp($raw['date'] ?? $raw['observation_time'] ?? null)) !== null) {
            $current = $this->daily(['units' => 'metric', 'daily' => ['data' => [array_replace($raw, ['day' => substr($observed, 0, 10)])]]])['daily']['data'][0];
            $current['observedAt'] = $observed;
        }
        $hourly = [];
        $hours = $payload['hourly']['data'] ?? [];
        if (!is_array($hours) || !array_is_list($hours)) {
            throw new InvalidWeatherDataException();
        }
        foreach ($hours as $hour) {
            if (!is_array($hour) || ($date = $this->timestamp($hour['date'] ?? null)) === null) {
                throw new InvalidWeatherDataException();
            }
            $row = $this->daily(['units' => 'metric', 'daily' => ['data' => [array_replace($hour, ['day' => substr($date, 0, 10)])]]])['daily']['data'][0];
            $row['date'] = $date;
            $hourly[] = $row;
        }
        $alerts = [];
        // L'absence de section n'est jamais une confirmation d'absence d'alerte.
        $rawAlerts = $payload['alerts']['data'] ?? null;
        if ($rawAlerts !== null) {
            if (!is_array($rawAlerts) || !array_is_list($rawAlerts)) {
                throw new InvalidWeatherDataException();
            }
            foreach ($rawAlerts as $alert) {
                if (!is_array($alert) || !is_string($alert['event'] ?? null) || !is_string($alert['description'] ?? null)) {
                    throw new InvalidWeatherDataException();
                }
                $alerts[] = ['event' => $alert['event'], 'description' => $alert['description']];
            }
        }

        return ['current' => $current, 'hourly' => $hourly, 'astronomy' => $this->sun($payload['daily']['data'][0]['astro']['sun'] ?? $payload['daily']['data'][0]['sun'] ?? null, $payload['daily']['data'][0]['day'] ?? ''), 'alerts' => $alerts,
            'alertsStatus' => $rawAlerts === null ? 'unavailable' : 'queried'];
    }

    private function timestamp(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})?$/D', $value)) {
            return null;
        }
        try {
            new \DateTimeImmutable($value);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                return null;
            }
        } catch (\Exception) {
            return null;
        }

        return $value;
    }

    /** @return array{rise: ?string, set: ?string}|null */
    private function sun(mixed $value, string $day): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new InvalidWeatherDataException();
        }
        $times = [];
        foreach (['rise', 'set'] as $field) {
            $time = $value[$field] ?? null;
            if (is_string($time) && preg_match('/^\d{2}:\d{2}:\d{2}$/D', $time)) {
                $time = $day.'T'.$time;
            }
            $times[$field] = $this->timestamp($time);
        }

        return $times['rise'] === null && $times['set'] === null ? null : ['rise' => $times['rise'], 'set' => $times['set']];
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
