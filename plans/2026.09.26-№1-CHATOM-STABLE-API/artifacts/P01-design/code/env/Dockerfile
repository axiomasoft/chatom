# P01 test image; P00 measurement image remains independent.
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libzip-dev libicu-dev libpq-dev \
    && docker-php-ext-install -j2 zip intl bcmath pdo_pgsql pdo_mysql \
    && rm -rf /var/lib/apt/lists/*
RUN pecl install pcov-1.0.12 && docker-php-ext-enable pcov
RUN echo 'memory_limit=2G' > /usr/local/etc/php/conf.d/zz-memory.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
