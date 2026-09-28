<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use FilesystemIterator;
use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Static rules adapted from plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P00/scripts/surface-catalog.php.
 * Ownership checks declarations, not reads/imports. Runtime tables/routes are supplied by Testbench.
 *
 * @phpstan-type Fact array{kind:string, object:string, found_in:string}
 * @phpstan-type Violation array{kind:string, object:string, found_in:string, declared_by:string}
 */
final class OwnershipRegistry
{
    /** @var list<Fact> */
    private array $facts = [];

    /** @var list<array{kind:string, at:string}> */
    private array $unresolved = [];

    /**
     * @param  array<string, array<string, list<string>>>  $declarations
     * @param  array<string, list<string>>  $allowed
     */
    private function __construct(private readonly string $root, private readonly array $declarations, private readonly array $allowed) {}

    public static function fromRoot(string $root): self
    {
        $root = rtrim($root, '/');
        $declarations = [];
        foreach (glob($root.'/packages/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $manifest = $directory.'/composer.json';

            if (! is_file($manifest)) {
                throw new InvalidArgumentException('Missing package manifest in '.$directory);
            }
            $data = self::json($manifest);
            $package = basename(dirname($manifest));
            $owns = $data['extra']['chatom']['owns'] ?? null;

            if ($owns === null) {
                if ($package === 'full') {
                    continue;
                }

                throw new InvalidArgumentException('Missing extra.chatom.owns in '.$manifest);
            }
            foreach ($owns as $kind => $patterns) {
                if (! in_array($kind, ['namespaces', 'tables', 'config', 'publish-tags', 'commands', 'routes', 'event-types', 'npm'], true)
                    || ! is_array($patterns) || ! array_is_list($patterns)) {
                    throw new InvalidArgumentException('Invalid ownership category in '.$manifest);
                }
                foreach ($patterns as $pattern) {
                    // The manifest contract supports literals and one trailing suffix wildcard.
                    if (! is_string($pattern) || $pattern === '' || substr_count($pattern, '*') > 1 || str_contains(rtrim($pattern, '*'), '*')) {
                        throw new InvalidArgumentException('Invalid ownership pattern in '.$manifest);
                    }
                }
            }
            $declarations[$package] = $owns;
        }
        $allowed = is_file($root.'/composer.json') ? (self::json($root.'/composer.json')['extra']['chatom']['unowned_allowed'] ?? []) : [];
        $registry = new self($root, $declarations, $allowed);
        $registry->scan();

        return $registry;
    }

    /** @return array<string, array<string, list<string>>> */
    public function declarations(): array
    {
        return $this->declarations;
    }

    /** @return list<Fact> */
    public function facts(): array
    {
        return self::sortedUnique($this->facts);
    }

    /** @param list<Fact> $facts */
    public function addRuntimeFacts(array $facts): void
    {
        $this->facts = array_merge($this->facts, $facts);
    }

    /** @return list<array{kind:string, at:string}> */
    public function unresolved(): array
    {
        return self::sortedUnique($this->unresolved);
    }

    /** @return list<Violation> */
    public function violations(): array
    {
        $violations = [];
        foreach ($this->facts() as $fact) {
            $owners = $this->owners($fact['kind'], $fact['object']);

            if ($owners === [] && $this->isAllowed($fact['kind'], $fact['object'])) {
                continue;
            }

            if (count($owners) !== 1 || $owners[0] !== $fact['found_in']) {
                $violations[] = $fact + ['declared_by' => implode('|', $owners) ?: '-'];
            }
        }

        return self::sortedUnique($violations);
    }

    /** @return list<Violation> */
    public function overlaps(): array
    {
        $patterns = [];
        $overlaps = [];
        foreach ($this->declarations as $package => $kinds) {
            foreach ($kinds as $kind => $entries) {
                foreach ($entries as $pattern) {
                    foreach ($patterns[$kind] ?? [] as [$other, $previous]) {
                        if ($other !== $package && self::intersects($kind, $pattern, $previous)) {
                            $overlaps[] = ['kind' => $kind, 'object' => $previous.' <> '.$pattern, 'found_in' => $package, 'declared_by' => $other];
                        }
                    }
                    $patterns[$kind][] = [$package, $pattern];
                }
            }
        }

        return self::sortedUnique($overlaps);
    }

    /** @param array{schema:string, unresolved_count:int, violations:list<Violation>} $baseline */
    public function compare(array $baseline): OwnershipReport
    {
        if (($baseline['schema'] ?? '') !== 'chatom-ownership-baseline/v1'
            || ! isset($baseline['violations'], $baseline['unresolved_count'])
            || ! is_array($baseline['violations']) || ! array_is_list($baseline['violations'])
            || ! is_int($baseline['unresolved_count']) || $baseline['unresolved_count'] < 0) {
            throw new InvalidArgumentException('Invalid ownership baseline');
        }
        foreach ($baseline['violations'] as $violation) {
            $keys = array_keys($violation);
            sort($keys);

            if ($keys !== ['declared_by', 'found_in', 'kind', 'object'] || count(array_filter($violation, 'is_string')) !== 4) {
                throw new InvalidArgumentException('Invalid ownership baseline violation');
            }
        }
        $actual = $this->violations();
        $expected = self::sortedUnique($baseline['violations']);
        $key = static fn (array $row): string => json_encode([$row['kind'], $row['object'], $row['found_in'], $row['declared_by']], JSON_THROW_ON_ERROR);
        $actualKeys = array_map($key, $actual);
        $expectedKeys = array_map($key, $expected);

        return new OwnershipReport(
            new: array_values(array_filter($actual, static fn (array $row): bool => ! in_array($key($row), $expectedKeys, true))),
            stale: array_values(array_filter($expected, static fn (array $row): bool => ! in_array($key($row), $actualKeys, true))),
            overlaps: $this->overlaps(),
            unresolvedDelta: max(0, count($this->unresolved()) - $baseline['unresolved_count']),
            unresolved: $this->unresolved(),
        );
    }

    /** @return array{schema:string, unresolved_count:int, violations:list<Violation>} */
    public function baseline(): array
    {
        return ['schema' => 'chatom-ownership-baseline/v1', 'unresolved_count' => count($this->unresolved()), 'violations' => $this->violations()];
    }

    public static function baselineWriteAllowed(string $ci): bool
    {
        return in_array(strtolower(trim($ci)), ['', '0', 'false'], true);
    }

    private function scan(): void
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        foreach (array_keys($this->declarations) as $package) {
            $base = $this->root.'/packages/'.$package;
            foreach (glob($base.'/config/*.php') ?: [] as $file) {
                $this->fact('config', basename($file, '.php'), $package);
            }
            foreach (self::phpFiles($base.'/src') as $file) {
                $traverser = new NodeTraverser(new NameResolver);
                $ast = $traverser->traverse($parser->parse((string) file_get_contents($file)) ?? []);
                foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $type) {
                    if ($type->name !== null && isset($type->namespacedName)) {
                        $this->fact('namespace', $type->namespacedName->toString(), $package);
                    }
                }
                foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                    if (! $call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
                        continue;
                    }
                    $kind = match ($call->name->toString()) {
                        'mergeConfigFrom' => 'config', 'publishes', 'publishesMigrations' => 'publish-tags', default => null,
                    };

                    if ($kind !== null) {
                        $value = self::argument($call->getArgs(), 1, $kind === 'config' ? 'key' : 'groups');
                        $values = $value instanceof Node\Expr\Array_ ? array_map(static fn ($item) => $item?->value, $value->items) : [$value];
                        foreach ($values as $node) {
                            $this->literalFact($kind, $node, $package, $file, $call->getStartLine());
                        }
                    }
                }
                foreach ($finder->findInstanceOf($ast, Node\Stmt\Property::class) as $property) {
                    foreach ($property->props as $prop) {
                        if ($prop->name->toString() === 'signature') {
                            $this->literalFact('commands', $prop->default, $package, $file, $prop->getStartLine());
                        }
                    }
                }
                foreach ($finder->findInstanceOf($ast, Node\Attribute::class) as $attribute) {
                    if ($attribute->name->getLast() === 'AsCommand') {
                        $this->literalFact('commands', self::argument($attribute->args, 0, 'name'), $package, $file, $attribute->getStartLine());
                    }
                }
            }
            foreach (glob($base.'/resources/contracts/events/*.json') ?: [] as $file) {
                $name = basename($file, '.json');

                // envelope.json is the shared envelope schema, not an event type.
                if ($name !== 'envelope') {
                    $parts = explode('-', $name, 2);
                    $this->fact('event-types', implode('.', [$parts[0], str_replace('-', '_', $parts[1] ?? '')]), $package);
                }
            }
        }
        foreach (array_merge(glob($this->root.'/packages/*/package.json') ?: [], glob($this->root.'/apps/*/package.json') ?: []) as $manifest) {
            $name = self::json($manifest)['name'] ?? null;

            if (! is_string($name) || $name === '') {
                throw new InvalidArgumentException('Missing npm name in '.$manifest);
            }
            $package = str_starts_with($manifest, $this->root.'/packages/') ? basename(dirname($manifest)) : '-';
            $this->fact('npm', $name, $package);
        }
    }

    private function literalFact(string $kind, ?Node $value, string $package, string $file, int $line): void
    {
        if (! $value instanceof Node\Scalar\String_) {
            $this->unresolved[] = ['kind' => $kind, 'at' => substr($file, strlen($this->root) + 1).':'.$line];

            return;
        }
        $object = $kind === 'commands' ? preg_split('/\s+/', trim($value->value))[0] : $value->value;
        $this->fact($kind, $object, $package);
    }

    private function fact(string $kind, string $object, string $package): void
    {
        $this->facts[] = ['kind' => $kind, 'object' => $object, 'found_in' => $package];
    }

    /** @return list<string> */
    private function owners(string $kind, string $object): array
    {
        $owners = [];
        $longest = -1;
        foreach ($this->declarations as $package => $kinds) {
            foreach ($kinds[$kind === 'namespace' ? 'namespaces' : $kind] ?? [] as $pattern) {
                if (! self::matches($kind, $pattern, $object)) {
                    continue;
                }
                $length = strlen(rtrim($pattern, '*'));

                if ($length > $longest) {
                    $owners = [];
                    $longest = $length;
                }

                if ($length === $longest) {
                    $owners[] = $package;
                }
            }
        }
        $owners = array_values(array_unique($owners));
        sort($owners);

        return $owners;
    }

    private function isAllowed(string $kind, string $object): bool
    {
        foreach ($this->allowed[$kind] ?? [] as $pattern) {
            if (self::matches($kind, $pattern, $object)) {
                return true;
            }
        }

        return false;
    }

    private static function matches(string $kind, string $pattern, string $object): bool
    {
        return str_ends_with($pattern, '*') || (in_array($kind, ['namespace', 'namespaces'], true) && str_ends_with($pattern, '\\'))
            ? str_starts_with($object, rtrim($pattern, '*')) : $object === $pattern;
    }

    private static function intersects(string $kind, string $a, string $b): bool
    {
        // Nested namespace prefixes are intentional (D-P01-06). Other surfaces reject glob collisions.
        if ($kind === 'namespaces') {
            return rtrim($a, '*') === rtrim($b, '*');
        }

        return self::matches($kind, $a, rtrim($b, '*')) || self::matches($kind, $b, rtrim($a, '*'));
    }

    /** @param list<Node\Arg> $args */
    private static function argument(array $args, int $position, string $name): ?Node
    {
        foreach ($args as $arg) {
            if ($arg->name?->toString() === $name) {
                return $arg->value;
            }
        }

        return isset($args[$position]) && $args[$position]->name === null ? $args[$position]->value : null;
    }

    /** @return list<string> */
    private static function phpFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /** @return array<string, mixed> */
    private static function json(string $path): array
    {
        return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @template T of array
     * @param  list<T>  $rows
     * @return list<T>
     */
    private static function sortedUnique(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $unique[json_encode($row, JSON_THROW_ON_ERROR)] = $row;
        }
        ksort($unique, SORT_STRING);

        return array_values($unique);
    }
}
