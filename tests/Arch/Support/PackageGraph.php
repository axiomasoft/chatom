<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Composer edges and classified cross-owner references, including package tests. Fixtures overlay repository paths;
 * existing Internal references may be frozen by identity and occurrence count, but an obsolete baseline entry fails the gate.
 *
 * @phpstan-type Hit array{rule: string, owner: string, source_file: string, line: int, source_class: string, target_fqcn: string, kind: string, detail: string}
 * @phpstan-type Allowance array{source_file: string, source_class: string, target_fqcn: string, kind: string, owner: string, reason: string, removal: string, occurrences?: int}
 * @phpstan-type Source array{references: list<array{target_fqcn: string, kind: string, line: int, source_class: string}>, strings: list<array{value: string, line: int, source_class: string}>, components: list<array{id: string, line: int}>}
 */
final class PackageGraph
{
    /** @var array<string, array{namespaces: list<string>, paths: list<string>, directories: list<string>, manifest: string, source: string, data: array<string, mixed>}> */
    private array $nodes = [];

    /** @var array<string, array<string, list<string>>> owner => category => entries, for owners an overlay manifest introduces */
    private array $declared = [];

    /** @var array<string, string> namespace prefix => owner, longest first */
    private array $namespaces = [];

    /** @var array<string, Source> source digest => scanned references */
    private static array $analysed = [];

    /** @var array<string, bool> */
    private array $publicTypes = [];

    private ApiSurface $surface;

    /**
     * The repository plus the packages found one level below a root (every `<root>/<package>/composer.json` that
     * declares `extra.chatom.owns`), as owners that are named by their Composer name.
     *
     * @param  array<string, string>  $overlay  repository-relative file => replacement source, applied on top
     */
    public static function forRoots(string $root, array $overlay = []): self
    {
        $catalogue = OwnersCatalogue::repository();
        $directory = rtrim(str_starts_with($root, '/') ? $root : $catalogue->root.'/'.$root, '/');
        $manifests = [];

        foreach (glob($directory.'/*/composer.json') ?: [] as $manifest) {
            $manifests[substr($manifest, strlen($catalogue->root) + 1)] = (string) file_get_contents($manifest);
        }

        return new self($catalogue, $overlay + $manifests);
    }

