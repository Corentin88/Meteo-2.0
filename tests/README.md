# Socle de tests Météo V2

## Portée

PHPUnit 12.5 est installé directement dans les dépendances de développement et verrouillé dans `composer.lock`. Le socle couvre les services existants sans changer leur comportement. Aucun BrowserKit, bridge PHPUnit ou test-pack n'est ajouté à cette étape : les tests du noyau et des parcours HTTP seront préparés séparément.

Organisation :

- `Unit/` : comportements corrects de validation, formatage, cache en mémoire, erreurs HTTP/JSON simulées et invariants de l'environnement de test ;
- `KnownRegression/` : comportement souhaité face aux défauts existants, avec de vraies assertions en échec ;
- `bootstrap.php` : environnement factice et autoload Composer uniquement ;
- `../phpunit.xml.dist` : les deux suites sont incluses par défaut, sans exclusion ni baseline masquant les défauts.

Les données et coordonnées utilisées sont synthétiques. Les fixtures JSON ne prouvent pas le contrat de l'abonnement RapidAPI. Aucun test ne dépend d'une météo ou d'une réponse fournisseur réelle.

## Isolation

Le bootstrap refuse un environnement autre que `test`, puis force des valeurs fictives dans `$_ENV`, `$_SERVER` et `getenv()`. Le XML impose `APP_ENV=test` ; `.env.test` est également corrigé et ne contient que des valeurs fictives. Aucun `.env`, `.env.local` ou fichier Docker privé n'est chargé par le bootstrap. `.env.test` peut désormais être versionné, les fichiers locaux privés restent ignorés.

Les tests n'incluent ni `autoload_runtime.php`, ni le front controller, ni le noyau Symfony. Ils n'instancient pas Doctrine, PDO ou un client SQL. `DATABASE_URL` utilise le domaine réservé invalide `database.invalid` ; sa plateforme déclarée est fictive. Ce paramètre ne remplace pas l'isolation d'un futur test SQL.

Tous les appels météo passent par `MockHttpClient`/`MockResponse` et un cache `ArrayAdapter` propre au test. Les callbacks vérifient destination, méthode et nombre d'appels ; une requête inattendue échoue sans client réel de secours. Nominatim n'est jamais instancié dans cette première suite ; ses futurs tests devront aussi utiliser un double HTTP.

Les commandes ci-dessous utilisent `--network none`, aucune configuration ou réseau MariaDB/n8n, aucun serveur Apache. Sources et dépendances sont en lecture seule ; seul le volume runtime V2 reçoit le cache PHPUnit sous `var/cache/phpunit`. Les tests ne doivent pas être lancés via le service web connecté aux réseaux comme si cette connexion constituait une isolation.

## Exécution Docker

Sous PowerShell, préparer les arguments suivants (les volumes V2 doivent déjà exister ; ne pas les supprimer ou les recréer) :

```powershell
$meteoTestDockerArgs = @(
    'run', '--rm', '--network', 'none', '--pull', 'never',
    '--user', '33:33', '--env', 'APP_ENV=test',
    '--mount', 'type=bind,source=D:\Sites Internet\Meteo,target=/var/www/html,readonly',
    '--mount', 'type=volume,source=meteo-v2_composer_vendor,target=/var/www/html/vendor,readonly',
    '--mount', 'type=volume,source=meteo-v2_symfony_runtime,target=/var/www/html/var',
    '--entrypoint', 'php', 'meteo-v2-php:local'
)

# Tests des comportements corrects : code de sortie 0 attendu.
docker @meteoTestDockerArgs vendor/bin/phpunit --configuration phpunit.xml.dist --testsuite Unit

# Régressions connues : code de sortie non nul attendu tant que le métier n'est pas corrigé.
docker @meteoTestDockerArgs vendor/bin/phpunit --configuration phpunit.xml.dist --testsuite KnownRegression

# Exécution complète : les régressions sont visibles, jamais implicitement exclues.
docker @meteoTestDockerArgs vendor/bin/phpunit --configuration phpunit.xml.dist

# Analyse statique existante : ses défauts métier ne sont pas corrigés par ce socle.
docker @meteoTestDockerArgs vendor/bin/phpstan analyse --configuration=phpstan.dist.neon --no-progress
```

L'exécution utilise le PHPUnit installé, pas `simple-phpunit`, afin de ne pas télécharger d'outillage au lancement des tests. Aucune couverture n'est demandée : Xdebug ou PCOV n'est pas nécessaire. Les tests PHPUnit n'exécutent pas JavaScript et ne remplacent pas une recette navigateur.

## Régressions connues volontairement visibles

