# Meteo (Symfony 7.2)

Application météo avec Symfony 7.2 qui permet :
- Recherche météo par nom de ville.
- Géolocalisation navigateur (fallback sur Nancy).
- Affichage du jour et des 7 prochains jours avec icônes.

Elle s’appuie sur :
- OpenStreetMap Nominatim (reverse geocoding) pour déduire la ville depuis des coordonnées GPS.
- RapidAPI (Meteosource) pour récupérer les prévisions.
- Cache Symfony pour limiter les appels API.

---

## Prérequis
- PHP >= 8.2
- Composer
- Serveur web pointant vers le dossier `public/` (Symfony CLI, WAMP/XAMPP, Nginx/Apache)
- Base de données (MySQL/MariaDB ou SQLite pour tests)

---

## Installation
1. Cloner le projet et se placer dans le répertoire :
   ```bash
   git clone <votre-repo> Meteo
   cd Meteo
   ```
2. Installer les dépendances :
   ```bash
   composer install
   ```
3. Configurer les variables d’environnement (voir sections ci-dessous). Au minimum :
   - `APP_SECRET`
   - `DATABASE_URL`
   - `RAPIDAPI_KEY`
   - `USERAGENT`

---

## Configuration des variables d’environnement
Les variables d’environnement se déclarent dans `.env` (par défaut), `.env.local` (non commité) ou via l’environnement système. Ne mettez jamais de secrets de production dans un fichier versionné.

Variables nécessaires :
- `APP_ENV` (ex : `dev`, `prod`)
- `APP_SECRET` (chaîne aléatoire)
- `DATABASE_URL` (connexion Doctrine)
- `RAPIDAPI_KEY` (clé RapidAPI pour Meteosource)
- `USERAGENT` (obligatoire pour Nominatim, ex : `YourApp/1.0 (mail@example.com)`)

Exemple prêt à l’emploi :
```dotenv
APP_ENV=dev
APP_SECRET=ChangeMe_1234567890abcdef

# MySQL/MariaDB (WAMP)
DATABASE_URL="mysql://user:password@127.0.0.1:3306/Meteo?serverVersion=10.11.2-MariaDB&charset=utf8mb4"

# RapidAPI (Meteosource)
RAPIDAPI_KEY=your-rapidapi-key

# Nominatim (obligatoire)
USERAGENT="YourAppName/1.0 (contact@example.com)"
```

> Note : Vous pouvez utiliser SQLite pour un démarrage rapide en dev/test :
> ```dotenv
> DATABASE_URL="sqlite:///%kernel.project_dir%/var/data_%kernel.environment%.db"
> ```

---

## Lancement du serveur
- Avec Symfony CLI :
  ```bash
  symfony serve -d
  ```
  Application sur http://127.0.0.1:8000/

- Avec WAMP/XAMPP :
  - Pointez le DocumentRoot vers le dossier `public/`.
  - Accédez via http://localhost/ (ou http://localhost/Meteo/ selon votre config).

---

## Utilisation
- Page principale : `GET /`
  - Par ville : `/?ville=Nancy`
  - Par coordonnées : `/?lat=48.6921&lon=6.1844`

UI :
- Champ de ville + bouton Rechercher.
- Icône « 🎯 » pour géolocalisation navigateur.
- Fallback automatique vers `Nancy` en cas d’échec ou d’absence de paramètres.

---

## APIs utilisées
- Nominatim (OpenStreetMap)
  - Reverse : `https://nominatim.openstreetmap.org/reverse?lat={lat}&lon={lon}&format=json&accept-language=fr`
  - Header requis : `User-Agent: <USERAGENT>`
  - Politique : https://operations.osmfoundation.org/policies/nominatim/

- Meteosource via RapidAPI
  - Rechercher un lieu : `https://ai-weather-by-meteosource.p.rapidapi.com/find_places?text={city}&language=fr`
  - Données quotidiennes :
    - par `place_id` : `.../daily?place_id={id}&language=fr&units=metric`
    - par coordonnées : `.../daily?lat={lat}&lon={lon}&language=fr&units=metric`
  - Headers :
    - `x-rapidapi-host: ai-weather-by-meteosource.p.rapidapi.com`
    - `x-rapidapi-key: <RAPIDAPI_KEY>`

Le fournisseur actif hors développement est `MeteosourceRapidApiProvider`, via
`WeatherProviderInterface`. Il conserve les endpoints RapidAPI existants
`find_places` / `daily` et réutilise le transport, les quotas, l'idempotence et le
cache Symfony. Les environnements `dev`, `local` et `test` utilisent le fournisseur
simulé et un client HTTP hors ligne. Les appels authentifiés sont désactivés par
défaut : `METEO_REAL_WEATHER_ENABLED=1` ne doit être défini qu'après accord pour
consommer l'API, avec une clé et une période de quota valides.

