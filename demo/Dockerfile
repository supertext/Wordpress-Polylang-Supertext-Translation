# WordPress + Polylang demo site with the Supertext for Polylang plugin.
# Build context is the REPOSITORY ROOT (Railway: Dockerfile path `demo/Dockerfile`), so
# the image always runs the plugin as committed:
#
#   docker build -f demo/Dockerfile -t wordpress-supertext-demo .
#
# Runtime variables: DATABASE_URL (or MYSQL* parts), DEMO_ADMIN_*, DEMO_EDITOR_*,
# SUPERTEXT_API_KEY, SUPERTEXT_ACCOUNT_EMAIL, SUPERTEXT_ENVIRONMENT, POLYLANG_PRO_ZIP_URL
# and POLYLANG_PRO_ZIP_TOKEN (optional), DEMO_SKIP_PLUGIN (install movie) — see docs/DEVELOPER.md → Demo site.

FROM php:8.6-apache@sha256:2d32fba858407e43fb6693f2c90054dede2f4277c74380910c4482f4091491ac

# OPcache is built into PHP since 8.5: no extension to install (php.ini still configures it).
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev unzip curl less mariadb-client \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j"$(nproc)" intl zip gd mysqli pdo_mysql exif \
    && (a2dismod -f mpm_event mpm_worker || true) && a2enmod mpm_prefork rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# WP-CLI drives the whole setup (install, users, plugins, content).
RUN curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar \
    && chmod +x /usr/local/bin/wp

WORKDIR /var/www/html
COPY demo/docker/php.ini /usr/local/etc/php/conf.d/wordpress-demo.ini

# WordPress core and free Polylang, fixed at build time. Polylang Pro (paid) is fetched at
# start only when POLYLANG_PRO_ZIP_URL is set.
ARG WP_VERSION=latest
RUN wp core download --allow-root --version="$WP_VERSION" --locale=en_US \
    && curl -fsSL -o /tmp/polylang.zip https://downloads.wordpress.org/plugin/polylang.latest-stable.zip \
    && unzip -q /tmp/polylang.zip -d wp-content/plugins \
    && rm /tmp/polylang.zip

# The plugin from this repository (without tests, docs and deploy scripts).
COPY supertext-polylang.php LICENSE README.md wp-content/plugins/supertext-polylang/
COPY includes wp-content/plugins/supertext-polylang/includes
COPY languages wp-content/plugins/supertext-polylang/languages
COPY assets wp-content/plugins/supertext-polylang/assets

COPY demo/docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY demo/docker/wp-config-extra.php /usr/local/share/wordpress-demo/wp-config-extra.php
COPY demo/docker/setup.php /usr/local/share/wordpress-demo/setup.php
COPY demo/docker/setup-mt.php /usr/local/share/wordpress-demo/setup-mt.php
COPY demo/docker/entrypoint.sh /usr/local/bin/demo-entrypoint
# Only $PORT (apache.conf): the default "Listen 80" would clash when several demos share
# a host network.
# Railway's health check: a static file (WordPress would redirect / to the public URL).
RUN echo ok > /var/www/html/healthz \
    && : > /etc/apache2/ports.conf \
    && chmod +x /usr/local/bin/demo-entrypoint \
    && chown -R www-data:www-data /var/www/html

ENV PORT=8080
EXPOSE 8080
# nosemgrep: missing-user -- demo image: Apache starts as root to bind the port and runs PHP as www-data
CMD ["demo-entrypoint"]
