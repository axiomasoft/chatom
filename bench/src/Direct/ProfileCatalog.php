<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Results\Values;
use InvalidArgumentException;

/**
 * The profile catalog, checked before any workload is selected.
 *
 * @phpstan-type Entry array{id: string, driver: string, primary_op: string, stops: list<string>, ...<string, mixed>}
 */
final readonly class ProfileCatalog
{
    /** @param list<Entry> $profiles */
    private function __construct(private array $profiles) {}

    public static function load(?string $path = null): self
    {
        $path ??= dirname(__DIR__, 2).'/profiles.json';
        $data = Values::record(json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR));

        if (! is_array($data['profiles'] ?? null)) {
            throw new InvalidArgumentException('Profile catalog must contain profiles.');
        }
        $profiles = [];
        foreach ($data['profiles'] as $value) {
            $value = Values::record($value);
            $profile = [
                'id' => Values::string($value['id']),
                'driver' => Values::string($value['driver']),
                'primary_op' => Values::string($value['primary_op']),
                'stops' => Values::strings($value['stops'] ?? []),
            ];

            if (isset($value['script'])) {
                $profile['script'] = Values::string($value['script']);
            }

            $profiles[] = array_replace($value, $profile);
        }

        return new self($profiles);
    }

    /** @return list<Entry> */
    public function all(?string $driver = null): array
    {
        return array_values(array_filter($this->profiles, static fn (array $profile): bool => $driver === null || $profile['driver'] === $driver));
    }

    /** @return Entry */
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

        $class = Values::string($entry['class'] ?? throw new InvalidArgumentException('Direct profile requires a class.'));

        if (! is_a($class, Profile::class, true)) {
            throw new InvalidArgumentException('Invalid profile class.');
        }

        return new $class($tier, $layout);
    }
}
