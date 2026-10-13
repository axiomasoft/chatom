<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use JsonException;
use RuntimeException;

/**
 * The test zone map (tests/zones.json) and the rules that read it.
 *
 * One reader for every consumer: Pest groups (tests/Pest.php), `scripts/t --changed` (scripts/test-changed.php) and the
 * map's own checks (tests/Arch/ZonesMapTest.php). A zone ties source paths to the tests that cover them and lists the
 * zones whose code it depends on. The map selects tests for fast local feedback; it never replaces the full suite.
 *
 * Paths are repository-relative. A path of the map is a file or a directory, and the most specific path wins, so a
 * directory can be carved out of its parent zone. A path with `*` is matched as a glob.
 *
 * @phpstan-type Zone array{src: list<string>, tests: list<string>, uses: list<string>, tail?: bool, always?: bool}
 * @phpstan-type Selection array{zones: list<string>, harness: list<string>, unmapped: list<string>, ignored: list<string>, reasons: array<string, string>}
 */
final class ZoneMap
{
    /**
     * @param  array<string, Zone>  $zones
     * @param  list<string>  $database  test paths whose result depends on the database engine
     * @param  list<string>  $global  paths of the test harness: a change there selects nothing, only the full suite is safe
     * @param  list<string>  $ignore  paths that no test reads
     */
    public function __construct(
        public readonly array $zones,
        public readonly array $database,
        public readonly array $global,
        public readonly array $ignore,
    ) {}

    public static function load(string $root): self
    {
        $path = $root.'/tests/zones.json';
        $raw = @file_get_contents($path);

        if ($raw === false) {
            throw new RuntimeException("Cannot read {$path}");
        }

        try {
            $map = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("{$path} is not valid JSON: {$e->getMessage()}", previous: $e);
        }

        return new self($map['zones'], $map['database'], $map['global'], $map['ignore']);
    }

    /** Does `$path` (a file or a directory of the map, possibly a glob) cover `$file`? */
    public static function covers(string $path, string $file): bool
    {
        if (str_contains($path, '*')) {
            return fnmatch($path, $file) || fnmatch(rtrim($path, '/').'/*', $file);
        }

        return $file === $path || str_starts_with($file, rtrim($path, '/').'/');
    }

    /** Length of the longest map path covering `$file`, or -1: the more specific path owns the file. */
    private static function specificity(string $path, string $file): int
    {
        return self::covers($path, $file) ? strlen($path) : -1;
    }

    /** The zone that owns a test file: the one with the most specific `tests` path covering it. */
    public function zoneOfTest(string $file): ?string
    {
        return $this->owner('tests', $file);
    }

    /** The zone that owns a source file: the one with the most specific `src` path covering it. */
    public function zoneOfSource(string $file): ?string
    {
        return $this->owner('src', $file);
    }

    private function owner(string $key, string $file): ?string
    {
        $best = null;
        $bestLength = -1;

        foreach ($this->zones as $name => $zone) {
            foreach ($zone[$key] as $path) {
                $length = self::specificity($path, $file);

                if ($length > $bestLength) {
                    $best = $name;
                    $bestLength = $length;
                }
            }
        }

        return $best;
    }

    public function isHarness(string $file): bool
    {
        return array_any($this->global, fn (string $path): bool => self::covers($path, $file));
    }

    public function isIgnored(string $file): bool
    {
        return array_any($this->ignore, fn (string $path): bool => self::covers($path, $file));
    }

    /** Is the test file part of the `database` slice: the tests whose result depends on the engine? */
    public function isDatabase(string $file): bool
    {
        return array_any($this->database, fn (string $path): bool => self::covers($path, $file));
    }

    /**
     * Zones a change selects: the zone of every changed file, then every zone that uses a selected one, directly or
     * through another. Harness files and files in no zone are reported instead of guessed at.
     *
     * @param  list<string>  $files
     * @return Selection
     */
    public function select(array $files): array
    {
        $touched = [];
        $reasons = [];
        $harness = [];
        $unmapped = [];
        $ignored = [];

        foreach ($files as $file) {
            if ($this->isHarness($file)) {
                $harness[] = $file;

                continue;
            }

            // A test file selects its own zone; a source file the zone that owns it (a path in both selects both).
            $zones = array_values(array_unique(array_filter([$this->zoneOfTest($file), $this->zoneOfSource($file)])));

            if ($zones === []) {
                $this->isIgnored($file) ? $ignored[] = $file : $unmapped[] = $file;

                continue;
            }

            foreach ($zones as $zone) {
                $touched[$zone] ??= true;
                $reasons[$zone] ??= $file;
            }
        }

        if ($touched !== []) {
            // Close over the dependents: a zone runs when it uses a selected zone.
            do {
                $before = count($touched);

                foreach ($this->zones as $name => $zone) {
                    $trigger = array_values(array_intersect($zone['uses'], array_keys($touched)))[0] ?? null;

                    if ($trigger !== null && ! isset($touched[$name])) {
                        $touched[$name] = true;
                        $reasons[$name] = "uses {$trigger}";
                    }
                }
            } while (count($touched) !== $before);

            foreach ($this->zones as $name => $zone) {
                if (($zone['always'] ?? false) && ! isset($touched[$name])) {
                    $touched[$name] = true;
                    $reasons[$name] = 'always runs with any change';
                }
            }
        }

        return [
            'zones' => array_values(array_filter(array_keys($this->zones), static fn (string $name): bool => isset($touched[$name]))),
            'harness' => $harness,
            'unmapped' => $unmapped,
            'ignored' => $ignored,
            'reasons' => $reasons,
        ];
    }
}