    /** @param array<string, string> $overlay repository-relative file => replacement source */
    public function __construct(private readonly OwnersCatalogue $catalogue, private readonly array $overlay = [])
    {
        $this->surface = ApiSurface::fromRoot($catalogue->root);

        foreach ($catalogue->owners() as $owner) {
            $directories = [];

            foreach ($catalogue->units() as $unit) {
                if ($unit['owner'] === $owner) {
                    array_push($directories, ...array_keys($unit['dirs']));
                }
            }
            $this->addNode($owner, $catalogue->category($owner, 'namespaces'), $catalogue->category($owner, 'paths'), $directories);
        }

        // An overlay can introduce fictitious owners, without creating directories or changing the live catalogue.
        foreach ($overlay as $path => $source) {
            if (! str_ends_with($path, '/composer.json')) {
                continue;
            }
            $data = json_decode($source, true, flags: JSON_THROW_ON_ERROR);

            $owner = basename(dirname($path));

            if (isset($data['extra']['chatom']['owns'])) {
                $declarations = $data['extra']['chatom']['owns'];

                if (! isset($this->nodes[$owner])) {
                    $paths = $declarations['paths'];
                    $directories = array_values(array_unique(array_map(fn (string $path): string => $catalogue->root.'/'.dirname($path), $paths)));
                    $this->addNode($owner, $declarations['namespaces'], $paths, $directories);
                    $this->declared[$owner] = $declarations;
                }
            }
        }

        foreach ($this->nodes as $owner => $node) {
            foreach ($node['namespaces'] as $prefix) {
                $this->namespaces[$prefix] = $owner;
            }
        }
        uksort($this->namespaces, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
    }

    /** @return array<string, list<string>> owner => required owners; dev edges never participate in cycle detection */
    public function edges(bool $tests = false): array
    {
        $edges = [];

        foreach ($this->nodes as $owner => $node) {
            $packages = array_keys($node['data']['require'] ?? []);

            if ($tests) {
                array_push($packages, ...array_keys($node['data']['require-dev'] ?? []));
            }
            $edges[$owner] = [];

            foreach ($packages as $package) {
                $target = $this->packageOwner($package);

                if ($target !== null) {
                    $edges[$owner][] = $target;
                }
            }
            $edges[$owner] = array_values(array_unique($edges[$owner]));
            sort($edges[$owner]);
        }
        ksort($edges);

        return $edges;
    }

    /** @return list<Hit> raw violations, before the explicit ratchet baseline */
    public function scan(): array
    {
        $hits = $this->manifestViolations();
        $production = $this->edges();
        $development = $this->edges(tests: true);

        foreach ($this->files() as $file => ['owner' => $owner, 'tests' => $tests, 'source' => $source]) {
            $analysis = self::$analysed[sha1($file."\0".$source)] ??= self::analyse($source, $file);
            $allowed = $tests ? $development[$owner] : $production[$owner];

            foreach ($analysis['references'] as $reference) {
                $fqcn = $reference['target_fqcn'];
                $target = $this->namespaceOwner($fqcn);

                if ($target === null || $target === $owner) {
                    continue;
                }

                if (ApiSurface::isInternal($fqcn)) {
                    $hits[] = self::hit('2', $owner, $file, $reference['line'], "foreign Internal type {$fqcn} of {$target}", $reference);
                } elseif (! $this->isPublic($fqcn)) {
                    $hits[] = self::hit('2', $owner, $file, $reference['line'], "type {$fqcn} of {$target} is not #[Api]/#[Spi]", $reference);
                }

                if (! in_array($target, $allowed, true)) {
                    $suggested = isset($this->nodes[$owner]['data']['suggest'][self::packageName($target)]);
                    $hits[] = self::hit($suggested ? '4' : '1', $owner, $file, $reference['line'], "{$fqcn} of {$target} is not in ".($tests ? 'require + require-dev' : 'require').($suggested ? ' (suggest grants no import)' : ''), $reference);
                }
            }

            foreach ($analysis['strings'] as ['value' => $value, 'line' => $line, 'source_class' => $sourceClass]) {
                foreach (array_keys($this->nodes) as $target) {
                    if ($target !== $owner && in_array($value, $this->declaredEntries($target, 'plugin-ids'), true) && ! self::compositionOrFixture($file)) {
                        $hits[] = self::hit('6', $owner, $file, $line, "plugin id {$value} belongs to {$target}", [
                            'target_fqcn' => $value, 'kind' => 'plugin-id', 'line' => $line, 'source_class' => $sourceClass,
                        ]);
                    }
                }
            }

            foreach ($analysis['components'] as ['id' => $id, 'line' => $line]) {
                if ($id === '') {
                    $hits[] = self::hit('5', $owner, $file, $line, 'dependsOn must list component ids as string literals');

                    continue;
                }

                $target = $this->componentOwner($id);

                if ($target === null || ($target !== $owner && $target !== 'core' && ! in_array($target, $production[$owner], true))) {
                    $hits[] = self::hit('5', $owner, $file, $line, "dependsOn component {$id} is not owned by core, {$owner}, or a required owner");
                }
            }
        }

        return $hits;
    }

    /**
     * @param  list<Allowance>  $allowlist
     * @return list<string> diagnostics always name the rule, owner, file and line
     */
    public function violations(array $allowlist = []): array
    {
        $hits = $this->scan();
        $remaining = [];

        foreach ($allowlist as $index => $entry) {
            $key = self::identity($entry);
            $entry['occurrences'] ??= 1;

            if (trim($entry['reason']) === '' || trim($entry['removal']) === '' || isset($remaining[$key])
                || $entry['occurrences'] < 1
                || ! in_array($entry['kind'], ['import', 'string-fqcn', 'plugin-id'], true)
                || $entry['target_fqcn'] === '' || ! isset($this->nodes[$entry['owner']])) {
                $hits[] = self::hit('2', $entry['owner'], 'tests/Arch/package-graph-allowlist.php', $index + 1, 'invalid or duplicate allowlist identity '.$key);

                continue;
            }
            $remaining[$key] = $entry;
        }
        $out = [];

        foreach ($hits as $hit) {
            $key = self::identity($hit);

            $ratchetable = match ($hit['rule']) {
                'PKG-GRAPH-1' => $hit['kind'] !== 'graph' && ! ApiSurface::isInternal($hit['target_fqcn']),
                'PKG-GRAPH-2' => ApiSurface::isInternal($hit['target_fqcn']),
                'PKG-GRAPH-6' => $hit['kind'] === 'plugin-id',
                default => false,
            };

            if ($ratchetable && isset($remaining[$key]) && $remaining[$key]['occurrences'] > 0) {
                $remaining[$key]['occurrences']--;

                continue;
            }
            $out[] = self::diagnostic($hit);
        }

        foreach ($remaining as $entry) {
            if ($entry['occurrences'] > 0) {
                $out[] = self::diagnostic(self::hit('2', $entry['owner'], $entry['source_file'], 1, 'stale allowlist identity '.self::identity($entry)." ({$entry['occurrences']} unmatched occurrences)"));
            }
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * @param  list<string>  $namespaces
     * @param  list<string>  $paths
     * @param  list<string>  $directories
     */
    private function addNode(string $owner, array $namespaces, array $paths, array $directories): void
    {
        $manifest = substr($directories[0], strlen($this->catalogue->root) + 1).'/composer.json';
        $source = $this->overlay[$manifest] ?? (is_file($this->catalogue->root.'/'.$manifest) ? (string) file_get_contents($this->catalogue->root.'/'.$manifest) : null);

        if ($source === null) {
            throw new InvalidArgumentException("Owner {$owner} has no package manifest");
        }
        $data = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
        $this->nodes[$owner] = compact('namespaces', 'paths', 'directories', 'manifest', 'source', 'data');
    }

    /** @return array<string, array{owner: string, tests: bool, source: string}> */
    private function files(): array
    {
        $files = [];

        foreach ($this->nodes as $owner => $node) {
            $roots = [];

            foreach ($node['paths'] as $path) {
                if (in_array(basename($path), ['src', 'routes', 'database', 'config', 'bin'], true)) {
                    $roots[$path] = false;
                }
            }

            foreach ($node['directories'] as $directory) {
                $roots[substr($directory, strlen($this->catalogue->root) + 1).'/tests'] = true;
            }

            foreach ($roots as $path => $tests) {
                $absolute = $this->catalogue->root.'/'.$path;

                foreach (is_dir($absolute) ? OwnersCatalogue::phpFiles($absolute) : [] as $file) {
                    $relative = substr($file, strlen($this->catalogue->root) + 1);
                    $files[$relative] = ['owner' => $owner, 'tests' => $tests, 'source' => $this->overlay[$relative] ?? (string) file_get_contents($file)];
                }

                foreach ($this->overlay as $relative => $source) {
                    if (str_starts_with($relative, $path.'/') && str_ends_with($relative, '.php')) {
                        $files[$relative] = compact('owner', 'tests', 'source');
                    }
                }
            }

            foreach ($node['data']['autoload']['files'] ?? [] as $autoload) {
                $relative = dirname($node['manifest']).'/'.$autoload;
                $absolute = $this->catalogue->root.'/'.$relative;
                $source = $this->overlay[$relative] ?? (is_file($absolute) ? (string) file_get_contents($absolute) : null);

                if ($source === null) {
                    throw new InvalidArgumentException("Missing shipped autoload file {$relative}");
                }
                $files[$relative] = ['owner' => $owner, 'tests' => false, 'source' => $source];
            }
        }
        ksort($files);

        return $files;
    }

    /** @return Source */
    private static function analyse(string $source, string $file): array
    {
        $ast = (new NodeTraverser(new NameResolver))->traverse((new ParserFactory)->createForHostVersion()->parse($source) ?? []);
        $strings = [];
        $classes = (new NodeFinder)->findInstanceOf($ast, Node\Stmt\ClassLike::class);

        foreach (OwnershipGuards::stringLiterals($ast) as $string) {
            $sourceClass = '';

            foreach ($classes as $class) {
                if ($class->getStartFilePos() <= $string->getStartFilePos() && $class->getEndFilePos() >= $string->getEndFilePos()) {
                    $sourceClass = $class->namespacedName?->toString() ?? '{anonymous}';
                }
            }
            $strings[] = ['value' => $string->value, 'line' => $string->getStartLine(), 'source_class' => $sourceClass];
        }
        $components = [];
        $compiledReplay = null;

        if ($file === 'packages/core/src/Schema/Testing/SchemaTesting.php') {
            foreach ($classes as $class) {
                if ($class->namespacedName?->toString() === 'Chatom\\Schema\\Testing\\SchemaTesting') {
                    $compiledReplay = $class->getMethod('compile');
                }
            }
        }

        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $method) {
            if ($method->name->toString() === 'dependsOn') {
                foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Node\Stmt\Return_::class) as $return) {
                    if (! $return->expr instanceof Node\Expr\Array_) {
                        $expression = $return->expr;
                        // This test factory replays dependencies from an already compiled schema. It
                        // declares no new dependency; every concrete component must remain literal.
                        $replay = $compiledReplay !== null
                            && $return->getStartFilePos() >= $compiledReplay->getStartFilePos()
                            && $return->getEndFilePos() <= $compiledReplay->getEndFilePos()
                            && $expression instanceof Node\Expr\ArrayDimFetch
                            && $expression->var instanceof Node\Expr\PropertyFetch
                            && $expression->var->var instanceof Node\Expr\Variable
                            && $expression->var->var->name === 'this'
                            && $expression->var->name instanceof Node\Identifier
                            && $expression->var->name->toString() === 'definition'
                            && $expression->dim instanceof Node\Scalar\String_
                            && $expression->dim->value === 'depends_on';

                        if (! $replay) {
                            $components[] = ['id' => '', 'line' => $return->getStartLine()];
                        }

                        continue;
                    }

                    foreach ($return->expr->items as $item) {
                        if ($item?->value instanceof Node\Scalar\String_) {
                            $components[] = ['id' => $item->value->value, 'line' => $item->value->getStartLine()];
                        } elseif ($item !== null) {
                            // A constant, spread or call could name a component the rule cannot see.
                            $components[] = ['id' => '', 'line' => $item->value->getStartLine()];
                        }
                    }
                }
            }
        }

        return ['references' => OwnershipGuards::classReferences($ast), 'strings' => $strings, 'components' => $components];
    }

