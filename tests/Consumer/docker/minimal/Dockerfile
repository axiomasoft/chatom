# Minimal PHP 8.5 runtime for the core-only packed consumer: the PHP modules Laravel itself requires and
# nothing a chatom module alone needs. No ext-curl, no ext-redis/predis, no pcntl/posix (testkit), no ffprobe.
# ext-fileinfo stays: laravel/framework requires it through league/flysystem -> league/mime-type-detection, and
# Composer may not be told to ignore a platform requirement. symfony/process is likewise a laravel/framework require.
# Built and removed by scripts/test-consumer-install.sh as chatom-consumer-php85-minimal.
FROM alpine:3.23

RUN apk add --no-cache \
        bash git unzip \
        php85 php85-phar php85-openssl php85-mbstring php85-tokenizer php85-ctype php85-session php85-fileinfo \
        php85-dom php85-xml php85-xmlwriter php85-simplexml php85-iconv php85-pdo php85-pdo_sqlite php85-sqlite3 php85-zip \
    && ln -sf /usr/bin/php85 /usr/bin/php \
    && if php -m | grep -qiE '^(curl|redis|pcntl|posix)$'; then echo 'unexpected optional PHP module' >&2; exit 1; fi

WORKDIR /work
