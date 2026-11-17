<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Drivers;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Chatom\Realtime\Contracts\PresenceStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Packman\Attributes\Internal;

/**
 * Redis-backed PresenceStore for multi-process / multi-server deployments, where
 * the in-memory ArrayPresenceStore (single process) and the index-juggling
 * CachePresenceStore cannot share state. Each presence key is a Redis string
 * holding its touched-at unix timestamp, with the TTL delegated to Redis via
 * `SETEX`, so an entry self-expires without explicit cleanup — exactly the
 * ephemeral semantics presence/typing need.
 *
 * The connection is resolved lazily, per command, through the injected Redis
 * factory: building the store never opens a socket, so `presenceStore('redis')`
 * resolves cleanly even where no live Redis is reachable (tests/CI). The actual
 * connection is only touched when a presence operation runs.
 *
 * Keys live under a fixed namespace (chatom:presence:) so enumeration can target
 * just presence entries; the public contract speaks bare logical keys, and this
 * store maps to/from the namespace internally — matching the other stores.
 *
 * keys(pattern): implemented with the Redis KEYS command. KEYS is O(N) over the
 * keyspace and blocks the server, so it is acceptable for the modest presence
 * keyspace but NOT a hot path. A production hardening is to switch to a
 * non-blocking SCAN cursor loop; KEYS is the portable baseline because Laravel's
 * scan() wrapper has divergent cursor semantics between the phpredis and predis
 * clients, which a single implementation cannot paper over cleanly.
 */
#[Internal]
final readonly class RedisPresenceStore implements PresenceStore
{
    private const string PREFIX = 'chatom:presence:';

    public function __construct(
        private RedisFactory $redis,
        private ?string $connection = null,
    ) {}

    public function touch(string $key, int $ttlSeconds): void
    {
        // SETEX, not SET key value EX ttl. phpredis 6 exposes Redis::set() with
        // three parameters, so the four-argument form throws ArgumentCountError
        // before the key is written. Predis accepts both; SETEX is the same call.
        $this->connection()->command('setex', [
            $this->namespaced(key: $key),
            $ttlSeconds,
            (string) CarbonImmutable::now()->getTimestamp(),
        ]);
    }

    public function forget(string $key): void
    {
        $this->connection()->command('del', [$this->namespaced(key: $key)]);
    }

    public function exists(string $key): bool
    {
        /** @var int|bool $exists Redis clients return a count or a boolean. */
        $exists = $this->connection()->command('exists', [$this->namespaced(key: $key)]);

        return (int) $exists > 0;
    }

    public function keys(string $pattern): array
    {
        /** @var array<int, string> $found */
        $found = $this->connection()->command('keys', [self::PREFIX.$pattern]);

        return array_map(
            fn (string $key): string => $this->stripNamespace(key: $key),
            $found,
        );
    }

    public function lastTouchedAt(string $key): ?CarbonInterface
    {
        // phpredis returns false for a missing key. Predis returns null. A non-string
        // is absent: (int) false is 0 and would otherwise surface as 1970-01-01.
        $value = $this->connection()->command('get', [$this->namespaced(key: $key)]);

        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::createFromTimestamp((int) $value);
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->redis->connection($this->connection);

        return $connection;
    }

    private function namespaced(string $key): string
    {
        return self::PREFIX.$key;
    }

    /**
     * Strip the presence namespace AND any Redis client-level prefix the keyspace
     * scan echoes back, so callers always receive the bare logical key they
     * touched. Anything up to and including the presence namespace is removed.
     */
    private function stripNamespace(string $key): string
    {
        $position = strpos($key, self::PREFIX);

        if ($position === false) {
            return $key;
        }

        return substr($key, $position + strlen(self::PREFIX));
    }
}
