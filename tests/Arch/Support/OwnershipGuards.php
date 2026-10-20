<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use Chatom\Tests\Support\Bootstrap\ProviderLifecycleRules;
use FilesystemIterator;
use InvalidArgumentException;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Logical-owner guards over every PHP file the ownership catalogue declares (src, routes and database roots of each
 * owner but testkit, a separate dev distribution), plus an optional overlay: repository-relative paths with sources
 * that are scanned as if they were in the tree, so a negative control injects one violation into the real tree
 * without touching it (O3.4, p3-relocation#negative-controls). Each hit names its guard:
 *
 * - `import`: a class name (use, new, static call, type, instanceof, attribute) of a module owner in a file of core
 *   (core → module) or of another module (module ↔ module);
 * - `string-fqcn`: a string literal naming a class of such an owner (`'Chatom\Forum\…'`, `class_exists(…)`);
 * - `plugin-id`, `config-root`: a string literal equal to another module's plugin id, or one of its config roots or a
 *   key under it;
 * - `table`: a literal table name given to a query/schema method (`table`, `from`, `join`, `setTable`, `create`, …)
 *   that another module owns; in a schema step also a create/alter/drop of a table any other owner owns;
 * - `route`: a route name in an owner's routes files, composed with its name groups, outside the owner's route globs;
 * - `classmap`: a FQCN declared twice, or declared in a file of another owner than its namespace's;
 * - `provider`: a module service provider that breaks ProviderLifecycleRules (D8).
 *
 * @phpstan-type Hit array{guard: string, file: string, detail: string}
 */
final class OwnershipGuards
{
    /** Methods whose first argument names a table. */
    private const array TABLE_METHODS = ['table', 'from', 'join', 'leftJoin', 'rightJoin', 'crossJoin', 'setTable', 'create', 'drop', 'dropIfExists', 'hasTable', 'hasColumn', 'rename'];

    /** Of those, the ones that change a table: a schema step may run them on its own tables only. */
    private const array ALTER_METHODS = ['table', 'create', 'drop', 'dropIfExists', 'rename'];

    /** Owners whose files are not scanned: the dev distribution may use any owner. */
    private const array UNSCANNED_OWNERS = ['testkit'];

    /** Core loads module and endpoint route files inside its `chatom.` name group. */
    private const string ROUTE_NAME_PREFIX = 'chatom.';

    /** @var list<Hit> */
    private array $hits = [];

    /** @var array<string, array{hits: list<Hit>, declared: list<string>}> per path, owner and source digest */
    private static array $analysed = [];

    /** @var array<string, string> owner => namespace prefixes, longest first */
    private array $namespaces = [];

    private function __construct(private readonly OwnersCatalogue $catalogue) {}

    /**
     * Every hit in the declared tree with the overlay applied, sorted.
     *
     * @param  array<string, string>  $overlay  repository-relative path => source (added, or replacing a file)
     * @return list<Hit>
     */
    public static function scan(OwnersCatalogue $catalogue, array $overlay = []): array
    {
        $guards = new self($catalogue);

        return $guards->run($guards->files($overlay), array_keys($overlay));
    }

    /**
     * The overlay of a fixture directory: every file under it, by its path relative to that directory.
     *
     * @return array<string, string>
     */
    public static function overlay(string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * @param  array<string, string>  $overlay
     * @return array<string, array{owner: string, source: string}> repository-relative path => owner and source
     */
    private function files(array $overlay): array
    {
        $files = [];

        foreach (['src', 'routes', 'database'] as $directory) {
            foreach ($this->catalogue->directories($directory) as $unit => $path) {
                $owner = $this->catalogue->ownerOfUnit($unit);

                foreach (in_array($owner, self::UNSCANNED_OWNERS, true) ? [] : OwnersCatalogue::phpFiles($path) as $file) {
                    $files[substr($file, strlen($this->catalogue->root) + 1)] = ['owner' => $owner, 'source' => (string) file_get_contents($file)];
                }
            }
        }

        foreach ($overlay as $path => $source) {
            if (! str_ends_with($path, '.php')) {
                continue;
            }
            $owner = $this->catalogue->ownerOfPath($this->catalogue->root.'/'.$path)
                ?? throw new InvalidArgumentException("Overlay file {$path} lies outside every declared owner path");
            $files[$path] = ['owner' => $owner, 'source' => $source];
        }
        ksort($files);

        return $files;
    }

    /**
     * @param  array<string, array{owner: string, source: string}>  $files
     * @param  list<string>  $overlaidPaths
     * @return list<Hit>
     */
    private function run(array $files, array $overlaidPaths): array
    {
        foreach ($this->catalogue->owners() as $owner) {
            foreach ($this->catalogue->category($owner, 'namespaces') as $prefix) {
                $this->namespaces[$prefix] = $owner;
            }
        }
        uksort($this->namespaces, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

        $parser = (new ParserFactory)->createForHostVersion();
        $declared = [];

        foreach ($files as $path => ['owner' => $owner, 'source' => $source]) {
            // A file's hits depend only on its path, owner and source: repeated scans (one per negative control) parse
            // the overlay alone.
            $key = $this->catalogue->root."\0".$path."\0".$owner."\0".sha1($source);
            self::$analysed[$key] ??= $this->analyse($parser, $path, $owner, $source);
            array_push($this->hits, ...self::$analysed[$key]['hits']);

            foreach (self::$analysed[$key]['declared'] as $fqcn) {
                $declared[$fqcn][] = $path;
            }
        }

        foreach ($declared as $fqcn => $paths) {
            if (count($paths) > 1) {
                $duplicates = array_intersect($paths, $overlaidPaths) ?: array_slice($paths, 1);

                foreach ($duplicates as $path) {
                    $this->hit('classmap', $path, "{$fqcn} is declared twice: ".implode(', ', $paths));
                }
            }
        }

        $hits = array_map(static fn (array $hit): string => json_encode($hit, JSON_THROW_ON_ERROR), $this->hits);
        $hits = array_values(array_unique($hits));
        sort($hits);

        /** @var list<Hit> */
        return array_map(static fn (string $hit): array => json_decode($hit, true, flags: JSON_THROW_ON_ERROR), $hits);
    }

    /** @return array{hits: list<Hit>, declared: list<string>} */
    private function analyse(Parser $parser, string $path, string $owner, string $source): array
    {
        $outer = $this->hits;
        $this->hits = [];
        $declared = [];
        $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse($source) ?? []);
        $this->imports($ast, $path, $owner);
        $this->strings($ast, $path, $owner);
        $this->tables($ast, $path, $owner);

        if (str_contains($path, '/routes/')) {
            $this->routes($ast, $path, $owner);
        }

        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $type) {
            if ($type->namespacedName === null) {
                continue;
            }
            $fqcn = $type->namespacedName->toString();
            $declared[] = $fqcn;
            $namespaceOwner = $this->namespaceOwner($fqcn);

            if (str_contains($path, '/src/') && $namespaceOwner !== null && $namespaceOwner !== $owner) {
                $this->hit('classmap', $path, "declares {$fqcn} of owner {$namespaceOwner} in a file of {$owner}");
            }

            if ($type instanceof Node\Stmt\Class_ && $this->isModule($owner) && $type->extends?->getLast() === 'ServiceProvider') {
                foreach (ProviderLifecycleRules::violations($source) as $violation) {
                    $this->hit('provider', $path, $violation);
                }
            }
        }
        $hits = $this->hits;
        $this->hits = $outer;

        return ['hits' => $hits, 'declared' => $declared];
    }

    /** @param array<Node> $ast */
    private function imports(array $ast, string $path, string $owner): void
    {
        foreach (self::classReferences($ast) as $reference) {
            if ($reference['kind'] !== 'import') {
                continue;
            }
            $fqcn = $reference['target_fqcn'];
            $target = $this->namespaceOwner($fqcn);

            if ($target !== null && $target !== $owner && $this->isModule($target)) {
                $this->hit('import', $path, ($owner === 'core' ? 'core imports module ' : "module {$owner} imports sibling ").$target.': '.$fqcn);
            }
        }
    }

    /**
     * Resolved imports, class expressions/types and literal class names, shared by ownership and package gates.
     * The AST must have been traversed by NameResolver. Namespace imports remain references even when unused.
     *
     * @param  array<Node>  $ast
     * @return list<array{target_fqcn: string, kind: string, line: int, source_class: string}>
     */
    public static function classReferences(array $ast): array
    {
        $names = [];

        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\Use_::class) as $use) {
            foreach ($use->uses as $item) {
                $names[] = [$item->name->toString(), $item, 'import'];
            }
        }

        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\GroupUse::class) as $group) {
            foreach ($group->uses as $item) {
                $names[] = [$group->prefix->toString().'\\'.$item->name->toString(), $item, 'import'];
            }
        }

        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Name::class) as $name) {
            $resolved = $name->getAttribute('resolvedName');

            if ($resolved instanceof Node\Name) {
                $names[] = [$resolved->toString(), $name, 'import'];
            } elseif ($name instanceof Node\Name\FullyQualified) {
                $names[] = [$name->toString(), $name, 'import'];
            }
        }

        foreach (self::stringLiterals($ast) as $string) {
            $fqcn = ltrim($string->value, '\\');

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+$/D', $fqcn) === 1) {
                $names[] = [$fqcn, $string, 'string-fqcn'];
            }
        }

        $classes = (new NodeFinder)->findInstanceOf($ast, Node\Stmt\ClassLike::class);
        $references = [];

        foreach ($names as [$fqcn, $node, $kind]) {
            $sourceClass = '';

            foreach ($classes as $class) {
                if ($class->getStartFilePos() <= $node->getStartFilePos() && $class->getEndFilePos() >= $node->getEndFilePos()) {
                    $sourceClass = $class->namespacedName?->toString() ?? '{anonymous}';
                }
            }
            $reference = ['target_fqcn' => $fqcn, 'kind' => $kind, 'line' => $node->getStartLine(), 'source_class' => $sourceClass];
            $references[json_encode($reference, JSON_THROW_ON_ERROR)] = $reference;
        }

        return array_values($references);
    }

    /**
     * @param  array<Node>  $ast
     * @return list<Node\Scalar\String_>
     */
    public static function stringLiterals(array $ast): array
    {
        return (new NodeFinder)->findInstanceOf($ast, Node\Scalar\String_::class);
    }

    /** @param array<Node> $ast */
    private function strings(array $ast, string $path, string $owner): void
    {
        foreach (self::stringLiterals($ast) as $string) {
            $value = $string->value;
            $class = ltrim($value, '\\');

            if (preg_match('/^Chatom\\\\[A-Za-z]/', $class) === 1) {
                $target = $this->namespaceOwner($class);

                if ($target !== null && $target !== $owner && $this->isModule($target)) {
                    $this->hit('string-fqcn', $path, "names {$target} class {$class}");
                }
            }

            foreach ($this->catalogue->owners() as $target) {
                if ($target === $owner || ! $this->isModule($target)) {
                    continue;
                }

                if (in_array($value, $this->catalogue->category($target, 'plugin-ids'), true)) {
                    $this->hit('plugin-id', $path, "names plugin id {$value} of {$target}");
                }

                foreach ($this->catalogue->category($target, 'config') as $root) {
                    if ($value === $root || str_starts_with($value, $root.'.')) {
                        $this->hit('config-root', $path, "reads config {$value} of {$target}");
                    }
                }
            }
        }
    }

    /** @param array<Node> $ast */
    private function tables(array $ast, string $path, string $owner): void
    {
        $step = str_contains($path, '/Schema/Steps/');
        $calls = [
            ...(new NodeFinder)->findInstanceOf($ast, Node\Expr\MethodCall::class),
            ...(new NodeFinder)->findInstanceOf($ast, Node\Expr\NullsafeMethodCall::class),
            ...(new NodeFinder)->findInstanceOf($ast, Node\Expr\StaticCall::class),
        ];

        foreach ($calls as $call) {
            if (! $call->name instanceof Node\Identifier || $call->isFirstClassCallable() || ! in_array($call->name->toString(), self::TABLE_METHODS, true)) {
                continue;
            }
            $argument = $call->getArgs()[0]->value ?? null;

            if ($argument instanceof Node\Scalar\String_) {
                $this->table($argument->value, $path, $owner, false);
            }

            // A schema step that creates, alters or drops a table through the schema builder: `$schema->table(...)`,
            // `Schema::create(...)`, with the name literal or resolved as `$space->table('logical')`.
            // `table($logical)` alone only resolves a name (SpaceSchema::table); with a blueprint callback it alters.
            $alters = in_array($call->name->toString(), self::ALTER_METHODS, true) && ($call->name->toString() !== 'table' || count($call->getArgs()) >= 2);

            if ($step && $alters && self::isSchemaBuilder($call)) {
                $inner = $argument instanceof Node\Expr\MethodCall && $argument->name instanceof Node\Identifier && $argument->name->toString() === 'table'
                    ? ($argument->getArgs()[0]->value ?? null) : $argument;

                if ($inner instanceof Node\Scalar\String_) {
                    $this->table($inner->value, $path, $owner, true);
                }
            }
        }

        foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\Property::class) as $property) {
            foreach ($property->props as $prop) {
                if ($prop->name->toString() === 'table' && $prop->default instanceof Node\Scalar\String_) {
                    $this->table($prop->default->value, $path, $owner, false);
                }
            }
        }
    }

    /** The receiver is the schema builder: the `Schema` facade or a variable/property named like `$schema`/`$builder`. */
    private static function isSchemaBuilder(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $call): bool
    {
        if ($call instanceof Node\Expr\StaticCall) {
            return $call->class instanceof Node\Name && $call->class->getLast() === 'Schema';
        }
        $receiver = $call->var;
        $name = match (true) {
            $receiver instanceof Node\Expr\Variable && is_string($receiver->name) => $receiver->name,
            $receiver instanceof Node\Expr\PropertyFetch && $receiver->name instanceof Node\Identifier => $receiver->name->toString(),
            $receiver instanceof Node\Expr\MethodCall && $receiver->name instanceof Node\Identifier => $receiver->name->toString(),
            default => '',
        };

        return preg_match('/schema|builder/i', $name) === 1;
    }

    private function table(string $name, string $path, string $owner, bool $alters): void
    {
        $physical = str_starts_with($name, 'chatom_') ? $name : 'chatom_'.$name;
        $target = null;

        foreach ($this->catalogue->owners() as $candidate) {
            foreach ($this->catalogue->category($candidate, 'tables') as $glob) {
                if (fnmatch($glob, $physical) || fnmatch($glob, $name)) {
                    $target = $candidate;
                }
            }
        }

        if ($target === null || $target === $owner) {
            return;
        }

        if ($this->isModule($target)) {
            $this->hit('table', $path, "uses table {$name} of {$target}");
        } elseif ($alters) {
            $this->hit('table', $path, "schema step changes table {$name} of {$target}");
        }
    }

    /** @param array<Node> $ast */
    private function routes(array $ast, string $path, string $owner): void
    {
        $globs = $this->catalogue->category($owner, 'routes');
        $collector = new class extends NodeVisitorAbstract
        {
            /** @var list<string> composed route names, without the core group prefix */
            public array $names = [];

            /** @var list<string> */
            private array $groups = [];

            public function enterNode(Node $node): null
            {
                if (self::isGroup($node)) {
                    $this->groups[] = self::groupName($node);
                }

                if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toString() === 'name'
                    && ($node->getArgs()[0]->value ?? null) instanceof Node\Scalar\String_ && ! str_ends_with($node->getArgs()[0]->value->value, '.')) {
                    $this->names[] = implode('', $this->groups).$node->getArgs()[0]->value->value;
                }

                return null;
            }

            public function leaveNode(Node $node): null
            {
                if (self::isGroup($node)) {
                    array_pop($this->groups);
                }

                return null;
            }

            /** `…->name('x.')->…->group(fn)`: a call chain ending in group() that carries a name prefix. */
            private static function isGroup(Node $node): bool
            {
                return ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall) && $node->name instanceof Node\Identifier
                    && $node->name->toString() === 'group';
            }

            private static function groupName(Node $node): string
            {
                $prefix = '';

                for ($call = $node; $call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\StaticCall; $call = $call instanceof Node\Expr\MethodCall ? $call->var : null) {
                    if ($call->name instanceof Node\Identifier && $call->name->toString() === 'name' && ($call->getArgs()[0]->value ?? null) instanceof Node\Scalar\String_) {
                        $prefix = $call->getArgs()[0]->value->value.$prefix;
                    }
                }

                return $prefix;
            }
        };
        (new NodeTraverser($collector))->traverse($ast);
        foreach ($collector->names as $name) {
            // The file that declares the `chatom.` group composes full names; every other route file is loaded inside it.
            $full = str_starts_with($name, self::ROUTE_NAME_PREFIX) ? $name : self::ROUTE_NAME_PREFIX.$name;
            $matched = array_filter($globs, static fn (string $glob): bool => str_ends_with($glob, '*') ? str_starts_with($full, rtrim($glob, '*')) : $full === $glob);

            if ($matched === []) {
                $this->hit('route', $path, "registers route {$full} outside the routes of {$owner}");
            }
        }
    }

    /**
     * N12: runtime, tests, scripts and CI never read the plan directory, and no fixture tells its maintainer to
     * regenerate it from a plan (the plan is provenance; the owning script or test lives in the repository). PHP reads
     * are file functions, includes and directory iterators whose arguments hold a plan path; shell, JS and CI files may
     * not name a plan path outside a comment; any file may not carry a "regenerate … plan" instruction.
     *
     * @param  array<string, string>  $overlay  repository-relative path => content
     * @return list<array{guard: string, file: string, detail: string}>
     */
    public static function planReferences(string $root, array $overlay = []): array
    {
        $root = rtrim($root, '/');
        $plans = 'plan'.'s';
        $files = [];

        foreach (['tests', 'scripts', '.github', 'packages', 'bench', 'tools'] as $top) {
            if (! is_dir($root.'/'.$top)) {
                continue;
            }

            foreach (new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root.'/'.$top, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $file): bool => ! in_array($file->getFilename(), ['vendor', 'node_modules', 'dist', 'var', 'ownership-violations', '__snapshots__'], true),
            )) as $file) {
                if ($file instanceof SplFileInfo && preg_match('/\.(php|sh|mjs|js|ts|json|ya?ml|neon|xml)$/', $file->getFilename()) === 1) {
                    $files[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        $files = [...$files, ...$overlay];
        unset($files['tests/Arch/Support/OwnershipGuards.php']);
        ksort($files);

        $hits = [];
        // A plan path segment: `plans/…` at the start of a path or after `/`, not the tail of another name (`myplans/`).
        $planPath = '#(?<![\w.-])'.$plans.'/[\w.{}*$-]#';
        $instruction = '/\bregenerat\w*\b[^\n.]{0,80}\bplan\b/i';
        $readers = ['file_get_contents', 'file', 'fopen', 'glob', 'is_file', 'is_dir', 'file_exists', 'scandir', 'opendir', 'parse_ini_file', 'readfile'];
        $iterators = ['RecursiveDirectoryIterator', 'DirectoryIterator', 'FilesystemIterator', 'SplFileObject', 'SplFileInfo'];
        $parser = (new ParserFactory)->createForHostVersion();

        foreach ($files as $path => $content) {
            if (preg_match($instruction, $content, $match) === 1) {
                $hits[] = ['guard' => 'plan', 'file' => $path, 'detail' => 'tells to regenerate from a plan: '.$match[0]];
            }

            if (str_ends_with($path, '.php')) {
                try {
                    $ast = $parser->parse($content) ?? [];
                } catch (Error) {
                    continue;
                }
                $reads = array_filter(
                    (new NodeFinder)->find($ast, static fn (Node $node): bool => ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && in_array($node->name->toLowerString(), $readers, true))
                        || $node instanceof Node\Expr\Include_
                        || ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name && in_array($node->class->getLast(), $iterators, true))),
                );

                foreach ($reads as $read) {
                    foreach ((new NodeFinder)->findInstanceOf([$read], Node\Scalar\String_::class) as $string) {
                        if (preg_match($planPath, $string->value) === 1 || preg_match('#(^|/)'.$plans.'/?$#', $string->value) === 1) {
                            $hits[] = ['guard' => 'plan', 'file' => $path, 'detail' => 'reads '.$string->value];
                        }
                    }
                }

                continue;
            }

            if (preg_match('/\.(sh|mjs|js|ts|ya?ml|neon|xml)$/', $path) === 1) {
                foreach (explode("\n", $content) as $number => $line) {
                    if (preg_match('/^\s*(#|\/\/|\*)/', $line) !== 1 && preg_match($planPath, $line) === 1) {
                        $hits[] = ['guard' => 'plan', 'file' => $path.':'.($number + 1), 'detail' => 'names a plan path: '.trim($line)];
                    }
                }
            }
        }

        return $hits;
    }

    private function namespaceOwner(string $fqcn): ?string
    {
        foreach ($this->namespaces as $prefix => $owner) {
            if (str_starts_with($fqcn, $prefix)) {
                return $owner;
            }
        }

        return null;
    }

    private function isModule(string $owner): bool
    {
        return $owner !== 'core' && ! in_array($owner, self::UNSCANNED_OWNERS, true);
    }

    private function hit(string $guard, string $file, string $detail): void
    {
        $this->hits[] = ['guard' => $guard, 'file' => $file, 'detail' => $detail];
    }
}