| Défaut | Résultat attendu après une future correction | Situation actuelle |
|---|---|---|
| Apostrophe dans une ville | Conserver le texte métier brut jusqu'au rendu HTML | Entité HTML retournée par la validation |
| Longueur Unicode | Mesurer des caractères, pas des octets | Une ville synthétique de 26 caractères est refusée |
| Latitude absente, longitude présente | Rejeter la paire incomplète | Recherche par coordonnées abandonnée silencieusement |
| Longitude absente, latitude présente | Rejeter la paire incomplète | Même défaut |
| Recherche fournisseur avec apostrophe/accent | Transmettre le nom original encodé pour l'URL | Échappement HTML avant l'appel simulé |
| JSON invalide dans le parcours coordonnées | Rendre l'erreur observable | Exception absorbée, tableau vide retourné |
| Prévision sans date | Rejeter la donnée invalide | Date du jour inventée |

Ces tests ne sont ni ignorés, ni marqués incomplets, ni convertis en succès. Leur correction demandera une intervention métier distincte ; leurs assertions ne doivent pas être inversées pour rendre le rapport vert.

## Dépréciation Doctrine et prochaines étapes

La validation CLI précédente a relevé la dépréciation DoctrineBundle 2.16 demandant `doctrine.orm.enable_native_lazy_objects: true`. L'option n'est pas activée par cette intervention ; `config/packages/doctrine.yaml` et les entités restent inchangés. Les tests unitaires ne démarrent pas Doctrine et ne constituent donc pas une nouvelle validation de ce paramètre. Examiner son activation et les options de proxies séparément, après accord.

Avant les migrations Symfony 7.4 puis 8.x, compléter avec :

1. Tests contrôleur sans SQL pour la boucle Nancy, les statuts et `Retry-After` ;
2. tests d'orchestration avec horloge injectable pour la vraie date de récupération, minuit/fuseaux et le cache ancien ;
3. tests des homonymes, régulation Nominatim et budget global avant chaque appel ;
4. tests JavaScript/clavier pour GPS zéro, refus et états d'interface ;
5. recette SQL isolée et autorisée pour migrations, réservations atomiques et idempotence.

PHPUnit 12 exige PHP >= 8.3 ; le runtime 8.4.27 convient. Les tests utilisent l'API publique de PHPUnit et les services Symfony déjà installés. Cela facilite leur reprise sur 7.4 et 8.x sans prouver leur compatibilité effective avant une résolution et une exécution sur chaque palier. Réévaluer PHPUnit et les dépendances de tests au moment de migrer ; ne pas mettre Symfony à jour pour rendre le socle vert.

## Résultats et dette à conserver visibles

Exécution du 8 novembre 2026, PHP 8.4.27 et PHPUnit 12.5.43, dans Docker sans réseau :

| Vérification | Résultat |
|---|---|
| Suite `Unit` | 48 tests, 131 assertions, succès ; remplacement d'un environnement hôte `dev` et d'une clé hôte fictive également vérifié |
| Exécution complète | 55 tests, 148 assertions, 7 échecs correspondant exactement aux régressions connues ci-dessus ; code de sortie 1 attendu tant que le métier reste inchangé |
| Syntaxe PHP | 8 fichiers de tests/bootstrap et `vendor/autoload_runtime.php` valides |
| Manifeste et plateforme Composer | Valides ; extensions requises disponibles |
| PHPStan niveau 6 | 17 erreurs dans `src/`, aucune dans les nouveaux tests ; code de sortie non nul conservé |
| Versions | 24 paquets de test ajoutés ; seul paquet existant mis à jour : `nikic/php-parser` 5.6.1 vers 5.9.0 ; exigences runtime et versions Symfony inchangées |

PHPStan niveau 6 reste la référence du projet : aucune exclusion globale ni baseline n'est ajoutée pour cacher ses erreurs héritées. Elles concernent notamment les types de tableaux/génériques, l'identifiant d'entité et la résolution de la méthode du repository. Elles demandent une correction métier/typage distincte.

L'audit du lock avant l'ajout de PHPUnit a signalé **49 avis de sécurité sur 15 paquets Symfony/Twig**, sans paquet abandonné ; la simulation et l'installation du socle affichent le même total. Ils sont préexistants à cet ajout. Cette intervention ne les corrige pas et aucune option de contournement de sécurité n'est utilisée. Leur traitement doit être inclus dans la migration et l'entretien des dépendances ; ne pas exposer le site en l'état sur cette seule validation unitaire.

Références : [support PHPUnit](https://phpunit.de/supported-versions.html), [configuration PHPUnit 12.5](https://docs.phpunit.de/en/12.5/configuration.html). Les audits techniques et le cahier des charges v1.1 restent les références du comportement métier attendu.