Les réponses quotidiennes sont validées avant mise en cache et avant succès du
suivi : dates locales valides, fuseau, unités `metric`, types et plages des valeurs.
Les données journalières plates ou sous `all_day` sont adaptées au template ; le
vent est converti de m/s en km/h, les pourcentages restent sur 0–100, les mesures
manquantes restent nulles. Les alertes non interrogées restent indisponibles. Les
entrées normalisées utilisent un nouveau préfixe de cache pour éviter les anciennes
données brutes. Une panne du géocodage ne supprime pas une prévision GPS disponible.

Les fixtures PHPUnit sont synthétiques. La
[documentation publique Meteosource](https://www.meteosource.com/documentation)
décrit également son API directe ; elle ne prouve pas les droits de l'abonnement
RapidAPI utilisé ici. La couverture réelle et le contrat exact restent à confirmer
par une réponse authentifiée autorisée ; aucune requête réelle n'est nécessaire
pour exécuter les tests.

---

## Architecture du projet
- Contrôleur
  - `src/Controller/MeteoController.php` (route `/`)
- Services
  - `src/Service/InputValidationService.php` : validation ville/coordonnées.
  - `src/Service/GeocodingService.php` : Nominatim reverse (header `User-Agent`).
  - `src/Service/WeatherApiService.php` : appels RapidAPI + cache 12h.
  - `src/Service/WeatherRetrievalService.php`, `src/Service/WeatherFormattingService.php` : orchestration/formatage (référencés par le contrôleur).
- Les classes de l'ancien cache SQL sont conservées hors autoload dans `legacy/weather-cache/`.
- Templates
  - `templates/meteo/index.html.twig`, `templates/base.html.twig`.
- Frontend
  - `public/js/geolocalisation.js` (géoloc auto + clic)
  - `public/js/meteo.js` (UI : messages, couleurs de températures)
  - `public/assets/icons/...` (icônes météo)

---

## Base de données
La base MariaDB dédiée `meteo_v2` existe déjà. La migration initiale
`migrations/Version20261108000000.php` est préparée pour un schéma applicatif vide,
mais son application nécessite un accord explicite. Elle crée uniquement :

- `weather_quota_period` : limites et compteurs durables par fournisseur, budget et période ;
- `weather_refresh` : historique des actualisations et clés d'idempotence hachées par demandeur ;
- `weather_api_attempt` : réservations et résultats techniques des tentatives, utilisés aussi pour les statistiques.

Les prévisions ne sont pas stockées en SQL : `WeatherRetrievalService` utilise
le cache Symfony de `WeatherApiService`. Les migrations historiques `ALTER TABLE
weather_data` sont archivées dans `legacy/migrations/`, hors découverte Doctrine.
Aucune donnée SQL existante n'est supprimée. Les tables techniques sont gérées
par migrations DBAL et exclues de la comparaison de schéma ORM ; ne pas générer
leur évolution avec un diff ORM. Les dates techniques sont en UTC. Le rollback
automatique de ce socle est refusé pour préserver le registre des quotas.

Le suivi est intégré à `WeatherApiService` : chaque tentative physique réserve
une unité par transaction courte et verrou de ligne avant HTTP. Succès, erreurs
HTTP/JSON et timeouts sont enregistrés sans recréditer la réservation. Les appels
ne sont pas automatiquement repris et les redirections sont désactivées.
Un HTTP 429 conserve son erreur d'origine et son `Retry-After` impose une pause
dans le cache Symfony (60 secondes par défaut si l'en-tête est absent ou invalide).

Le mode `real` partage le budget fixe `rapidapi-main` entre tous les visiteurs et
endpoints : plafond de 90 requêtes par mois civil UTC et 20 réservations sur les
60 dernières secondes. Une borne supplémentaire de 90 tentatives sur 31 jours
glissants inclut les anciens essais, même sur d'autres clés de budget, et protège
une période de facturation décalée. La période mensuelle est créée au premier besoin, sans
remise à zéro des compteurs existants. Les recherches de lieu consomment aussi
ce budget ; elles sont mises en cache 30 jours. Nancy utilise ses coordonnées
connues pour éviter cette recherche. Période chevauchante, épuisée ou registre
indisponible : aucun nouvel appel fournisseur. Le cache reste consultable.

Les méthodes météo acceptent une clé d'idempotence optionnelle et un identifiant
de demandeur (par défaut `interactive`). La clé est hachée ; réutiliser la même
clé avec un autre lieu est refusé. Un résultat réussi est rejoué depuis un cache
Symfony pendant 12 heures ; résultat évincé, opération en cours ou déjà échouée :
aucun nouvel appel avec cette clé, une erreur explicite est levée. Les opérations
échouées ou interrompues ne sont pas automatiquement relancées. Les verrous flock
par lieu et par clé utilisent le volume runtime partagé par les processus de
l'unique instance applicative ; plusieurs hôtes demanderaient un stockage de
verrous distribué. Les transactions SQL ne restent jamais ouvertes pendant HTTP.

Les dates `retain_until` sont fixées à sept jours. La purge et les agrégats de
statistiques restent à planifier ; aucune suppression SQL n'est automatisée ici.
Le mode `local` conserve `SimulatedWeatherProvider` et n'enregistre aucune
consommation RapidAPI. Aucun secret ni corps de prévision n'est écrit dans SQL.

---

## Cache
`src/Service/WeatherApiService.php` utilise `CacheInterface` (TTL : 12h) :
- Par ville : `weather_data_{ville}`
- Par coordonnées : `weather_coords_{lat}_{lon}`

Le cache réduit la charge et l’usage des quotas API.

En mode réel, le cache Symfony est indépendant du cache de compilation et stocké
sur le volume Docker `weather_cache` (`/var/cache/meteo-weather`). Les dernières
prévisions réussies sont conservées 7 jours pour le repli après expiration des
12 heures de fraîcheur. Leur date de récupération est préservée et un bandeau
« données anciennes » est affiché ; après échec, une pause de 60 secondes évite
les tentatives répétées. Les opérations avec clé d'idempotence gardent leurs erreurs.

## Docker : simulation et fournisseur réel

Les fichiers Compose sont indépendants (ne pas les superposer) :

```bash
docker compose --env-file .env.docker.local -f compose.local.yaml up -d --no-deps meteo-v2
docker compose --env-file .env.docker.local -f compose.real.yaml up -d --no-deps meteo-v2
```

Le second sélectionne `APP_ENV=real`, sans debug, sur `http://localhost:8085`.
La clé reste dans `.env.docker.local`, ignoré par Git, et dans l'environnement
serveur. Ne pas afficher `docker compose config` sans `--quiet` ni inspecter les
variables du conteneur. Aucun compte utilisateur n'est nécessaire.

Les appels réels restent bloqués par défaut (`METEO_REAL_WEATHER_ENABLED=0`).
Après accord explicite, le premier essai se lance une seule fois :

```bash
docker compose --env-file .env.docker.local -f compose.real.yaml exec -T -u www-data -e METEO_LIVE_ONE_REQUEST_APPROVED=yes meteo-v2 php bin/check-meteosource-live.php --run-approved
```

Il appelle uniquement les prévisions de Nancy, remplit le cache d'accueil et
consomme le budget global. Un marqueur persistant interdit de relancer cet essai,
même après erreur ; ni retry ni redirection HTTP. L'activation du renouvellement
normal demande ensuite `METEO_REAL_WEATHER_ENABLED=1` dans le fichier privé et une
recréation du seul service applicatif avec la commande du mode réel ci-dessus.
La géolocalisation est déclenchée uniquement au clic ; le géocodage Nominatim
reste hors ligne en mode réel. PHPUnit conserve les fixtures et le transport simulés.

La réponse de l'essai diagnostique autorisé est conservée uniquement dans le
volume runtime, avec permissions `0600`. `bin/replay-meteosource.php` affiche sa
structure sans valeurs ; `--cache` permet de la retraiter sans aucun réseau en
préservant sa date d'acquisition. `/daily` RapidAPI peut omettre le fuseau : il
reste alors inconnu. Aucun essai réel supplémentaire n'est autorisé par ces outils.

---

## Déploiement (prod)
- Compiler les envs :
  ```bash
  composer dump-env prod
  ```
- S’assurer que le serveur pointe sur `public/`.
- Définir un `APP_SECRET` fort et des variables d’environnement réelles.

---

## Dépannage
- 403/429 avec Nominatim : vérifiez `USERAGENT` (doit être personnalisé et inclure un contact).
- 401/403 RapidAPI : vérifiez `RAPIDAPI_KEY` et les quotas.
- Icônes manquantes : assurez-vous que `public/assets/icons/...` existe et que le chemin dans les templates correspond.
- Redirections intempestives : vérifiez les paramètres `lat/lon` et la géolocalisation navigateur (`public/js/geolocalisation.js`).

---

## Licence
Moi
