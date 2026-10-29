# Test image; the bench measurement image is independent.
ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libzip-dev libicu-dev libpq-dev libpng-dev libjpeg62-turbo-dev \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install -j2 zip intl bcmath pdo_pgsql pdo_mysql gd \
    && rm -rf /var/lib/apt/lists/*
RUN pecl install pcov-1.0.12 && docker-php-ext-enable pcov
RUN echo 'pcov.enabled=0' > /usr/local/etc/php/conf.d/zz-pcov.ini
RUN echo 'memory_limit=2G' > /usr/local/etc/php/conf.d/zz-memory.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# python3, jq and rsync: used by scripts/ci-gate.sh, scripts/release/{verify-qualified,ci-receipt}.sh and scripts/consumer-archive.sh (run by the arch tests), as on CI runners.
RUN apt-get update \
    && apt-get install -y --no-install-recommends python3 jq rsync \
    && rm -rf /var/lib/apt/lists/*
RUN docker-php-ext-install -j2 pcntl
# The ownership guards of the PHP arch suite run scripts/js-ownership.mjs (dependency-free), as in the CI test jobs.
COPY --from=node:24-bookworm-slim /usr/local/bin/node /usr/local/bin/node

# Full qualification also executes npm publication controls and real media probes.
COPY --from=node:24-bookworm-slim /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg locales \
    && sed -i 's/^# en_US.UTF-8 UTF-8/en_US.UTF-8 UTF-8/' /etc/locale.gen \
    && locale-gen en_US.UTF-8 \
    && apt-get clean