    /** @return list<Hit> */
    private function manifestViolations(): array
    {
        $hits = [];

        foreach ($this->nodes as $owner => $node) {
            foreach (array_keys($node['data']['require'] ?? []) as $package) {
                $line = substr_count(substr($node['source'], 0, (int) strpos($node['source'], '"'.$package.'"')), "\n") + 1;

                if ($owner === 'core' && str_starts_with($package, 'axiomasoft/chatom')) {
                    $hits[] = self::hit('3', $owner, $node['manifest'], $line, "core requires {$package}");
                }

                if (str_starts_with($package, 'axiomasoft/chatom') && $this->packageOwner($package) === null) {
                    $hits[] = self::hit('1', $owner, $node['manifest'], $line, "required package {$package} has no catalogue owner");
                }
            }
        }
        $edges = $this->edges();
        $visited = [];
        $active = [];
        $visit = function (string $owner) use (&$visit, &$hits, &$visited, &$active, $edges): void {
            $active[$owner] = true;

            foreach ($edges[$owner] as $target) {
                if (isset($active[$target])) {
                    $cycle = array_slice(array_keys($active), (int) array_search($target, array_keys($active), true));
                    $hits[] = self::hit('3', $target, $this->nodes[$target]['manifest'], 1, 'dependency cycle: '.implode(' -> ', [...$cycle, $target]));
                } elseif (! isset($visited[$target])) {
                    $visit($target);
                }
            }
            unset($active[$owner]);
            $visited[$owner] = true;
        };

        foreach (array_keys($edges) as $owner) {
            if (! isset($visited[$owner])) {
                $visit($owner);
            }
        }

        return $hits;
    }

