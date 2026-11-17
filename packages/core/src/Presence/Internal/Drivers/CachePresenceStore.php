<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Chatom\Realtime\Contracts\PresenceStore;
use Closure;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Cache-backed PresenceStore. TTL is delegated to the cache store via put/has,
 * so an entry self-expires without explicit cleanup.
 *
 * keys(pattern) cannot rely on the cache store: most drivers (array, database,
 * memcached, and Redis through Laravel's tagged abstraction) expose no key
 * scan. We therefore keep an auxiliary index — a namespaced cache entry holding
 * the set of live keys — refreshed on every touch/forget. keys() reads that
 * index, re-validates each member against the store (dropping any the store has
 * already expired), prunes them, and applies fnmatch.
 *
 * Compromise: the index entry is itself an ordinary cache value. If the cache
 * is flushed or the index entry is independently evicted, keys() degrades to
 * "no live keys" until the next touch repopulates it — exists()/lastTouchedAt()
 * for an individual key stay correct regardless, since they read the key
 * directly. Suitable for presence/typing where a missed enumeration only delays
 * a heartbeat, never corrupts state.
 */
#[Internal]
final readonly class CachePresenceStore implements PresenceStore
{
    private const string INDEX_KEY = 'chatom:presence:index';

    private const string ENTRY_PREFIX = 'chatom:presence:';

    public function __construct(
        private Repository $cache,
    ) {}

    public function touch(string $key, int $ttlSeconds): void
    {
        $this->cache->put(
            key: $this->entryKey($key),
            value: ['touched_at' => CarbonImmutable::now()->getTimestamp()],
            ttl: $ttlSeconds,
        );

        $this->addToIndex($key);
    }

    public function forget(string $key): void
    {
        $this->cache->forget(key: $this->entryKey($key));

        $this->removeFromIndex($key);
    }

    public function exists(string $key): bool
    {
        return $this->cache->has(key: $this->entryKey($key));
    }

    public function keys(string $pattern): array
    {
        $matched = [];

        foreach ($this->liveIndex() as $key) {
            if (fnmatch($pattern, $key)) {
                $matched[] = $key;
            }
        }

        return $matched;
    }

    public function lastTouchedAt(string $key): ?CarbonInterface
    {
        /** @var array{touched_at: int|float}|null $entry */
        $entry = $this->cache->get(key: $this->entryKey($key));

        if ($entry === null) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp($entry['touched_at']);
    }

    /**
     * Reads the index and prunes any members the store has already expired,
     * rewriting the index when it shrinks.
     *
     * @return array<int, string>
     */
    private function liveIndex(): array
    {
        return $this->withIndex(function (): array {
            $index = $this->index();

            $live = array_values(array_filter(
                $index,
                fn (string $key): bool => $this->cache->has(key: $this->entryKey($key)),
            ));

            if (count($live) !== count($index)) {
                $this->cache->forever(key: self::INDEX_KEY, value: $live);
            }

            return $live;
        });
    }

    private function addToIndex(string $key): void
    {
        $this->withIndex(function () use ($key): void {
            $index = $this->index();

            if (in_array($key, $index, strict: true)) {
                return;
            }

            $index[] = $key;

            $this->cache->forever(key: self::INDEX_KEY, value: $index);
        });
    }

    private function removeFromIndex(string $key): void
    {
        $this->withIndex(function () use ($key): void {
            $index = array_values(array_filter(
                $this->index(),
                fn (string $indexed): bool => $indexed !== $key,
            ));

            $this->cache->forever(key: self::INDEX_KEY, value: $index);
        });
    }

    /** @template T
     * @param  Closure(): T  $change
     * @return T
     */
    private function withIndex(Closure $change): mixed
    {
        if ($this->cache instanceof CacheRepository && $this->cache->getStore() instanceof LockProvider) {
            return $this->cache->getStore()->lock(self::INDEX_KEY.':lock', 5)->block(5, $change);
        }

        if (! method_exists($this->cache, 'lock')) {
            return $change();
        }

        $lock = $this->cache->lock(self::INDEX_KEY.':lock', 5);

        if (! $lock instanceof Lock) {
            throw new LogicException('Presence index requires a cache lock.');
        }

        return $lock->block(5, $change);
    }

    /**
     * @return array<int, string>
     */
    private function index(): array
    {
        /** @var array<int, string> $index */
        $index = $this->cache->get(key: self::INDEX_KEY, default: []);

        return $index;
    }

    private function entryKey(string $key): string
    {
        return self::ENTRY_PREFIX.$key;
    }
}
