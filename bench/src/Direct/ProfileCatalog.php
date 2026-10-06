<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Tier;
use InvalidArgumentException;

/** `bench/profiles.json`: the one list of profiles, their drivers, gating operation and order. */
final readonly class ProfileCatalog
{
    /** @param list<array<string, mixed>> $profiles */
    private function __construct(private array $profiles) {}

    public static function load(?string $path = null): self
    {
        $path ??= dirname(__DIR__, 2).'/profiles.json';
        /** @var array{profiles: list<array<string, mixed>>} $data */
        $data = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);

        return new self($data['profiles']);
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $driver = null): array
    {
        return array_values(array_filter($this->profiles, static fn (array $profile): bool => $driver === null || $profile['driver'] === $driver));
    }

    /** @return array<string, mixed> */
    public function entry(string $id): array
    {
        foreach ($this->profiles as $profile) {
            if ($profile['id'] === $id) {
                return $profile;
            }
        }

        throw new InvalidArgumentException("Unknown bench profile [{$id}].");
    }

    public function make(string $id, Tier $tier, Layout $layout): Profile
    {
        $entry = $this->entry($id);

        if ($entry['driver'] !== 'direct') {
            throw new InvalidArgumentException("Profile [{$id}] is an HTTP profile; run it with `make run`.");
        }

        /** @var class-string<Profile> $class */
        $class = $entry['class'];

        return new $class($tier, $layout);
    }
}