    private function namespaceOwner(string $fqcn): ?string
    {
        foreach ($this->namespaces as $prefix => $owner) {
            if (str_starts_with(strtolower($fqcn), strtolower($prefix))) {
                return $owner;
            }
        }

        return null;
    }

    private function componentOwner(string $id): ?string
    {
        foreach (array_keys($this->nodes) as $owner) {
            if (in_array($id, $this->declaredEntries($owner, 'schema-components'), true)) {
                return $owner;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function declaredEntries(string $owner, string $category): array
    {
        return isset($this->declared[$owner]) ? $this->declared[$owner][$category] ?? [] : $this->catalogue->category($owner, $category);
    }

    private function packageOwner(string $package): ?string
    {
        foreach ($this->nodes as $owner => $node) {
            // An owner an overlay manifest introduces keeps the Composer name of that manifest.
            $name = isset($this->declared[$owner]) && is_string($node['data']['name'] ?? null) ? $node['data']['name'] : self::packageName($owner);

            if ($package === $name) {
                return $owner;
            }
        }

        return null;
    }

    private static function packageName(string $owner): string
    {
        return $owner === 'core' ? 'axiomasoft/chatom' : 'axiomasoft/chatom-'.$owner;
    }

    private function isPublic(string $fqcn): bool
    {
        return $this->publicTypes[$fqcn] ??= (class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn))
            && $this->surface->classify($fqcn)['layer'] !== 'none';
    }

    private static function compositionOrFixture(string $file): bool
    {
        return str_contains('/'.$file, '/tests/Integration/Composition/')
            || (preg_match('#/(?:fixtures|Fixtures)/#', '/'.$file) === 1 && ! str_contains('/'.$file, '/Fixtures/Packages/'));
    }

    /** @param array<string, mixed> $record */
    private static function identity(array $record): string
    {
        return json_encode(array_map(static fn (string $key): mixed => $record[$key], ['source_file', 'source_class', 'target_fqcn', 'kind', 'owner']), JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array{target_fqcn: string, kind: string, line: int, source_class: string}|null  $reference
     * @return Hit
     */
    private static function hit(string $rule, string $owner, string $file, int $line, string $detail, ?array $reference = null): array
    {
        return ['rule' => 'PKG-GRAPH-'.$rule, 'owner' => $owner, 'source_file' => $file, 'line' => $line,
            'source_class' => $reference['source_class'] ?? '', 'target_fqcn' => $reference['target_fqcn'] ?? '',
            'kind' => $reference['kind'] ?? 'graph', 'detail' => $detail];
    }

    /** @param Hit $hit */
    private static function diagnostic(array $hit): string
    {
        return "{$hit['rule']} owner={$hit['owner']} {$hit['source_file']}:{$hit['line']} {$hit['detail']}";
    }
}
