# Meteo (Symfony 7.2)

Application météo avec Symfony 7.2 qui permet :
- Recherche météo par nom de ville.
- Géolocalisation navigateur (fallback sur Nancy).
- Affichage du jour et des 7 prochains jours avec icônes.

Elle s’appuie sur :
- OpenStreetMap Nominatim pour résoudre les villes validées en coordonnées.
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
- Dashboard responsive avec prévisions du jour, détails et liste sur 7 jours.
- Recherche de ville et géolocalisation au clic, utilisables sans compte.
- Thèmes clair, sombre et système ; seul le thème est mémorisé localement.
- Chargement annoncé, données anciennes datées et erreurs explicites, sans
  redirection silencieuse. Les informations météo manquantes restent signalées.
- Les données quotidiennes sont présentées comme des prévisions, pas comme une
  observation en temps réel. Nancy est le lieu initial en l'absence de paramètres.

Tous les modes applicatifs (`dev`, `local`, `real`, `prod`) utilisent Meteosource.
Les fixtures, le fournisseur simulé et le client HTTP hors ligne restent exclusivement
dans `tests/Support/` et dans la configuration `when@test`. Les styles, scripts et icônes
du dashboard sont servis localement, sans CDN.

---

## APIs utilisées
- Nominatim (OpenStreetMap)
  - Recherche validée : `https://nominatim.openstreetmap.org/search?q={ville}&format=jsonv2&limit=1&accept-language=fr`.
  - Cache des lieux : 30 jours ; verrou global et maximum 1 requête/seconde, sans autocomplétion.
  - Serveur configurable par `NOMINATIM_BASE_URL`. Attribution OpenStreetMap dans le pied de page.
  - Header requis : `User-Agent: <USERAGENT>`
  - Politique : https://operations.osmfoundation.org/policies/nominatim/

- Meteosource via RapidAPI
  - Routes météo : `current`, `daily`, `hourly`, `astro`, `alerts`.
  - Toutes utilisent les coordonnées `lat` et `lon`, avec `language=fr`.
  - `units=metric` est demandé pour les routes de mesures ; aucun `find_places` ni `find_places_prefix`.
  - Headers :
    - `x-rapidapi-host: ai-weather-by-meteosource.p.rapidapi.com`
    - `x-rapidapi-key: <RAPIDAPI_KEY>`

Le fournisseur applicatif est `MeteosourceRapidApiProvider`, via
`WeatherProviderInterface`. Il exploite les cinq routes météo RapidAPI et réutilise le transport, les quotas, l'idempotence et le
cache Symfony. Seul l'environnement `test` utilise le fournisseur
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
  - `src/Service/GeocodingService.php` : recherche Nominatim en cache, limitée globalement à 1 requête/seconde.
  - `src/Service/WeatherApiService.php` : appels RapidAPI + cache par endpoint.
  - `src/Service/WeatherRetrievalService.php`, `src/Service/WeatherFormattingService.php` : orchestration/formatage (référencés par le contrôleur).
- Les classes de l'ancien cache SQL sont conservées hors autoload dans `legacy/weather-cache/`.
- Templates
  - `templates/meteo/index.html.twig`, `templates/base.html.twig`.
- Frontend
  - `public/js/geolocalisation.js` (géolocalisation au clic)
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
remise à zéro des compteurs existants. Les recherches Nominatim sont indépendantes du budget RapidAPI et mises en cache 30 jours. Nancy utilise ses coordonnées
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
Les fixtures et mocks des tests ne consomment jamais RapidAPI.
Aucun secret ni corps de prévision n'est écrit dans SQL.

---

## Cache
`src/Service/WeatherApiService.php` utilise `CacheInterface`. Les données normalisées
partagent une clé par endpoint et coordonnées arrondies à quatre décimales :
`meteosource_v1_weather_section_{endpoint}_{lat}_{lon}`. Les recherches par nom,
GPS et favoris réutilisent les mêmes données météo ; Nominatim garde son cache propre.

