# pplx-07 — Redis 8 vs Valkey for Laravel 13 queue/cache

**Tool:** perplexity-web search, 2026-10-06.
**Query:** Redis 8 license AGPL docker image redis:8 vs valkey/valkey:8 for Laravel queue and cache 2026; Laravel 13 support
for Valkey; phpredis vs predis

## Answer (condensed)

- Redis 8 (GA 2025-05-01) is tri-licensed (RSALv2 / SSPLv1 / AGPLv3, choose one); running it unmodified as a separate server
  does not oblige publishing the application. Valkey is BSD-licensed.
- Laravel 13 has no separate Valkey driver: the `redis` connection with PhpRedis (recommended default) or Predis works;
  Valkey's official Laravel article (2026-04-23) confirms cache/session/queue/broadcasting/Horizon compatibility
  (baseline Redis OSS 7.2).
- Valkey downloads page lists **8.1.10** (2026-09-01), image `valkey/valkey:8.1.10`; pin patch/digest.
- Queue instance: persistence on, `maxmemory-policy noeviction`; separate cache instance recommended for production.

Sources: redis.io/legal/licenses · laravel.com/docs/13.x/redis · valkey.io/blog/valkey-at-laracon-india-2026 ·
hub.docker.com/r/valkey/valkey

## Impact

D26 §2: bench queue/cache/presence store = `valkey/valkey:8.1.10` (`noeviction`, no persistence needed for a disposable
bench), `REDIS_CLIENT=phpredis`; one instance with separate DBs is acceptable for a bench (not a production recommendation —
stated in `docs/reference/performance.md` methodology).
