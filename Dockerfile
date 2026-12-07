# syntax=docker/dockerfile:1
#
# EasyCo image (DOCKER-1, deploy-docker.md). ONE image for app (php-fpm), queue and scheduler; a second, tiny target `web` (nginx + public/) and a `varnish` target (the VCL baked in).
# Nothing here is specific to one site: everything site-specific arrives through environment variables.

ARG PHP_VERSION=8.3
ARG NODE_VERSION=22

# ---- 1. composer vendor (no dev packages, no scripts) ---------------------------------------------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
# The EasyCo domain packages are path repositories (packages/EasyCo/*): copy them BEFORE install. MIRROR = real copies, not symlinks,
# so vendor/ stays valid wherever it is copied to.
ENV COMPOSER_MIRROR_PATH_REPOS=1
COPY composer.json composer.lock ./
COPY packages ./packages
# The composer image has no intl / gd etc.; the final image has them, so the platform check is skipped here only.
RUN composer install --no-dev --prefer-dist --optimize-autoloader --no-scripts --no-interaction --ignore-platform-reqs

# Optional modules (MOD-5 / MOD-5.2, deploy-docker.md «Installing a module»). EASYCO_MODULES is a JSON list of packages and repositories (NOT a secret: no credentials in it);
# unset or empty = this step does nothing and the image is the same as without it.
# The repository access (a COMPOSER_AUTH json) reaches this one RUN in one of two ways, chosen only by which variable the owner sets:
#   A (preferred) a BuildKit secret `composer_auth` (docker-compose.yml: `secrets: [composer_auth]` on every service that builds): mounted for this RUN only, in no layer.
#   B (fallback)  the build arg EASYCO_MODULES_AUTH, declared in THIS stage only: it is in this stage's build cache and history, never in the final images
#                 (app, web, varnish only COPY from this stage). Used only when no non-empty secret file exists.
# RULES (tests/Feature/Modules/DockerModuleBuildTest.php): the Dockerfile NEVER declares `ARG COMPOSER_AUTH` or `ENV COMPOSER_AUTH` (a platform that injects it as a build
# arg then has it unused and in no layer), and EASYCO_MODULES_AUTH is never an ENV and never declared outside this stage. The value is never echoed.
ARG EASYCO_MODULES=
ARG EASYCO_MODULES_AUTH=
COPY scripts/install-modules.php scripts/install-modules.php
# The token may be given as a BARE GitHub token ([A-Za-z0-9_] only; the shell builds {"github-oauth":{"github.com":"<token>"}} itself, so a platform that mangles
# JSON quotes cannot break it) or as a JSON object (starts with `{`, used as is). Anything else: exit 3, a message that never contains the value.
# Exit codes of the installer: scripts/install-modules.php (header) and deploy-docker.md.
RUN --mount=type=secret,id=composer_auth,required=false \
    set -eu; \
    if [ -n "${EASYCO_MODULES}" ]; then \
        AUTH=""; \
        if [ -s /run/secrets/composer_auth ]; then AUTH="$(cat /run/secrets/composer_auth)"; \
        elif [ -n "${EASYCO_MODULES_AUTH}" ]; then AUTH="${EASYCO_MODULES_AUTH}"; fi; \
        T="$(printf '%s' "$AUTH" | tr -d ' \r\n')"; \
        if [ -z "$T" ]; then :; \
        elif [ "${T%"${T#?}"}" = "{" ]; then COMPOSER_AUTH="$AUTH"; export COMPOSER_AUTH; \
        elif printf '%s' "$T" | grep -q '[^A-Za-z0-9_]'; then echo "the module token is neither a bare token (letters, digits, underscore) nor a JSON object; the value is not shown" >&2; exit 3; \
        else COMPOSER_AUTH='{"github-oauth":{"github.com":"'"$T"'"}}'; export COMPOSER_AUTH; fi; \
        php scripts/install-modules.php -- --no-dev --optimize-autoloader --ignore-platform-reqs; \
        rm -f composer.modules.json composer.modules.lock; \
    fi

# ---- 2. front-end build (Vite -> public/build) ------------------------------------------------------------------------------------
FROM node:${NODE_VERSION}-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
# vite.config.js, resources/ and scripts/ (the `prebuild` font copy). vendor/ too: a stylesheet may import from a package.
COPY vite.config.js ./
COPY resources ./resources
COPY scripts ./scripts
COPY public ./public
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

# ---- 3. the application image (php-fpm) -----------------------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-bookworm AS app

# Runtime libraries stay; build headers are removed again. GD WITH WebP: the media pipeline writes WebP variants
# (LaravelMediaImageProcessor -> toWebp(); Illuminate\Image default driver is `gd`).
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libicu72 libzip4 libpng16-16 libjpeg62-turbo libwebp7 libfreetype6 libfcgi-bin gettext-base util-linux; \
    apt-get install -y --no-install-recommends \
        $PHPIZE_DEPS libicu-dev libzip-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql intl bcmath zip exif opcache pcntl gd; \
    pecl install redis; \
    docker-php-ext-enable redis; \
    apt-get purge -y --auto-remove $PHPIZE_DEPS libicu-dev libzip-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-easyco.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini
# The pool is a TEMPLATE: the entrypoint fills in the sizes from the environment (envsubst) when the container starts.
COPY docker/php/www.conf.template /usr/local/etc/php-fpm.d/www.conf.template
RUN rm -f /usr/local/etc/php-fpm.d/www.conf /usr/local/etc/php-fpm.d/www.conf.default

WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /app/vendor ./vendor
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY --chmod=755 docker/install.sh /usr/local/bin/easyco-install

# Package discovery + the Filament / Livewire assets that composer's scripts would publish (public/css/filament and public/js/filament are
# not in git). Throwaway settings, so that nothing connects to a database or needs a real key at build time.
RUN set -eux; \
    mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; \
    export APP_ENV=production APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
           DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync; \
    php artisan package:discover --ansi; \
    php artisan filament:upgrade; \
    php artisan vendor:publish --tag=laravel-assets --ansi --force; \
    ln -sfn /var/www/html/storage/app/public public/storage; \
    rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php; \
    chown -R www-data:www-data storage bootstrap/cache public

ENV APP_ENV=production APP_DEBUG=false
EXPOSE 9000
HEALTHCHECK --interval=15s --timeout=5s --start-period=60s --retries=5 \
    CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong
# The entrypoint execs php-fpm (PID 1). queue / scheduler override the command in docker-compose.yml.
CMD ["/usr/local/bin/entrypoint.sh"]

# ---- 4. web: nginx with public/ baked in ---------------------------------------------------------------------------------------
FROM nginx:1.27-alpine AS web
ENV NGINX_CLIENT_MAX_BODY_SIZE=128m
COPY docker/nginx/default.conf.template /etc/nginx/templates/default.conf.template
COPY --from=app /var/www/html/public /var/www/html/public
# public/storage -> storage/app/public: the `storage` volume is mounted at /var/www/html/storage by docker-compose.yml.
RUN rm -rf /var/www/html/public/storage && ln -sfn /var/www/html/storage/app/public /var/www/html/public/storage

# ---- 5. varnish: the VCL baked in (no bind mount) ------------------------------------------------------------------------------
# P8c-1: default.vcl (the backend) + rules.vcl.tpl (the rules). The entrypoint RENDERS the rules at container start (the limits come from VARNISH_LIMIT_* variables, render-vcl.sh checks
# them) and then starts varnish through the official image's own entrypoint. /etc/varnish is made writable for the `varnish` user only so that the rendering can write rules.vcl.
# The official image ships the vmods the rules import (std, var, xkey, vsthrottle): the CI job `varnish` checks that on every run.
FROM varnish:7.6 AS varnish
USER root
COPY docker/varnish/default.vcl docker/varnish/rules.vcl.tpl /etc/varnish/
COPY docker/varnish/render-vcl.sh /usr/local/bin/easyco-render-vcl
COPY docker/varnish/entrypoint.sh /usr/local/bin/easyco-varnish-entrypoint
RUN chmod 0755 /usr/local/bin/easyco-render-vcl /usr/local/bin/easyco-varnish-entrypoint && chown varnish:varnish /etc/varnish /etc/varnish/default.vcl /etc/varnish/rules.vcl.tpl
USER varnish
ENV VARNISH_SIZE=512m
ENTRYPOINT ["/usr/local/bin/easyco-varnish-entrypoint"]