TTL configurables en secondes par `WEATHER_TTL_CURRENT=1800`,
`WEATHER_TTL_HOURLY=3600`, `WEATHER_TTL_DAILY=21600`, `WEATHER_TTL_ASTRO=86400`
et `WEATHER_TTL_ALERTS=1800` (paramètres par défaut dans `config/services.yaml`).
Un en-tête HTTP `Expires` valide et futur peut raccourcir cette fraîcheur, sans la prolonger.
Sa présence sur RapidAPI n'est pas présumée. Aucun rafraîchissement périodique :
seules les sections expirées d'un lieu consulté peuvent déclencher des appels.
Les anciens caches quotidiens normalisés sont repris sans changer leur date ni
prolonger leur fraîcheur ou leur rétention, y compris quand le quota est épuisé.

Le cache réduit la charge et l’usage des quotas API.

En mode réel, le cache Symfony est indépendant du cache de compilation et stocké
sur le volume Docker `weather_cache` (`/var/cache/meteo-weather`). Les dernières
prévisions réussies sont conservées 7 jours pour le repli après expiration des
durées de fraîcheur ci-dessus. Leur date de récupération est préservée et un bandeau
« données anciennes » est affiché ; après échec, une pause de 60 secondes évite
les tentatives répétées. Les opérations avec clé d'idempotence gardent leurs erreurs.

## Docker : développement et fournisseur réel

Les fichiers Compose sont indépendants (ne pas les superposer). `local` active
le debug de développement ; `real` le désactive. Tous deux utilisent le même
fournisseur réel et le même volume météo persistant :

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
La géolocalisation est déclenchée uniquement au clic ; Nominatim résout les villes
après validation, puis Meteosource reçoit leurs coordonnées. Le nom du lieu GPS
est résolu via le géocodage inverse Nominatim en cache. PHPUnit conserve les fixtures et le transport simulés.

Les favoris (10 villes maximum) restent dans le navigateur et ne déclenchent
aucun préchargement météo. Chaque ville conserve son propre cache ; ouvrir un
favori réutilise ce cache. Les coordonnées GPS ne sont pas enregistrées en favoris.

Les exemples fournis des 11 routes sont conservés dans `tests/Fixtures/meteosource-reference/`.
Ils servent uniquement aux tests ; aucun exemple ancien n'alimente le cache réel.
Le normaliseur traite séparément `current`, `daily`, `hourly`, `astro`, `alerts`
et leurs fuseaux, les métriques et la conversion explicite des
exemples US. `/current` ne fournit pas de date d'observation dans la référence :
l'interface affiche la date réelle de récupération, sans en inventer une.

La recherche ou la sélection d'une ville charge automatiquement `daily`, `current`,
`hourly` et `astro`, en réutilisant leurs caches. Durées de fraîcheur : quotidien
6 h, conditions 30 min, heures 1 h, astronomie 24 h, alertes 30 min. Les erreurs secondaires
laissent les données principales affichées et appliquent une pause avant de
réessayer (2 min). Les anciennes alertes sont conservées uniquement dans le cache
de repli ; elles ne sont pas affichées comme des alertes actuelles. Le bouton
protégé par CSRF permet aussi de consulter les alertes à la demande.
La réservation SQL des sections secondaires laisse deux requêtes disponibles
pour les conditions actuelles et les prévisions quotidiennes, y compris sur
la borne glissante de 31 jours. Le plafond global de 90/mois et 20/minute reste
appliqué atomiquement. Le repli conserve jusqu'à 7 jours de données réelles.
Les réponses effectivement groupées sont réparties dans les caches sans nouvel
appel ; aucun endpoint groupé du contrat direct n'est supposé accessible via RapidAPI.
`minutely` et ses contrôles ont été supprimés du dashboard et du client météo.

