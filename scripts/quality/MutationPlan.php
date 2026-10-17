<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Composer\InstalledVersions;
use FilesystemIterator;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;

final class MutationPlan
{
    public const array THRESHOLDS = ['security' => [95, 95], 'consistency' => [90, 90], 'general' => [75, 90]];

    public const array SECURITY = ['/Policies/', '/Authorization/', 'Authorize', 'Egress', 'Secret', 'Signature', 'Ssrf', 'OriginPolicy', 'AttachmentProbe', '/Probes/', 'UploadPolicy', '/Security/'];

    public const array CONSISTENCY = ['/Operations/', 'Idempotenc', 'Receipt', '/Schema/', 'Compiler', 'Compile', '/Plugins/', '/Outbox/', '/Documents/Internal/Codec', '/Documents/Internal/Registr', '/Lifecycle/', '/Repair/'];

    public function __construct(public readonly string $root) {}

    /** @return list<string> */
    public static function phpFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /** @return array<string, array<string, mixed>> */
    public function packages(): array
    {
        $packages = [];
        // The units of the ownership catalogue that ship a composer.json (F01: no glob over packages/*).
        $catalogue = OwnersCatalogue::fromRoot($this->root);
        foreach ($catalogue->composerManifests() as $unit => $file) {
            $packages[$unit] = self::json($file);
        }
        // A module inside packages/core ships no composer.json: it is its own mutation unit and follows its owner.
        foreach (array_diff_key($catalogue->sourceRoots(), $packages) as $unit => $source) {
            $owner = self::json($catalogue->composerManifestOf($unit));
            $packages[$unit] = ['name' => $owner['name'].'#'.$unit, 'require' => [$owner['name'] => '*']];
        }
        ksort($packages);

        return $packages;
    }

    /** The directory of a mutation unit, relative to the repository root (`packages/testkit`, `packages/core/modules/poll`). */
    public function unitDirectory(string $unit): string
    {
        $source = OwnersCatalogue::fromRoot($this->root)->sourceRoots()[$unit] ?? $this->root.'/packages/'.$unit.'/src';

        return substr(dirname($source), strlen($this->root) + 1);
    }

    /** The mutation unit a repository-relative path belongs to, by its longest unit directory. */
    private function unitOf(string $path): ?string
    {
        $found = null;
        $longest = -1;
        foreach (array_keys($this->packages()) as $unit) {
            $directory = $this->unitDirectory($unit);

            if (str_starts_with($path, $directory.'/') && strlen($directory) > $longest) {
                $found = $unit;
                $longest = strlen($directory);
            }
        }

        return $found;
    }

    /** @return array<string, mixed> */
    public static function json(string $file): array
    {
        if (! is_file($file)) {
            throw new RuntimeException('Missing report/config: '.$file);
        }

        $data = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($data)) {
            throw new RuntimeException('Expected JSON object: '.$file);
        }

