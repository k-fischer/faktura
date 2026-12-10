# Tooling image for composer, PHPUnit and php-cs-fixer.
# The host PHP lacks extensions (dom, xmlwriter, gd, sqlite) that the
# test suite and the e-invoice libraries need.
FROM php:8.2-cli
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev libpng-dev libpq-dev \
 && docker-php-ext-install intl zip gd bcmath pdo_pgsql pdo_mysql \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
