<?php

declare(strict_types=1);

namespace Chatom\Bench\Dataset;

use JsonException;
use RuntimeException;

/**
 * What a seeding run produced: row counts per `[space id][logical table]` and a digest of the first 1000 ids written
 * to each table, which is what makes two seeding runs comparable. Wall-clock time is reported but never part of the digest.
 */
final readonly class SeedManifest
{
    public const string SCHEMA = 'urn:chatom:bench:seed:1';

    public const int SAMPLE = 1000;

    /**
     * @param  array<string, array<string, int>>  $counts
     * @param  array<string, array<string, string>>  $idDigests  sha256 of the first {@see self::SAMPLE} ids, newline-joined
     */
    public function __construct(
        public string $tier,
        public int $seed,
        public array $counts,
        public array $idDigests,
        public float $seconds = 0.0,
    ) {}

    /** @param list<string> $ids */
    public static function digestOf(array $ids): string
    {
        return hash('sha256', implode("\n", array_slice($ids, 0, self::SAMPLE)));
    }

    public function sha256(): string
    {
        return hash('sha256', json_encode([
            'tier' => $this->tier,
            'seed' => $this->seed,
            'counts' => $this->counts,
            'ids' => $this->idDigests,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'tier' => $this->tier,
            'seed' => $this->seed,
            'counts' => $this->counts,
            'id_digests' => $this->idDigests,
            'manifest_sha256' => $this->sha256(),
            'seconds' => round($this->seconds, 2),
        ];
    }

    /** Writes `seed-<tier>.json` into the directory and returns its path. */
    public function write(string $directory): string
    {
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create [{$directory}].");
        }

        $path = rtrim($directory, '/')."/seed-{$this->tier}.json";
        file_put_contents($path, json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return $path;
    }

    /** @throws JsonException */
    public static function read(string $path): self
    {
        /** @var array{tier: string, seed: int, counts: array<string, array<string, int>>, id_digests: array<string, array<string, string>>, seconds?: float} $data */
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return new self($data['tier'], $data['seed'], $data['counts'], $data['id_digests'], (float) ($data['seconds'] ?? 0.0));
    }
}
