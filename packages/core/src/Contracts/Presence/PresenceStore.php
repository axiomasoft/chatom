<?php

declare(strict_types=1);

namespace Chatom\Contracts\Presence;

use Carbon\CarbonInterface;

/**
 * Ephemeral, TTL-based store for presence and typing state. Backed by
 * Redis/Cache/Array — never the database.
 */
interface PresenceStore
{
    public function touch(string $key, int $ttlSeconds): void;

    public function forget(string $key): void;

    public function exists(string $key): bool;

    /**
     * @return array<int, string>
     */
    public function keys(string $pattern): array;

    public function lastTouchedAt(string $key): ?CarbonInterface;
}
