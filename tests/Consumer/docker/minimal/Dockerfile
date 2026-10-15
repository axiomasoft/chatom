# Minimal PHP 8.4 runtime for the core-only packed consumer (O3.5, G1): the PHP modules Laravel itself requires and
# nothing a chatom module alone needs. No ext-curl, no ext-redis/predis, no pcntl/posix (testkit), no ffprobe.
# ext-fileinfo stays: laravel/framework requires it through league/flysystem -> league/mime-type-detection, and
# Composer may not be told to ignore a platform requirement. symfony/process is likewise a laravel/framework require.
# Built and removed by scripts/test-consumer-install.sh as chatom-consumer-php84-minimal.
FROM alpine:3.22

RUN apk add --no-cache \
        bash git unzip \
        php84 php84-phar php84-openssl php84-mbstring php84-tokenizer php84-ctype php84-session php84-fileinfo \
        php84-dom php84-xml php84-xmlwriter php84-simplexml php84-iconv php84-pdo php84-pdo_sqlite php84-sqlite3 php84-zip \
    && ln -sf /usr/bin/php84 /usr/bin/php \
    && if php -m | grep -qiE '^(curl|redis|pcntl|posix)$'; then echo 'unexpected optional PHP module' >&2; exit 1; fi

WORKDIR /work