        return $data;
    }

    /** @param array<string, string> $securityFiles */
    public static function zone(string $file, array $securityFiles = []): string
    {
        if (isset($securityFiles[$file])) {
            return 'security';
        }
        foreach (self::SECURITY as $pattern) {
            if (str_contains($file, $pattern)) {
                return 'security';
            }
        }
        foreach (self::CONSISTENCY as $pattern) {
            if (str_contains($file, $pattern)) {
                return 'consistency';
            }
        }

        return 'general';
    }

    /** @return array<string, array{path: string, package: string, zone: string, declarative?: string}> */
    public function inventory(): array
    {
        $map = self::json($this->root.'/tests/Arch/mutation-zones.json');

        if (($map['thresholds'] ?? null) !== self::THRESHOLDS || ($map['security_patterns'] ?? null) !== self::SECURITY || ($map['consistency_patterns'] ?? null) !== self::CONSISTENCY) {
            throw new RuntimeException('Mutation risk policy drift');
        }

        $expected = [];
        foreach ($this->packages() as $package => $manifest) {
            foreach (self::phpFiles($this->root.'/'.$this->unitDirectory($package).'/src') as $file) {
                $expected[] = substr($file, strlen($this->root) + 1);
            }
        }
        sort($expected);
        $securityFiles = $map['security_files'] ?? [];
        foreach ($securityFiles as $path => $reason) {
            if (! in_array($path, $expected, true) || ! is_string($reason) || trim($reason) === '') {
                throw new RuntimeException('Stale/unexplained exact security member: '.$path);
            }
        }
        $rows = [];
        foreach ($map['files'] as $row) {
            $path = $row['path'];

            if (isset($rows[$path]) || ! in_array($path, $expected, true) || $row['zone'] !== self::zone($path, $securityFiles) || $row['package'] !== $this->unitOf($path)) {
                throw new RuntimeException('Invalid/duplicate/stale mutation member: '.$path);
            }

            // A declaration exception must remain byte-identical and contain no method body.
            if (isset($row['declarative'])) {
                $source = file_get_contents($this->root.'/'.$path);

                if (($row['sha256'] ?? '') !== hash('sha256', $source) || ! self::declarative($source)) {
                    throw new RuntimeException('Stale declaration exception: '.$path);
                }
            }
            $rows[$path] = $row;
        }
        $actual = array_keys($rows);
        sort($actual);

        if ($actual !== $expected) {
            throw new RuntimeException('Source membership drift; refresh the checked inventory: '.implode(', ', array_diff($expected, $actual)));
        }

        return $rows;
    }

    public static function declarative(string $source): bool
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $nodes = $parser->parse($source) ?? [];
        $bodies = $finder->find($nodes, static fn ($node): bool => $node instanceof ClassMethod && $node->stmts !== null
            || $node instanceof Closure || $node instanceof ArrowFunction || $node instanceof Function_);
        $declarations = $finder->findInstanceOf($nodes, ClassLike::class);

        return $declarations !== [] && $bodies === [] && count($nodes) === 2 && $nodes[0] instanceof Declare_ && $nodes[1] instanceof Namespace_
            && array_all($nodes[1]->stmts, static fn (Stmt $node): bool => $node instanceof ClassLike || $node instanceof Use_ || $node instanceof GroupUse);
    }

    /** @return list<string> */
    public function changedPaths(string $base): array
    {
        if ($base === '' || str_starts_with($base, '-')) {
            throw new RuntimeException('PR mode requires a known base commit');
        }
        $merge = new Process(['git', 'merge-base', $base, 'HEAD'], $this->root);
        $merge->mustRun();
        $diff = new Process(['git', 'diff', '--name-status', '-z', '--no-renames', '--diff-filter=AMD', trim($merge->getOutput()), 'HEAD', '--'], $this->root);
        $diff->mustRun();

        return self::parseDiff($diff->getOutput());
    }

    /** @return list<string> */
    public static function parseDiff(string $nul): array
    {
        $fields = explode("\0", rtrim($nul, "\0"));

        if ($nul === '') {
            return [];
        }

        if (count($fields) % 2 !== 0) {
            throw new RuntimeException('Malformed NUL git name-status diff');
        }
        $paths = [];
        $counter = count($fields);
        for ($i = 0; $i < $counter; $i += 2) {
            if (! in_array($fields[$i], ['A', 'M', 'D'], true) || $fields[$i + 1] === '') {
                throw new RuntimeException('Expected AM source plus deleted source/test/harness name-status diff');
            }
            $paths[] = $fields[$i + 1];
        }

        return $paths;
    }

    /** @param list<string> $paths
     * @return array<string, array{full: bool, files: list<string>}>
     */
    public function affected(array $paths): array
    {
        $packages = $this->packages();
        $affected = [];
        $full = false;
        foreach ($paths as $path) {
            $unit = $this->unitOf($path);
            $inside = $unit === null ? '' : substr($path, strlen($this->unitDirectory($unit)) + 1);

            if ($unit !== null && preg_match('#^src/.*\.php$#', $inside)) {
                $affected[$unit]['files'][] = $path;
                $affected[$unit]['full'] ??= false;

                if (! is_file($this->root.'/'.$path)) {
                    $affected[$unit]['full'] = true;
                }
            } elseif ($unit !== null && preg_match('#^(tests/|config/|routes/|database/|resources/|scripts/|composer\.(json|lock)$|phpunit\.xml|infection\.json5)#', $inside)) {
                $affected[$unit] = ['full' => true, 'files' => []];
            } elseif (str_starts_with($path, 'tests/') || str_starts_with($path, 'scripts/') || str_starts_with($path, '.github/workflows/') || in_array($path, ['composer.json', 'composer.lock', 'phpunit.xml'], true)) {
                $full = true;
            }
        }

        if ($full) {
            foreach ($packages as $package => $manifest) {
                $affected[$package] = ['full' => true, 'files' => []];
            }
        }
        do {
            $before = count($affected);
            foreach ($packages as $package => $manifest) {
                foreach ($packages as $dependency => $dependencyManifest) {
                    if ($package !== $dependency && isset($affected[$dependency]) && isset($manifest['require'][$dependencyManifest['name']])) {
                        $affected[$package] = ['full' => true, 'files' => []];
                    }
                }
            }
        } while (count($affected) !== $before);
        ksort($affected);

        return $affected;
    }

    /** @return list<array<string, mixed>> */
    public function plan(string $package = 'all', string $zone = 'all', string $mode = 'full', ?string $base = null): array
    {
        if (! in_array($mode, ['full', 'pr'], true) || ($zone !== 'all' && ! isset(self::THRESHOLDS[$zone])) || ($package !== 'all' && ! isset($this->packages()[$package]))) {
            throw new RuntimeException('Unknown package, zone or mode');
        }
        $inventory = $this->inventory();
        $affected = $mode === 'pr' ? $this->affected($this->changedPaths($base ?? '')) : [];
        $result = [];
        foreach ($this->packages() as $owner => $manifest) {
            if (($package !== 'all' && $owner !== $package) || ($mode === 'pr' && ! isset($affected[$owner]))) {
                continue;
            }
            foreach (self::THRESHOLDS as $risk => $thresholds) {
                if ($zone !== 'all' && $zone !== $risk) {
                    continue;
                }
                $rows = array_filter($inventory, static fn (array $row): bool => $row['package'] === $owner && $row['zone'] === $risk);

                if ($mode === 'pr' && ! $affected[$owner]['full']) {
                    $rows = array_intersect_key($rows, array_flip($affected[$owner]['files']));
                }

                if ($rows === []) {
                    continue;
                }
                $files = array_keys($rows);
                sort($files);
                $result[] = ['package' => $owner, 'zone' => $risk, 'files' => $files, 'thresholds' => $thresholds, 'reason' => $mode === 'full' ? 'full owning zone' : ($affected[$owner]['full'] ? 'affected dependency/test/harness' : 'changed AM source files'), 'declarative' => count(array_filter($rows, static fn (array $row): bool => isset($row['declarative']))) === count($rows), 'fingerprint' => $this->fingerprint($owner, $files)];
            }
        }

        return $result;
    }

    /** @param list<string> $files */
    public function fingerprint(string $package, array $files = []): string
    {
        $paths = [...self::inputFiles($this->root.'/tests'), ...self::inputFiles($this->root.'/scripts'), ...self::inputFiles($this->root.'/bench/src')];
        foreach (array_keys($this->packages()) as $owner) {
            foreach (['src', 'tests', 'config', 'routes', 'database', 'resources'] as $directory) {
                $paths = [...$paths, ...self::inputFiles($this->root.'/'.$this->unitDirectory($owner).'/'.$directory)];
            }
        }
        // Vendor trees are not source, but installed versions are part of the identity.
        $paths = array_values(array_filter($paths, fn (string $path): bool => ! str_contains($path, '/vendor/') && ! str_contains($path, '/.phpunit.cache/')));
        foreach (['composer.json', 'phpunit.xml', 'infection.json5'] as $manifest) {
            foreach (glob($this->root.'/packages/*/'.$manifest) ?: [] as $path) {
                $paths[] = $path;
            }
        }
        foreach (['composer.json', 'composer.lock', 'phpunit.xml', 'scripts/mutation.php', 'tests/Arch/mutation-zones.json', 'tests/Arch/mutation-equivalents.json'] as $path) {
            if (is_file($this->root.'/'.$path)) {
                $paths[] = $this->root.'/'.$path;
            }
        }
        sort($paths);
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$this->root, $package, $files, PHP_VERSION, InstalledVersions::getPrettyVersion('phpunit/phpunit'), InstalledVersions::getPrettyVersion('pestphp/pest'), InstalledVersions::getPrettyVersion('phpunit/php-code-coverage'), InstalledVersions::getPrettyVersion('infection/infection')], JSON_THROW_ON_ERROR));
        foreach (array_unique($paths) as $path) {
            hash_update($hash, substr($path, strlen($this->root) + 1)."\0".hash_file('sha256', $path));
        }

        return hash_final($hash);
    }

    /** @return list<string> */
    private static function inputFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }
        $iterator = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), static fn (SplFileInfo $file): bool => ! in_array($file->getFilename(), ['vendor', 'node_modules', '.git', '.phpunit.cache'], true));
        $files = [];
        foreach (new RecursiveIteratorIterator($iterator) as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
