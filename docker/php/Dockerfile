# Image PHP multi-étapes. Aucun Node.js : le front passe par AssetMapper.
# Contexte de build : racine du dépôt (voir .dockerignore).
#   - cible `dev`        : CLI + FPM, code monté en volume (compose.yaml)
#   - cible `prod`       : code et dépendances embarqués, sans Composer ni git (compose.prod.yaml)
#   - cible `nginx-prod` : nginx qui embarque public/ (assets compilés) issu de l'étape `build`
#   - cible `nginx-dokploy` : nginx-prod + plages privées de confiance (compose.dokploy.yaml)

# ---------------------------------------------------------------------------
# Base commune : PHP 8.5 FPM + extensions
# ---------------------------------------------------------------------------
FROM php:8.5-fpm AS base

# Installeur d'extensions PHP (gère dépendances système et nettoyage). Version épinglée.
COPY --from=ghcr.io/mlocati/php-extension-installer:2.13.4 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions intl pdo_mysql zip gd opcache

# ---------------------------------------------------------------------------
# Dev : outils Composer/git, utilisateur aligné sur l'hôte
# ---------------------------------------------------------------------------
FROM base AS dev

# UID/GID de l'utilisateur de l'hôte (WSL : 1000) pour que les fichiers créés appartiennent à l'hôte.
ARG UID=1000
ARG GID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Configuration PHP de dev
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-dev.ini

RUN (getent group ${GID} >/dev/null || groupadd -g ${GID} app) \
    && useradd -u ${UID} -g ${GID} -m -s /bin/bash app

ENV COMPOSER_HOME=/home/app/.composer
WORKDIR /var/www/html
USER app

EXPOSE 9000

# ---------------------------------------------------------------------------
# Build : dépendances de production, assets compilés, cache chauffé
# ---------------------------------------------------------------------------
FROM base AS build

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1
WORKDIR /var/www/html

# 1. Dépendances seules (couche mise en cache tant que composer.lock ne change pas)
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

# 2. Code, puis autoloader optimisé (classmap-authoritative : aucun accès disque pour l'autoload)
COPY . .
# Aucune valeur d'un fichier .env ne doit finir dans l'image (Dokploy écrit ses secrets dans un .env à la
# racine du contexte de build) : on supprime les .env*, puis `dump-env --empty` écrit un .env.local.php
# qui ne contient que APP_ENV=prod, sans rien lire. Toute la configuration vient donc de l'environnement
# d'exécution des conteneurs (voir x-php-environment dans les fichiers compose).
RUN composer install --no-dev --optimize-autoloader --classmap-authoritative --no-scripts --prefer-dist \
    && rm -f .env .env.local .env.*.local .env.local.php \
    && composer dump-env prod --empty

# 3. Assets (AssetMapper, sans Node.js) puis cache de production.
# Les variables passées en ligne ne servent qu'à ce que le noyau démarre pendant le chauffage du
# cache : ce sont des valeurs factices, non conservées dans l'image (les vraies viennent de
# l'environnement d'exécution, qui l'emporte toujours sur .env.local.php).
RUN export APP_ENV=prod APP_DEBUG=0 \
        APP_SECRET=build-only-not-a-secret \
        DATABASE_URL='mysql://build:build@127.0.0.1:3306/build?serverVersion=11.4.0-MariaDB&charset=utf8mb4' \
        MAILER_DSN='null://null' \
        MESSENGER_TRANSPORT_DSN='doctrine://default?auto_setup=0' \
        APP_SHARE_DIR=var/share \
        TRUSTED_HOSTS='^build\.invalid$' \
        TRUSTED_PROXIES=127.0.0.1 \
        DEFAULT_URI='https://build.invalid' \
        SHOP_EMAIL='build@build.invalid' \
    && php bin/console importmap:install --no-interaction \
    && php bin/console asset-map:compile --no-interaction \
    && php bin/console assets:install public --no-interaction \
    && php bin/console cache:warmup --no-interaction \
    && mkdir -p var/share var/log public/uploads/products public/media/cache

# ---------------------------------------------------------------------------
# Prod : image d'exécution (sans Composer, sans git, utilisateur non root)
# ---------------------------------------------------------------------------
FROM base AS prod

COPY docker/php/php.prod.ini /usr/local/etc/php/conf.d/zz-prod.ini

WORKDIR /var/www/html
# --chown : le code reste lisible mais l'application n'a besoin d'écrire que dans var/ et les volumes.
COPY --from=build --chown=www-data:www-data /var/www/html/ ./
# Les dossiers montés en volumes nommés héritent de ces droits à la première création du volume.
RUN chown -R www-data:www-data var public/uploads public/media

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APP_SHARE_DIR=var/share

USER www-data
EXPOSE 9000

HEALTHCHECK --interval=15s --timeout=5s --start-period=20s --retries=5 \
    CMD php -r '$s = @fsockopen("127.0.0.1", 9000, $e, $m, 2); exit($s ? 0 : 1);'

# ---------------------------------------------------------------------------
# Nginx de production : embarque public/ (assets compilés, bundles) issu de `build`
# ---------------------------------------------------------------------------
FROM nginx:1.28-alpine AS nginx-prod

COPY --from=build /var/www/html/public /var/www/html/public
# uploads et miniatures arrivent par volumes nommés (peuplés par le conteneur php, voir compose.prod.yaml)
# Dossiers propriétés de www-data (uid 33, comme dans l'image php) : le premier conteneur à monter un volume
# nommé vide en copie le contenu et les droits ; sans cela php ne pourrait pas écrire dedans.
RUN rm -rf /var/www/html/public/uploads/products/* /var/www/html/public/media/cache/* \
    && mkdir -p /var/www/html/public/uploads/products /var/www/html/public/media/cache \
    && chown -R 33:33 /var/www/html/public/uploads /var/www/html/public/media

COPY docker/nginx/security-headers.conf /etc/nginx/snippets/security-headers.conf
COPY docker/nginx/prod/hsts.conf /etc/nginx/snippets/hsts.conf
# Adresses des reverse proxies de confiance (set_real_ip_from) : passerelle du réseau fixe de compose.prod.yaml
COPY docker/nginx/prod/real-ip.conf /etc/nginx/snippets/real-ip.conf
# Gabarit : l'entrypoint officiel y substitue ${SERVER_NAME} (envsubst) et écrit conf.d/default.conf
COPY docker/nginx/prod/default.conf.template /etc/nginx/templates/default.conf.template

# PHP_UPSTREAM : nom DNS du service php-fpm (`php` par défaut ; compose.dokploy.yaml le remplace par un
# alias réseau unique, car dokploy-network peut héberger d'autres projets).
ENV PHP_UPSTREAM=php \
    NGINX_ENVSUBST_FILTER=^(SERVER_NAME|PHP_UPSTREAM)$

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=5 \
    CMD wget -q -O /dev/null http://127.0.0.1/healthz || exit 1

# ---------------------------------------------------------------------------
# Nginx Dokploy : identique, mais le reverse proxy (Traefik) a une adresse inconnue d'avance sur un
# réseau Docker partagé ; on accepte donc les plages privées (compose.dokploy.yaml)
# ---------------------------------------------------------------------------
FROM nginx-prod AS nginx-dokploy

COPY docker/nginx/prod/real-ip-private.conf /etc/nginx/snippets/real-ip.conf
