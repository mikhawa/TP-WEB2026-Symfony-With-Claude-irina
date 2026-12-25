# Stack Docker de développement

Source de vérité : `compose.yaml` (projet `ecommerce-sandbox-irina`) et le dossier `docker/`. Ce document décrit l'état de ces fichiers ; en cas d'écart, les fichiers font foi.

## Services

| Service | Image / build | Rôle | Port hôte |
|---|---|---|---|
| `nginx` | `nginx:1.27-alpine` | Sert `public/` et transmet le PHP à `php:9000` (FastCGI). Sert aussi `public/uploads/products/` directement. | `NGINX_PORT` (défaut `8000`) |
| `php` | `docker/php/Dockerfile`, cible `dev` (`php:8.5-fpm`) | PHP-FPM et CLI : Composer, Symfony Console, PHPUnit. Extensions `intl`, `pdo_mysql`, `zip`, `gd`, `opcache`. | aucun |
| `worker` | même build que `php` (image `ecommerce-sandbox-irina-php`) | Consommateur Messenger : `php bin/console messenger:consume async -vv --time-limit=3600 --memory-limit=256M`. Redémarre automatiquement (`restart: unless-stopped`). | aucun |
| `database` | `mariadb:11.4` | Base applicative `app` (défaut) et base de test `app_test`. Healthcheck `healthcheck.sh`. | aucun (non publié) |
| `phpmyadmin` | `phpmyadmin:5` | Interface web de la base (`PMA_HOST=database`). | `PHPMYADMIN_PORT` (défaut `8081`) |
| `mailer` | `axllent/mailpit:v1.34.1` (version épinglée) | Capture des e-mails. Interface web ; SMTP `mailer:1025` uniquement sur le réseau Docker. | `MAILPIT_PORT` (défaut `8025`) |

Accès depuis l'hôte : site `http://localhost:8000`, phpMyAdmin `http://localhost:8081` sur ce poste, Mailpit `http://localhost:8025`.

Les ports publiés (nginx, phpMyAdmin, Mailpit) sont liés à `127.0.0.1` : ils ne sont pas joignables depuis le réseau local. Si le port de la base était publié un jour, il devrait l'être aussi sur `127.0.0.1`.

Le port 8080 est occupé par un Apache local sur le poste de dev : phpMyAdmin publie donc **8081 par défaut** (`${PHPMYADMIN_PORT:-8081}` dans `compose.yaml`). Les ports se surchargent par variable d'environnement. Attention : Compose lit `.env` automatiquement, mais **pas** `.env.local` ; ce dernier ne sert que s'il est passé explicitement :

```bash
PHPMYADMIN_PORT=8090 docker compose up -d
# ou
docker compose --env-file .env.local up -d
```

Connexions de l'application (définies dans `compose.yaml`) :

- `DATABASE_URL` : `mysql://app:…@database:3306/app?serverVersion=11.4.0-MariaDB&charset=utf8mb4` (identifiants `DB_USER`, `DB_PASSWORD`, `DB_NAME` ; valeurs par défaut de dev, à surcharger hors dépôt) ;
- `MAILER_DSN` : `smtp://mailer:1025`.

Le service `php` ne publie aucun port : nginx le joint par `php:9000`.

## Volumes et fichiers montés

- `database_data` (volume nommé) : données MariaDB (`/var/lib/mysql`). Persiste entre les redémarrages.
- `./` monté dans `php`, `worker` et `/var/www/html` de `nginx` (en lecture seule) : le code source est monté, pas copié.
- `docker/database/init/` monté dans `/docker-entrypoint-initdb.d` (lecture seule).
- `docker/nginx/default.conf` et `docker/nginx/security-headers.conf` : configuration nginx.
- `docker/php/Dockerfile` : image PHP (UID/GID de l'hôte via `HOST_UID` / `HOST_GID`, défaut 1000) ; `docker/php/php.ini` : configuration PHP de dev (`display_errors`, OPcache en revalidation à chaque requête).

## Démarrage et arrêt

```bash
docker compose up -d --build     # construit les images et démarre les services
docker compose ps                # état : database « healthy », autres « running »
docker compose logs -f worker    # suivre le consommateur Messenger
docker compose down              # arrête et supprime les conteneurs, conserve le volume database_data
docker compose down -v           # ATTENTION : supprime aussi le volume de la base (données perdues)
```

## Exécuter les commandes

Toutes les commandes PHP (Symfony Console, Composer, PHPUnit) s'exécutent dans le conteneur `php`. Ne pas utiliser `symfony serve`.

```bash
docker compose exec php bin/console cache:clear
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec php bin/console lint:container
docker compose exec php bin/console lint:twig templates/
docker compose exec php bin/console lint:yaml config/
docker compose exec php bin/console workflow:dump order_process
docker compose exec php bin/phpunit
docker compose exec php composer require <paquet>
```

Depuis Claude Code sous Windows (Git Bash), passer par WSL, sans mettre la commande dans une variable shell (cf. `CLAUDE.md` §1) :

```bash
MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-22.04 --cd /home/webdev/TP-WEB2026-Symfony-With-Claude -- docker compose exec -T php bin/console lint:container
```

Le projet doit rester dans le système de fichiers Linux (`/home/...`), pas dans `/mnt/c/...`.

## Service `worker` : redémarrer après toute modification du code

Le code est monté dans le conteneur, mais le processus `messenger:consume` charge les classes au démarrage. Après toute modification d'un code consommé (handlers, abonnés, services utilisés par les e-mails, templates d'e-mail), il faut **redémarrer le worker** :

