# pplx-06 — PHP 8.4 profilers; serversideup/php image

**Tool:** perplexity-web search, 2026-10-06. Two queries:
1. "PHP 8.4 sampling profiler options 2026: Excimer, SPX (php-spx), Xdebug profiler overhead, Datadog/pyroscope php; which
   supports PHP 8.4 and produces flamegraphs in Docker for php-fpm; serversideup/php 8.4 fpm-nginx image tags"
2. "serversideup/php docker image PHP 8.4 fpm-nginx tag 2026 latest version, environment variables PHP_OPCACHE_ENABLE,
   PHP_FPM_PM_MAX_CHILDREN, installing pecl extensions (excimer, pdo_pgsql, redis) via install-php-extensions"

## Answer (condensed)

- Excimer: low-overhead **sampling** profiler using the VM interrupt mechanism, supports PHP 8.4, Speedscope-compatible
  output; 1 ms period for single-request detail, sparser periods for aggregate. Limitation: time inside a C call (e.g. PDO
  query) is attributed to the PHP caller after the call returns.
- SPX: supports PHP 8.4, built-in flamegraph UI, but **tracing by default** (`SPX_SAMPLING_PERIOD=0`), self-declared
  experimental / not production-ready (activation/UI security).
- Xdebug profiler: instrumenting, substantially distorts timing, large output — not for load measurement.
- Pyroscope is a backend; PHP 8.4 collection path not established. Datadog = managed.
- serversideup/php tags: `8.4-fpm-nginx` (floating, rebuilt), `8.4-fpm-nginx-bookworm` (explicit Debian base),
  release-pinned form `8.4-fpm-nginx-v<release>` (e.g. `-v4.3.5` shown in docs as an example, not proven latest);
  `latest` = CLI variant.

Sources: mediawiki.org/wiki/Excimer · phabricator.wikimedia.org/T370968 · github.com/NoiseByNorthwest/php-spx ·
xdebug.org/docs/compat · serversideup.net/open-source/docker-php

## Impact

D26 §2/§7: app image = `serversideup/php:8.4-fpm-nginx-bookworm` pinned by digest at P11.1 (digest recorded in
`bench/versions.lock.json`), extensions via the image's `install-php-extensions` (`pdo_pgsql`, `redis`, `excimer`);
profiling for P11.4 = Excimer (enabled only by `BENCH_PROFILE=1`, never during timed baseline runs); SPX/Xdebug not used.
