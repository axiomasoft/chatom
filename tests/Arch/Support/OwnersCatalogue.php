<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The ownership catalogue reads `extra.chatom.owns` from every package manifest and transitional module entries
 * from `extra.chatom.owners` in core. Gates and generators walk its declared paths, so moved roots are followed
 * and declared but empty roots fail instead of being skipped.
 *
 * A path names a directory of one owner (`packages/poll/src` or a transitional nested module source); the directory
 * that holds it is a unit of the owner (`poll`), the name generated per-unit files (php-api.json, error-code.json, the
 * config schema) are kept under.
 *
 * @phpstan-type Declarations array<string, list<string>>
 */
final class OwnersCatalogue
{
    public const array CATEGORIES = [
        'namespaces', 'paths', 'tables', 'config', 'publish-tags', 'commands', 'routes', 'event-types', 'npm-exports',
        'plugin-ids', 'schema-components',
    ];

    /** Original manifest locations, retained for callers; discovery reads every package manifest. */
    public const array MANIFESTS = ['packages/core/composer.json', 'packages/testkit/composer.json'];

    /** Unit subdirectories a path may name. */
    private const array UNIT_DIRECTORIES = ['src', 'resources', 'config', 'database', 'routes', 'stubs', 'docs', 'js', 'bin'];

    /**
     * @param  array<string, Declarations>  $owners  owner => category => entries
     * @param  array<string, array{owner: string, dir: string, dirs: array<string, true>}>  $units  unit => owner and absolute directory
     */
    private function __construct(public readonly string $root, private readonly array $owners, private readonly array $units) {}

    public static function repository(): self
    {
        return self::fromRoot(dirname(__DIR__, 3));
    }

    public static function fromRoot(string $root): self
    {
        $root = rtrim($root, '/');
        $owners = [];

        $manifests = glob($root.'/packages/*/composer.json') ?: [];

        if ($manifests === []) {
            throw new InvalidArgumentException('Missing ownership manifests in packages/*/composer.json');
        }

        foreach ($manifests as $manifest) {
            $relative = substr($manifest, strlen($root) + 1);
            $slug = basename(dirname($manifest));
            $data = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
            $chatom = is_array($data) ? ($data['extra']['chatom'] ?? []) : [];
            $declared = $slug === 'core' ? ($chatom['owners'] ?? []) : [];

            if (! is_array($declared)) {
                throw new InvalidArgumentException("Invalid extra.chatom.owners in {$relative}");
            }

            if (array_key_exists('owns', $chatom)) {
                if (array_key_exists($slug, $declared)) {
                    throw new InvalidArgumentException("Invalid or duplicate owner [{$slug}] in {$relative}");
                }
                $declared[$slug] = $chatom['owns'];
            }

            if ($declared === []) {
                throw new InvalidArgumentException("Missing extra.chatom.owns or extra.chatom.owners in {$relative}");
            }

            foreach ($declared as $owner => $categories) {
                if (! is_string($owner) || $owner === '' || isset($owners[$owner])) {
                    throw new InvalidArgumentException("Invalid or duplicate owner [{$owner}] in {$relative}");
                }
                $owners[$owner] = self::categories($owner, $categories, $relative);
            }
        }
        ksort($owners);

        return new self($root, $owners, self::collectUnits($root, $owners));
    }

    /** @return list<string> */
    public function owners(): array
    {
        return array_keys($this->owners);
    }

    /** @return array<string, Declarations> owner => category => entries */
    public function declarations(): array
    {
        return $this->owners;
    }

    /** @return list<string> */
    public function category(string $owner, string $category): array
    {
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException("Unknown ownership category [{$category}]");
        }

