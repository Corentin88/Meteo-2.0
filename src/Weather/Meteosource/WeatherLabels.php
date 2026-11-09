<?php

declare(strict_types=1);

namespace App\Weather\Meteosource;

/** Libellés de présentation : les identifiants du fournisseur restent inchangés. */
final class WeatherLabels
{
    private const DESCRIPTION_UNAVAILABLE = 'Description détaillée indisponible en français.';
    /** Codes observés dans les références et variantes de conditions Meteosource.
     * @var array<string, string>
     */
    public const CONDITIONS = [
        'not_available' => 'Conditions non disponibles', 'na' => 'Conditions non disponibles',
        'sunny' => 'Ensoleillé', 'clear' => 'Ciel dégagé',
        'mostly_sunny' => 'Plutôt ensoleillé', 'mostly_clear' => 'Plutôt dégagé',
        'partly_sunny' => 'Éclaircies', 'partly_clear' => 'Partiellement dégagé',
        'mostly_cloudy' => 'Très nuageux', 'cloudy' => 'Nuageux', 'overcast' => 'Couvert',
        'overcast_with_low_clouds' => 'Couvert avec nuages bas', 'fog' => 'Brouillard', 'mist' => 'Brume',
        'light_rain' => 'Pluie faible', 'rain' => 'Pluie', 'heavy_rain' => 'Pluie forte',
        'psbl_rain' => 'Risque de pluie', 'possible_rain' => 'Risque de pluie',
        'rain_shower' => 'Averses de pluie', 'rain_showers' => 'Averses de pluie',
        'light_rain_shower' => 'Faibles averses de pluie', 'heavy_rain_shower' => 'Fortes averses de pluie',
        'heavy_rain_showers' => 'Fortes averses de pluie', 'drizzle' => 'Bruine',
        'thunderstorm' => 'Orage', 'thunderstorms' => 'Orages', 'storm' => 'Orage',
        'psbl_tstorm' => 'Risque d’orage', 'psbl_thunderstorm' => 'Risque d’orage',
        'thunderstorm_with_hail' => 'Orage avec grêle', 'light_snow' => 'Neige faible',
        'snow' => 'Neige', 'heavy_snow' => 'Neige forte', 'psbl_snow' => 'Risque de neige',
        'snow_shower' => 'Averses de neige', 'snow_showers' => 'Averses de neige',
        'heavy_snow_shower' => 'Fortes averses de neige', 'heavy_snow_showers' => 'Fortes averses de neige',
        'rain_and_snow' => 'Pluie et neige mêlées', 'sleet' => 'Pluie et neige mêlées',
        'light_sleet' => 'Faible pluie et neige mêlées', 'heavy_sleet' => 'Forte pluie et neige mêlées',
        'psbl_sleet' => 'Risque de pluie et neige mêlées', 'freezing_rain' => 'Pluie verglaçante',
        'psbl_freezing_rain' => 'Risque de pluie verglaçante', 'ice_pellets' => 'Granules de glace',
        'hail' => 'Grêle', 'windy' => 'Venteux', 'haze' => 'Brume sèche',
        // Réponses déjà localisées et anciens caches : conserver aussi ces libellés.
        'nuageux' => 'Nuageux', 'couvert' => 'Couvert', 'ensoleillé' => 'Ensoleillé',
        'éclaircies' => 'Éclaircies', 'clair' => 'Ciel dégagé', 'pluie' => 'Pluie',
        'neige' => 'Neige', 'brouillard' => 'Brouillard', 'brume' => 'Brume',
        'orage' => 'Orage', 'orages' => 'Orages', 'bruine' => 'Bruine', 'grêle' => 'Grêle',
    ];

    public static function condition(?string $value): string
    {
        $value = trim($value ?? '');
        $key = str_replace([' ', '-'], '_', mb_strtolower(rtrim($value, '.! ')));
        return self::CONDITIONS[$key] ?? (self::frenchText($value) ? $value : 'Conditions météo non précisées');
    }

    public static function description(?string $value): string
    {
        $value = trim($value ?? '');
        $key = str_replace([' ', '-'], '_', mb_strtolower(rtrim($value, '.! ')));
        return self::CONDITIONS[$key] ?? (self::frenchText($value) ? $value : self::DESCRIPTION_UNAVAILABLE);
    }

    public static function alertTitle(?string $value): string
    {
        $label = self::description($value);
        return $label === self::DESCRIPTION_UNAVAILABLE ? 'Alerte météorologique' : $label;
    }

    private static function frenchText(string $value): bool
    {
        if ($value === '' || str_contains($value, '_')) { return false; }
        if (preg_match('/\b(?:cloudy|rain|showers?|snow|thunderstorms?|mostly|partly|clear|sunny|overcast|fog|sleet|windy|warning|afternoon|morning|evening|through|with|will|chance|dry|warm|cold|wet|weather|forecast|expected|next|hour)\b/i', $value)) { return false; }
        return (bool) preg_match('/[àâçéèêëîïôùûüœ]|\b(?:ciel|temps|vent|pluie|neige|gel|orage|brume|couvert|humide|soleil|nuages?|averses?|faibles?|forte?s?|givre|verglas|le|la|les|des|du|de|avec|sans|et|un|une|en|au|sur|pour|dans)\b/iu', $value);
    }

    public static function term(?string $value, string $group): string
    {
        $tables = [
            'severity' => ['extreme' => 'Extrême', 'severe' => 'Grave', 'moderate' => 'Modérée', 'minor' => 'Faible', 'unknown' => 'Non précisée'],
            'phase' => ['new_moon' => 'Nouvelle lune', 'waxing_crescent' => 'Premier croissant', 'first_quarter' => 'Premier quartier', 'waxing_gibbous' => 'Lune gibbeuse croissante', 'full_moon' => 'Pleine lune', 'waning_gibbous' => 'Lune gibbeuse décroissante', 'last_quarter' => 'Dernier quartier', 'third_quarter' => 'Dernier quartier', 'waning_crescent' => 'Dernier croissant'],
            'precipitation' => ['none' => 'Aucune', 'rain' => 'Pluie', 'snow' => 'Neige', 'rain_and_snow' => 'Pluie et neige mêlées', 'sleet' => 'Pluie et neige mêlées', 'freezing_rain' => 'Pluie verglaçante', 'ice_pellets' => 'Granules de glace', 'hail' => 'Grêle'],
            'direction' => ['n' => 'Nord', 'nne' => 'Nord-nord-est', 'ne' => 'Nord-est', 'ene' => 'Est-nord-est', 'e' => 'Est', 'ese' => 'Est-sud-est', 'se' => 'Sud-est', 'sse' => 'Sud-sud-est', 's' => 'Sud', 'ssw' => 'Sud-sud-ouest', 'sw' => 'Sud-ouest', 'wsw' => 'Ouest-sud-ouest', 'w' => 'Ouest', 'wnw' => 'Ouest-nord-ouest', 'nw' => 'Nord-ouest', 'nnw' => 'Nord-nord-ouest'],
        ];
        return $tables[$group][mb_strtolower(trim($value ?? ''))] ?? 'Non renseigné';
    }
}
