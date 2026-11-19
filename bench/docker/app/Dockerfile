FROM serversideup/php:8.4-fpm-nginx-bookworm@sha256:d866bdce5202d11540d6a410e266835d51146e64b6a7a13fa36a63ee47a24705
USER root
RUN install-php-extensions pdo_pgsql redis excimer pcntl
ENV PHP_OPCACHE_ENABLE=1 PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 PHP_FPM_PM_CONTROL=static PHP_FPM_PM_MAX_CHILDREN=32 \
    AUTORUN_ENABLED=false
RUN --mount=from=packman,target=/mnt/packman \
    mkdir -p /packman/packages && tar -C /mnt/packman --exclude=vendor --exclude=node_modules -cf - . | tar -C /packman/packages -xf -
COPY . /repo
RUN bash /repo/bench/docker/app/install.sh && chown -R www-data:www-data /var/www/html
USER www-data
