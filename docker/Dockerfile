FROM php:8.6-cli

# PHPUnit needs mbstring, which the PHP 8.6 image no longer builds in, and the tests intl.
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libicu-dev libonig-dev \
 && docker-php-ext-install -j"$(nproc)" intl mbstring \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