Mesures sur fixtures : 5 appels et 5 réservations à froid (`daily`, `current`,
`hourly`, `astro`, `alerts`), 0 appel et 0 réservation avec un cache frais,
1 appel si une seule section expire. Une tentative HTTP échouée reste consommée ;
une réservation refusée n'envoie aucune requête. Les TTL ne garantissent pas la
fraîcheur sous consultation intensive : 90 appels représentent environ 18 jeux
de cinq sections, et les sections secondaires préservent deux appels prioritaires.
Le fournisseur annonce des mises à jour des conditions de 10 à 60 minutes et
des prévisions horaires généralement chaque heure ; les TTL restent un compromis
avec le quota, pas une promesse de fréquence d'observation
([fréquences annoncées](https://www.meteosource.com/meteosource-data-update)).

Les codes météo restent inchangés dans les données internes. `WeatherLabels`
centralise les libellés français, les phases lunaires, directions du vent,
types de précipitation et niveaux de gravité. Les filtres Twig les appliquent
aussi aux anciens caches. Une condition inconnue ou une description étrangère
non traduisible reçoit un message français explicite, jamais un code technique.
`language=fr` reste demandé aux endpoints météo.

`WeatherEndpoint` réserve `historical_weather` et `weather_statistics` pour une
extension future ; ces routes ne peuvent pas être demandées depuis le dashboard.
Les journées ont des détails dépliables ; le graphique horaire dispose d'un tableau
accessible et le graphique horaire conserve un tableau accessible.

Les 36 icônes PNG numérotées font 70 × 70 px. Le héros les affichait à 240 px :
il les affiche désormais à leur taille native, en conservant les petites icônes
et les correspondances. Le sprite 420 × 420 est une grille de ces mêmes petites
images, pas une source HD. Une grande icône nette demanderait les originaux HD
du même jeu ; aucune interpolation ni conversion artificielle en SVG n'est utilisée.

La réponse de l'essai diagnostique autorisé est conservée uniquement dans le
volume runtime, avec permissions `0600`. `bin/replay-meteosource.php` affiche sa
structure sans valeurs ; `--cache` permet de la retraiter sans aucun réseau en
préservant sa date d'acquisition. `/daily` RapidAPI peut omettre le fuseau : il
reste alors inconnu. Aucun essai réel supplémentaire n'est autorisé par ces outils.

---

## PWA et installation

Le site et la PWA partagent Symfony/Twig. Le manifest propose le mode standalone,
les icônes 192/512 px et l'icône iOS 180 px reprennent le nuage de l'interface.
Sur Android et ordinateur compatibles, le bouton « Installer l'application »
apparaît uniquement quand le navigateur fournit une invitation utilisable.
Sur iPhone/iPad : ouvrir dans Safari, Partager → Sur l'écran d'accueil → Ajouter.
Les instructions sont masquées en mode standalone.

Le service worker précharge seulement la page `/offline` et les ressources statiques.
Les pages météo déjà affichées sont enregistrées séparément par lieu : dix au maximum,
pendant sept jours au maximum. Elles gardent la date de récupération, affichent
« Hors connexion — données anciennes » dès le rendu et retirent alertes et
formulaires d'actualisation. Une ville absente du cache affiche un état vide,
sans réutiliser les prévisions d'une autre ville. Les erreurs HTTP ne remplissent
pas ce cache. Favoris et thèmes restent dans leur stockage local existant.
Les coordonnées n'apparaissent pas en clair dans les clés du cache navigateur
et les champs GPS/CSRF sont retirés des copies hors ligne.

La position est demandée au clic uniquement, arrondie à quatre décimales pour la
météo et à trois pour le nom Nominatim. Le géocodage inverse utilise le cache
Symfony et la même limite globale d'une requête Nominatim par seconde que la
recherche. Refus, timeout ou nom indisponible conservent la recherche manuelle.

Aucun rafraîchissement météo en arrière-plan, à l'installation ou au retour du réseau.
Une mise à jour du service worker attend le bouton « Mettre à jour l'application »
avant activation et rechargement. Pour changer les ressources, incrémenter ensemble
`VERSION` dans `public/sw.js` et `framework.assets.version` dans
`config/packages/assets.yaml`. Le nettoyage ne touche qu'aux anciens caches statiques
Météo V2 ; le cache météo navigateur reste distinct du cache fournisseur et des quotas SQL.

Tests locaux : Docker V2 démarré, Node.js et Chrome installés, puis `npm ci` et
`npm run test:frontend`. Le serveur de test est temporaire sur `http://localhost:8096`
et rend des fixtures via Symfony en environnement `test`, sans réseau fournisseur.
`npm run pwa:icons` régénère les PNG depuis le SVG local. PHPUnit et PHPStan restent
exécutés dans le conteneur. Les essais iPhone de cette suite sont des simulations Chrome.

`http://localhost` est accepté comme contexte sécurisé sur l'ordinateur. Sur un
téléphone, `localhost` désigne le téléphone et une IP LAN en HTTP ne suffit pas :
utiliser une URL HTTPS accessible depuis l'appareil, avec certificat reconnu,
qui sert exclusivement la V2. Aucun tunnel ni hébergement n'est créé par ces tests.
Pour une recette sans consommation API, utiliser des fixtures ; la consultation
du fournisseur réel exige toujours une autorisation explicite.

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