```bash
docker compose restart worker
```

Sans ce redémarrage, le worker continue d'exécuter l'ancien code.

Messages en échec (transport `failed`, configuré dans `config/packages/messenger.yaml`) :

```bash
docker compose exec php bin/console messenger:failed:show
```

## Base de test `app_test`

L'environnement `test` (`.env.test`, `when@test` de `config/packages/doctrine.yaml`) utilise la base `app_test` (suffixe `_test`, et `_test<N>` pour ParaTest). Le script `docker/database/init/10-test-database.sh` la crée et accorde les droits à l'utilisateur applicatif sur le motif `app\_test%` uniquement.

Ce script est exécuté **une seule fois**, par l'entrypoint MariaDB, à l'initialisation d'un volume neuf. Sur un volume existant, il ne s'exécute pas : lancer alors la commande ponctuelle (utilisateur root du conteneur) :

```bash
docker compose exec -T database bash /docker-entrypoint-initdb.d/10-test-database.sh
```

Point ouvert : ce script n'a pas été testé sur un volume MariaDB neuf (les fiches `documentation-dev/` ne rapportent que l'exécution sur volume existant).

## Fixtures (données de démo)

```bash
docker compose exec php php bin/console doctrine:fixtures:load --no-interaction
```

La commande **vide la base de dev** avant de recharger les données (`src/Story/AppStory.php`). Ne jamais la lancer en préproduction ni en production. Les comptes de démo sont listés dans le `README.md`.

## Mailpit

Les e-mails sont envoyés par `MAILER_DSN=smtp://mailer:1025` et s'affichent sur `http://localhost:8025`. Les e-mails passent par la file `async` : ils n'arrivent dans Mailpit que si le service `worker` tourne et a été redémarré après la dernière modification du code.

## Dépannage courant

- **Port déjà utilisé** (8080, 8000, 8025) : changer la variable correspondante (`PHPMYADMIN_PORT=8081`, etc.) et relancer `docker compose up -d`.
- **`database` non `healthy`** : attendre le `start_period` (20 s) puis consulter `docker compose logs database`.
- **E-mails absents de Mailpit** : vérifier `docker compose ps worker`, puis `docker compose restart worker`.
- **Comportement inattendu après modification de code** : `docker compose exec php bin/console cache:clear` ; redémarrer `worker` si le code est consommé par Messenger.
- **Base de test introuvable** : appliquer la commande ponctuelle de la section « Base de test `app_test` ».
- **Base applicative accessible sans publier le port MariaDB** : via phpMyAdmin, ou `docker compose exec database mariadb -u app -p` (le mot de passe est `DB_PASSWORD`).

## Dockerfile multi-étapes et contexte de build (étape 13)

`docker/php/Dockerfile` contient plusieurs cibles ; le **contexte de build est la racine du dépôt** (filtré par `.dockerignore` : ni `.git`, ni `vendor`, ni `.env.local*`, ni `var/`, ni uploads).

