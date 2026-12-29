# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# Application image of the Docker Compose profile (S-0923). One image serves
# the roles web, worker, scheduler, migrate, backup and restore (see
# entrypoint.sh). Build from the repository root:
#   docker build -f deploy/docker/Dockerfile -t projektrack:local .

# PHP with the extensions of infrastructure profiles 1.1. The upgrade takes in the
# fixes Alpine published after the base image was built (audit.yml scans for them).
FROM php:8.4-fpm-alpine@sha256:d17ceb771c11fd5d5afa8c5a520224a0dc21fa9ed86800e5d7d0b5dd53305a8f AS base

RUN set -eux; \
    apk upgrade --no-cache; \
    apk add --no-cache icu-libs icu-data-full libzip libpng libjpeg-turbo libwebp freetype libpq; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers \
        icu-dev libzip-dev libpng-dev libjpeg-turbo-dev libwebp-dev freetype-dev postgresql-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" intl bcmath zip gd exif opcache pdo_mysql pdo_pgsql pcntl; \
    pecl install redis-6.2.0; \
    docker-php-ext-enable redis; \
    apk del .build-deps; \
    rm -rf /tmp/pear ~/.pearrc; \
    php -m | grep -qi sodium; \
    php -m | grep -qix pcntl; \
    php -r '$f = new NumberFormatter("bs", NumberFormatter::DECIMAL); exit($f->format(1234.5) === "1.234,5" && Locale::getDisplayLanguage("de", "bs") === "njemački" ? 0 : 1);'

# Dependencies and assets. The asset build runs artisan (route types), so it
# needs PHP and Node in one stage; nothing of this stage but /app is kept.
FROM base AS build

COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer
COPY --from=node:24-alpine@sha256:deb5d6677935319519001805859a80efb24b45a7e9e291f574809f3b938eba6f /usr/local/bin/node /usr/local/bin/node
COPY --from=node:24-alpine@sha256:deb5d6677935319519001805859a80efb24b45a7e9e291f574809f3b938eba6f /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN apk add --no-cache libstdc++ libgcc \
    && ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm

WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund

COPY . .
# Set by the release workflow (S-0924); shown to administrators under About.
ARG PROJEKTRACK_VERSION=
# Community edition; VENDOR=1 is the image of the licensor's own instance.
ARG VENDOR=
# A throwaway key for the build only; the file is gone before the layer ends.
RUN if [ -n "${PROJEKTRACK_VERSION}" ]; then printf '%s\n' "${PROJEKTRACK_VERSION}" > VERSION; fi \
    && mkdir -p storage/app storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && if [ "${VENDOR}" != 1 ]; then rm -rf ee; fi \
    && rm -rf modules/*/tests ee/modules/*/tests \
    && composer dump-autoload --optimize --no-dev --no-interaction \
    && cp .env.example .env \
    && php artisan key:generate --no-interaction \
    && npm run build \
    && rm -f .env \
    && rm -rf node_modules storage/logs/* bootstrap/cache/strings

# Runtime: Nginx and PHP-FPM as www-data, code owned by root and read-only.
FROM base AS runtime

RUN set -eux; \
    apk add --no-cache nginx bash tini tar mariadb-client age; \
    rm -rf /etc/nginx/http.d /var/www/localhost; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY deploy/docker/php.ini "$PHP_INI_DIR/conf.d/zz-projektrack.ini"
COPY deploy/docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-projektrack.conf
COPY deploy/docker/nginx.conf /etc/nginx/nginx.conf
COPY --chmod=0755 deploy/docker/entrypoint.sh /usr/local/bin/projektrack-entrypoint
COPY --chmod=0755 deploy/docker/backup.sh /usr/local/bin/projektrack-backup
COPY --chmod=0755 deploy/docker/restore.sh /usr/local/bin/projektrack-restore
COPY --chmod=0755 deploy/docker/snapshot.sh /usr/local/bin/projektrack-snapshot

COPY --from=build /app /app

# The framework caches are written at start into a tmpfs over bootstrap/cache;
# the package manifests of the build are copied from cache.dist.
RUN set -eux; \
    mv /app/bootstrap/cache /app/bootstrap/cache.dist; \
    mkdir -m 0700 /app/bootstrap/cache; \
    chown www-data:www-data /app/bootstrap/cache; \
    rm -rf /app/storage; \
    mkdir -m 0750 /app/storage /backups; \
    mkdir -m 0700 /snapshot; \
    chown www-data:www-data /app/storage /backups /snapshot

WORKDIR /app
USER www-data
EXPOSE 8080
STOPSIGNAL SIGTERM

ENTRYPOINT ["/sbin/tini", "-g", "--", "projektrack-entrypoint"]
CMD ["web"]
