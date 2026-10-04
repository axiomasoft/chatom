# PLAN2.P00.1 measurement image: PHP 8.4 CLI + pcov (coverage) + composer 2.
# Build: docker build -t chatom-php84 plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P00/env
FROM php:8.4-cli

# git/unzip: composer dist extraction and VCS metadata; libzip/libicu: zip + intl extensions.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libzip-dev libicu-dev \
    && rm -rf /var/lib/apt/lists/*

# pdo_sqlite, sqlite3, mbstring and dom are compiled into the official image already.
RUN docker-php-ext-install zip intl bcmath

# pcov pinned (research/P00-design-rag.md E3); `php --ri pcov` must print "pcov support => Enabled".
RUN pecl install pcov-1.0.12 && docker-php-ext-enable pcov

RUN echo 'memory_limit=2G' > /usr/local/etc/php/conf.d/zz-memory.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
