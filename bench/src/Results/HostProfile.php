<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use JsonException;
use RuntimeException;

/**
 * Machine-local identity and validation policy.
 *
 * @phpstan-type HostData array{schema: string, id: string, label: string, host: array{cpu_model: string, cpus: int, mem_gib: float|int, ...<string, mixed>}, profiles: array<string, array{mode: string, ...<string, mixed>}>, ...<string, mixed>}
 */
final class HostProfile
{
    public const string SCHEMA = 'urn:chatom:bench:host-profile:1';

    /** @param HostData $data */
    private function __construct(private array $data) {}

    public static function current(string $id, ?string $label = null): self
    {
        return self::fromArray([
            'schema' => self::SCHEMA,
            'id' => $id,
            'label' => $label ?? $id,
            'host' => Environment::host(),
            'profiles' => [],
        ]);
    }

    public static function read(string $path): self
    {
        if (! is_file($path)) {
            throw new RuntimeException("Host profile [{$path}] does not exist. Run `make -C bench host-init`.");
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Host profile [{$path}] is not valid JSON: {$exception->getMessage()}", $exception->getCode(), previous: $exception);
        }

        if (! is_array($data)) {
            throw new RuntimeException("Host profile [{$path}] must be a JSON object.");
        }

        return self::fromArray(Values::record($data));
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $violations = self::violations($data);

        if ($violations !== []) {
            throw new RuntimeException("Invalid host profile:\n".implode("\n", $violations));
        }

        $host = Values::record($data['host']);
        $memory = $host['mem_gib'];

        if (! is_int($memory) && ! is_float($memory)) {
            throw new RuntimeException('Invalid host memory.');
        }
        $profiles = [];
        foreach (Values::record($data['profiles']) as $id => $policy) {
            $policy = Values::record($policy);
            $entry = ['mode' => Values::string($policy['mode'])];

            if (is_string($policy['reason'] ?? null)) {
                $entry['reason'] = $policy['reason'];
            }
            $profiles[$id] = array_replace($policy, $entry);
        }

        return new self(array_replace($data, [
            'schema' => self::SCHEMA,
            'id' => Values::string($data['id']),
            'label' => Values::string($data['label']),
            'host' => array_replace($host, ['cpu_model' => Values::string($host['cpu_model']), 'cpus' => Values::integer($host['cpus']), 'mem_gib' => $memory]),
            'profiles' => $profiles,
        ]));
    }

    public static function fromEnvironment(): ?self
    {
        $path = getenv('BENCH_HOST_CONFIG');

        if (! is_string($path) || $path === '') {
            return null;
        }

        return self::read($path);
    }

    public function id(): string
    {
        return Values::string($this->data['id']);
    }

    public function label(): string
    {
        return Values::string($this->data['label']);
    }

    /** @return array{cpu_model: string, cpus: int, mem_gib: float|int, ...<string, mixed>} */
    public function host(): array
    {
        return $this->data['host'];
    }

    public function mode(string $profile): string
    {
        return Values::string($this->data['profiles'][$profile]['mode'] ?? 'gate');
    }

    public function reason(string $profile): ?string
    {
        $reason = $this->data['profiles'][$profile]['reason'] ?? null;

        return is_string($reason) ? $reason : null;
    }

    public function baselineDirectory(string $benchRoot, string $tier): string
    {
        if (! in_array($tier, ['ci', 'ref'], true)) {
            throw new RuntimeException("Unknown baseline tier [{$tier}].");
        }

        return rtrim($benchRoot, '/')."/baselines/local/{$this->id()}/{$tier}";
    }

    /** @param array<string, mixed> $result
     * @return list<string>
     */
    public function resultViolations(array $result): array
    {
        $actual = is_array($result['environment'] ?? null) ? ($result['environment']['host'] ?? null) : null;

        if ($actual === $this->host()) {
            return [];
        }

        return [sprintf(
            'host differs from profile [%s]: expected %s, got %s',
            $this->id(),
            (string) json_encode($this->host(), JSON_UNESCAPED_SLASHES),
            (string) json_encode($actual, JSON_UNESCAPED_SLASHES),
        )];
    }

    public function write(string $path): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create [{$directory}].");
        }

        file_put_contents($path, json_encode($this->data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /** @param array<string, mixed> $data
     * @return list<string>
     */
    private static function violations(array $data): array
    {
        $violations = [];

        if (($data['schema'] ?? null) !== self::SCHEMA) {
            $violations[] = 'schema must be '.self::SCHEMA;
        }

        if (! is_string($data['id'] ?? null) || preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $data['id']) !== 1) {
            $violations[] = 'id must match ^[a-z0-9][a-z0-9._-]{0,63}$';
        }

        if (! is_string($data['label'] ?? null) || trim($data['label']) === '') {
            $violations[] = 'label must be a non-empty string';
        }

        $host = $data['host'] ?? null;

        if (! is_array($host)) {
            $violations[] = 'host must be an object';
        } else {
            if (! is_string($host['cpu_model'] ?? null) || trim($host['cpu_model']) === '') {
                $violations[] = 'host.cpu_model must be a non-empty string';
            }

            if (! is_int($host['cpus'] ?? null) || $host['cpus'] < 1) {
                $violations[] = 'host.cpus must be a positive integer';
            }

            if (! is_int($host['mem_gib'] ?? null) && ! is_float($host['mem_gib'] ?? null)) {
                $violations[] = 'host.mem_gib must be a positive number';
            } elseif ($host['mem_gib'] <= 0) {
                $violations[] = 'host.mem_gib must be a positive number';
            }
        }

        if (! is_array($data['profiles'] ?? null)) {
            $violations[] = 'profiles must be an object';

            return $violations;
        }

        foreach ($data['profiles'] as $profile => $policy) {
            if (! is_string($profile) || ! is_array($policy)) {
                $violations[] = 'each profiles entry must be an object';

                continue;
            }

            if (! in_array($policy['mode'] ?? null, ['gate', 'ceiling'], true)) {
                $violations[] = "profiles.{$profile}.mode must be gate or ceiling";
            }

            if (($policy['mode'] ?? null) === 'ceiling' && (! is_string($policy['reason'] ?? null) || trim($policy['reason']) === '')) {
                $violations[] = "profiles.{$profile}.reason is required for a ceiling profile";
            }
        }

        return $violations;
    }
}