        return $this->owners[$owner][$category] ?? throw new InvalidArgumentException("Unknown owner [{$owner}]");
    }

    /** @return array<string, array{owner: string, dir: string, dirs: array<string, true>}> unit => owner and absolute directory, sorted by unit */
    public function units(): array
    {
        return $this->units;
    }

    public function ownerOfUnit(string $unit): string
    {
        return $this->units[$unit]['owner'] ?? throw new InvalidArgumentException("Unknown unit [{$unit}]");
    }

    /**
     * The declared `<unit>/<directory>` paths that exist, by unit: `sourceRoots()` is `directories('src')`.
     *
     * @return array<string, string> unit => absolute directory, sorted by unit
     */
    public function directories(string $directory): array
    {
        $found = [];

        foreach ($this->owners as $declarations) {
            foreach ($declarations['paths'] as $path) {
                if (basename($path) === $directory) {
                    $found[basename(dirname($path))] = $this->root.'/'.$path;
                }
            }
        }
        ksort($found);

        return $found;
    }

    /** @return array<string, string> unit => absolute src directory */
    public function sourceRoots(): array
    {
        return $this->directories('src');
    }

    /**
     * The Composer manifests of the units that have one; transitional modules share the core manifest.
     *
     * @return array<string, string> unit => absolute composer.json
     */
    public function composerManifests(): array
    {
        $found = [];

        foreach ($this->units as $unit => ['dir' => $dir]) {
            if (is_file($dir.'/composer.json')) {
                $found[$unit] = $dir.'/composer.json';
            }
        }

        return $found;
    }

    /**
     * The service providers the shipped Composer manifests register (extra.laravel.providers), unique and sorted.
     *
     * @return list<class-string>
     */
    public function providers(): array
    {
        $providers = [];

        foreach ($this->composerManifests() as $manifest) {
            $json = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
            $providers = [...$providers, ...(is_array($json) ? ($json['extra']['laravel']['providers'] ?? []) : [])];
        }
        $providers = array_values(array_unique(array_filter($providers, is_string(...))));
        sort($providers);

        /** @var list<class-string> $providers */
        return $providers;
    }

    /** The composer.json that ships a unit: its own, or the nearest one above it (a module inside packages/core). */
    public function composerManifestOf(string $unit): string
    {
        $dir = $this->units[$unit]['dir'] ?? throw new InvalidArgumentException("Unknown unit [{$unit}]");

        while (strlen($dir) > strlen($this->root)) {
            if (is_file($dir.'/composer.json')) {
                return $dir.'/composer.json';
            }
            $dir = dirname($dir);
        }

        throw new InvalidArgumentException("Unit [{$unit}] has no composer.json");
    }

    /** The owner of a file or directory by its longest declared path, or null when no owner declares it. */
    public function ownerOfPath(string $path): ?string
    {
        $relative = str_starts_with($path, $this->root.'/') ? substr($path, strlen($this->root) + 1) : ltrim($path, './');
        $owner = null;
        $longest = -1;

        foreach ($this->owners as $name => $declarations) {
            foreach ($declarations['paths'] as $declared) {
                if (($relative === $declared || str_starts_with($relative, $declared.'/')) && strlen($declared) > $longest) {
                    $owner = $name;
                    $longest = strlen($declared);
                }
            }
        }

        return $owner;
    }

    /** The unit whose directory holds a file (its composer.json, package.json, src …), or null. */
    public function unitOfPath(string $path): ?string
    {
        $absolute = str_starts_with($path, '/') ? $path : $this->root.'/'.ltrim($path, './');
        $found = null;
        $longest = -1;

        // A package can hold nested units: the longest directory wins.
        foreach ($this->units as $unit => ['dirs' => $dirs]) {
            foreach (array_keys($dirs) as $dir) {
                if (($absolute === $dir || str_starts_with($absolute, $dir.'/')) && strlen($dir) > $longest) {
                    $found = $unit;
                    $longest = strlen($dir);
                }
            }
        }

        return $found;
    }

    /**
     * PHP files under a declared directory; a declared directory without one is an error, never an empty scan.
     *
     * @return list<string> absolute paths, sorted
     */
    public static function phpFiles(string $directory): array
    {
        $files = [];

        if (is_dir($directory)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        if ($files === []) {
            throw new InvalidArgumentException("Declared source path {$directory} holds no PHP file");
        }
        sort($files);

        return $files;
    }

    /** @return Declarations */
    private static function categories(string $owner, mixed $categories, string $manifest): array
    {
        if (! is_array($categories)) {
            throw new InvalidArgumentException("Owner [{$owner}] in {$manifest} is not an object");
        }
        $unknown = array_diff(array_keys($categories), self::CATEGORIES);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown ownership category ['.implode(', ', $unknown)."] of [{$owner}] in {$manifest}");
        }
        $declarations = [];

        foreach (self::CATEGORIES as $category) {
            $entries = $categories[$category] ?? [];

            if (! is_array($entries) || ! array_is_list($entries)) {
                throw new InvalidArgumentException("Category [{$category}] of [{$owner}] in {$manifest} is not a list");
            }

            foreach ($entries as $entry) {
                // Literals and one trailing suffix wildcard; paths are plain repository-relative directories.
                if (! is_string($entry) || $entry === '' || substr_count($entry, '*') > 1 || str_contains(rtrim($entry, '*'), '*')
                    || ($category === 'paths' && ($entry !== trim($entry, '/') || str_starts_with($entry, '.') || str_contains($entry, '*')))) {
                    throw new InvalidArgumentException("Invalid {$category} entry of [{$owner}] in {$manifest}");
                }
            }
            $declarations[$category] = array_values($entries);
        }

        return $declarations;
    }

    /**
     * @param  array<string, Declarations>  $owners
     * @return array<string, array{owner: string, dir: string, dirs: array<string, true>}>
     */
    private static function collectUnits(string $root, array $owners): array
    {
        $units = [];

        foreach ($owners as $owner => $declarations) {
            foreach ($declarations['paths'] as $path) {
                if (! in_array(basename($path), self::UNIT_DIRECTORIES, true)) {
                    throw new InvalidArgumentException("Path {$path} of [{$owner}] is not a unit directory (".implode(', ', self::UNIT_DIRECTORIES).')');
                }

                if (! is_dir($root.'/'.$path)) {
                    throw new InvalidArgumentException("Declared path {$path} of [{$owner}] does not exist");
                }
                $unit = basename(dirname($path));

                if (isset($units[$unit]) && $units[$unit]['owner'] !== $owner) {
                    throw new InvalidArgumentException("Unit [{$unit}] is declared by [{$units[$unit]['owner']}] and [{$owner}]");
                }
                // The first declared path names the unit directory; other paths can remain in a different directory.
                $units[$unit] ??= ['owner' => $owner, 'dir' => $root.'/'.dirname($path), 'dirs' => []];
                $units[$unit]['dirs'][$root.'/'.dirname($path)] = true;
            }
        }
        ksort($units);

        return $units;
    }
}