| Cible | Usage | Contenu |
|---|---|---|
| `dev` | `compose.yaml` (`php`, `worker`) | PHP 8.5 FPM + extensions, Composer, git, utilisateur aligné sur l'hôte. Le code est monté, pas copié : comportement inchangé. |
| `build` | étape intermédiaire | `composer install --no-dev --optimize-autoloader --classmap-authoritative --no-scripts`, `composer dump-env prod --empty` (après suppression des `.env*` : aucune valeur compilée), `importmap:install`, `asset-map:compile`, `assets:install`, `cache:warmup`. |
| `prod` | `compose.prod.yaml` (`php`, `worker`) | Code et cache embarqués, `docker/php/php.prod.ini`, ni Composer ni git, utilisateur `www-data`. |
| `nginx-dokploy` | `compose.dokploy.yaml` (`nginx`) | `nginx-prod` avec les plages privées comme proxies de confiance (voir `dokploy-preprod.md`). |
| `nginx-prod` | `compose.prod.yaml` (`nginx`) | nginx qui embarque `public/` (assets compilés) et `docker/nginx/prod/default.conf.template`. |

Versions épinglées : `mlocati/php-extension-installer:2.13.4`, `axllent/mailpit:v1.34.1`, `nginx:1.27-alpine`, `mariadb:11.4`. Le nginx de dev porte aussi `server_tokens off`.

```bash
docker build -f docker/php/Dockerfile --target prod -t ecommerce-preprod-php .
```

`compose.prod.yaml` (préproduction, autonome) est décrit dans `docs/devops/vps-preprod.md`.

## Intégration continue (GitHub Actions)

Description complète, reproduction en local et lecture d'un échec : [github-actions.md](github-actions.md).

Fichier : `.github/workflows/ci.yml`, déclenché sur chaque `push` et `pull_request`. Les actions sont épinglées par SHA de commit.

- Job `tests` : `shivammathur/setup-php` (PHP 8.5, extensions `intl`, `pdo_mysql`, `gd`, `zip`, `opcache`...), service MariaDB 11.4, cache Composer, puis `composer validate --strict --no-check-publish`, `composer install`, `lint:container`, `lint:twig templates/`, `lint:yaml config/ translations/`, contrôle des traductions (étape 14, voir ci-dessous), création de la base `app_test` (suffixe `_test` ajouté par Doctrine en env `test`), `doctrine:migrations:migrate`, `doctrine:schema:validate`, `cache:warmup` (env test, requis par PHPStan : `containerXmlPath`), `vendor/bin/phpstan analyse`, `bin/phpunit`. `DATABASE_URL` est fournie en variable d'environnement du job (identifiants jetables de la base éphémère).
- Job `image-prod` : `docker build --target prod` et `--target nginx-prod`, `lint:container` en `APP_ENV=prod` dans l'image (vérifie que le build `--no-dev` compile), contrôle de l'absence de Composer/git/dépendances de dev et de l'utilisateur non root, `nginx -t` sur le gabarit rendu.

La CI ne déploie rien.

### Contrôle des traductions (étape 14, ADR 0008 §8 ; `ro` ajouté à l'étape 16, ADR 0010)

Étape « Contrôle des traductions », juste après les lint :
- `lint:translations` : syntaxe des catalogues (ICU comprise), toutes langues.
- `debug:translation <en|nl|ro> --domain=<messages|validators|emails> --only-missing`, pour chaque langue (boucle `for locale in en nl ro` dans `.github/workflows/ci.yml`) et chaque domaine du projet. La commande sort en **code 65** si un message utilisé dans le code ou les gabarits n'existe dans aucun catalogue (fautes de frappe, clé oubliée) ; l'étape échoue alors. Le repli sur le français (`fallbacks: [fr]`) fait qu'une clé absente seulement en `en`, `nl` ou `ro` n'est **pas** signalée : ce cas est couvert par le test PHPUnit `tests/Unit/Traductions/PariteCataloguesTest.php` (mêmes clés, aucune valeur vide, mêmes paramètres ICU / `{{ param }}` en fr, en, nl et ro), complété par `EnumsTraduisiblesTest` (clés dynamiques des enums) et `LanguesDeclareesTest` (`AppLocale` = `framework.enabled_locales` = `app.locales`).
- La commande est **limitée aux domaines du projet** : sans `--domain`, elle remonte 8 messages du domaine `_undefined` (`download`, `paginator.*`) issus des gabarits d'EasyAdmin (pagination du back-office), traduits par le bundle lui-même (`EasyAdminBundle`) et affichés en français. Ils ne sont pas à traduire dans `translations/`.
- Reproduire en local : `docker compose exec php php bin/console debug:translation en --domain=validators --only-missing; echo $?`. Ne jamais lancer `translation:extract --force` sur les fichiers maintenus à la main.
