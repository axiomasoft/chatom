# pplx-02 — perplexity search, 2026-09-26

**Query:** Install pcov extension in official Docker image php:8.4-cli via pecl (docker-php-ext-enable pcov) — current pcov version supporting PHP 8.4 and 8.5, 2026

**Answer (verbatim):**

PCOV 1.0.12 is the current stable PECL release; its release notes explicitly add PHP 8.4 compatibility, and package builds list it for PHP 8.5 as well. For the official php:8.4-cli image, install and enable it with PECL as below.
```
FROM php:8.4-cli RUN pecl install pcov-1.0.12 \ && docker-php-ext-enable pcov
```

## Verify the install

```
docker build -t php-pcov . docker run --rm php-pcov php --ri pcov
```
The PHP Docker image documentation uses this pecl install … && docker-php-ext-enable … pattern for PECL extensions.

## PHP 8.5 note

PCOV 1.0.12 is listed for PHP 8.5 by the PHP Windows builds and Remi’s extension status; however, PECL’s 1.0.12 release notes specifically call out PHP 8.4 compatibility, not a separate 8.5 compatibility change. So PHP 8.5 support is evidenced by builds, but if you need an authoritative guarantee for your exact Linux architecture and image, test the build in CI.
For a coverage-only test container, you can also set pcov.directory to your application source path to limit collection. PCOV should not be enabled alongside Xdebug for coverage collection.

**Sources:**
1. [hub.docker](https://hub.docker.com/_/php)
2. [github](https://github.com/krakjoe/pcov)
