# syntax=docker/dockerfile:1

# Image de production (RFL-21, docs/adr/0005-image-de-production.md).
# Contexte de build : la racine du dépôt.
#   docker build -f docker/prod/Dockerfile --target app -t rateflow-app:prod .
#   docker build -f docker/prod/Dockerfile --target web -t rateflow-web:prod .
# Aucun secret ici : DATABASE_URL, REDIS_URL, APP_SECRET et les clés JWT (JWT_SECRET_KEY,
# JWT_PUBLIC_KEY, JWT_PASSPHRASE, ADR 0018) sont fournis à l'exécution.

ARG PHP_VERSION=8.3
ARG NGINX_VERSION=1.27

########################################################################################
# Dépendances Composer (sans les paquets de dev)
########################################################################################
FROM composer:2 AS vendor

WORKDIR /app

# composer.json et composer.lock seuls : cette couche reste en cache tant qu'ils ne changent pas.
# L'image composer n'a pas ext-redis, présente dans l'image finale.
# L'autoloader est généré plus bas, une fois src/ copié (il ne trouverait pas les classes App\ ici).
COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-autoloader \
        --no-scripts \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --ignore-platform-req=ext-redis

COPY src/ src/
RUN composer dump-autoload --classmap-authoritative --no-dev --no-interaction

########################################################################################
# PHP-FPM
########################################################################################
FROM php:${PHP_VERSION}-fpm-alpine AS app

ARG UID=1000
ARG GID=1000

# Extensions de production uniquement ; les paquets de compilation sont retirés dans la même couche.
# Données ICU minimales (icu-data-en, locale « en » seule) : icu-data-full pèse 31 Mo et aucun code
# n'utilise encore de formatage localisé ; à ajouter le jour où il en faudra (ADR 0005).
RUN apk add --no-cache icu-libs icu-data-en libpq \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev postgresql-dev \
    && docker-php-ext-install -j"$(nproc)" intl pdo_pgsql opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del --no-network .build-deps \
    && rm -rf /tmp/pear ~/.pearrc

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && addgroup -g "${GID}" -S app \
    && adduser -u "${UID}" -G app -S -D -H -s /sbin/nologin app

COPY docker/prod/php.ini "$PHP_INI_DIR/conf.d/zz-prod.ini"
COPY docker/prod/php-fpm.conf /usr/local/etc/php-fpm.d/www.conf

ENV APP_ENV=prod \
    APP_DEBUG=0

WORKDIR /app

# Valeurs non sensibles chargées à la place des fichiers .env (exclus de l'image) ;
# les variables d'environnement réelles restent prioritaires.
COPY docker/prod/env.local.php .env.local.php
COPY composer.json ./
COPY bin/ bin/
COPY config/ config/
# Lues par doctrine:migrations:migrate, lancée en tâche ponctuelle avant chaque déploiement (ADR 0007)
COPY migrations/ migrations/
COPY public/ public/
COPY src/ src/
# Front (RFL-25) : gabarits Twig et assets AssetMapper, sans Node
COPY templates/ templates/
COPY assets/ assets/
COPY importmap.php ./
COPY --from=vendor /app/vendor/ vendor/

# Cache préchauffé et assets copiés au build ; le code reste à root, en lecture seule
# pour l'utilisateur d'exécution, qui ne peut écrire que dans var/.
# importmap:install télécharge les paquets JS/CSS de importmap.php (au build seulement) ;
# asset-map:compile les écrit, versionnés, dans public/assets/ : aucun CDN à l'exécution (RFL-25).
# Le warmup compile la configuration Doctrine (proxys ORM) qui exige DATABASE_URL : valeur
# factice limitée à cette commande (ni ENV ni ARG, absente de l'image). Aucune connexion
# n'est tentée, doctrine.dbal.server_version étant fixé (config/packages/doctrine.yaml).
RUN DATABASE_URL='postgresql://build:build@127.0.0.1:5432/build' bin/console cache:warmup \
    && bin/console assets:install public --no-interaction \
    && bin/console importmap:install \
    && bin/console asset-map:compile \
    && chown -R app:app var

USER app

EXPOSE 9000

########################################################################################
# nginx
########################################################################################
# Variante non-root de l'image officielle : déjà configurée pour tourner sous l'UID 101
# (pid et fichiers temporaires dans /tmp, conf.d inscriptible pour les gabarits).
FROM nginxinc/nginx-unprivileged:${NGINX_VERSION}-alpine AS web

# Adresse de PHP-FPM : 127.0.0.1 quand app et web partagent une tâche Fargate.
ENV PHP_FPM_UPSTREAM=127.0.0.1:9000

# Le gabarit est rendu par envsubst au démarrage (seules les variables définies sont remplacées).
RUN rm -f /etc/nginx/conf.d/default.conf
COPY docker/prod/nginx.conf.template /etc/nginx/templates/default.conf.template
COPY --from=app /app/public/ /app/public/

EXPOSE 8080
