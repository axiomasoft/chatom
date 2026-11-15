<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use FilesystemIterator;
use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Write-ownership gate (T/A4, boundary-enforcement#architecture-write-gate). A bounded AST check, not a claim that
 * arbitrary dynamic PHP data flow is decidable: it resolves the owner of every write sink it can recognise and refuses
 * the rest unless an exact reviewed registry row names it.
 *
 * Owner identity is the Composer package that declares the file (OwnersCatalogue), never a directory name: a
 * `Persistence` or `Stages` folder is not privileged. A sink's target is resolved through literal logical/physical
 * names, `$space->table('logical')` calls, class constants, model classes (`chatomEntity`, `forumTable`, `LOGICAL`,
 * `getTable()`), local assignments inside one method, typed parameters/properties and method return types; the logical
 * entity is mapped to its schema component by the logical-ownership fixture, the component to its package by the
 * catalogue. Calling a classified owner port (`MessageMutations::update`) is no sink: the SQL is attributed to the
 * owner adapter that holds it.
 *
 * Every sink is classified:
 * - `own`: the target belongs to the file's own package (legal);
 * - `foreign`: the target resolves to another package (violation, whatever the folder or annotation says);
 * - `unresolved`: no target resolved. Legal only as a `host-adapter` (legacy-host-adapters.json), a permanent
 *   `adapter` (write-adapters.json) or `migration_pending` (write-seams.json, the frozen starting debt); otherwise a
 *   violation. Unresolved sinks stay in the report, they never disappear.
 *
 * @phpstan-type Sink array{file: string, line: int, caller: string, package: string, family: string, sink: string, target: string, target_owner: ?string, status: string, digest: string, reason: ?string}
 * @phpstan-type Registries array{seams: list<array<string, mixed>>, adapters: list<array<string, mixed>>, legacy: list<array<string, mixed>>}
 * @phpstan-type Report array{sinks: list<Sink>, violations: list<string>, pending: list<string>, methods: array<string, string>}
 */
final class WriteOwnership
{
    /** The only classes a legacy host registry row may name (read-boundary-gate: permanent legacy host compatibility). */
    public const array LEGACY_HOST_CLASSES = [
        'Chatom\\Documents\\Internal\\Compatibility\\LegacyHostNodeStateAdapter',
        'Chatom\\Documents\\Internal\\Compatibility\\LegacyHostExtensionAdapter',
    ];

    private const array LEGACY_OPERATIONS = [
        'loadRows' => ['read-model-query'],
        'find' => ['read-model-query'],
        'persist' => ['model-save', 'model-create', 'read-model-query'],
        'reconcile' => ['query-delete'],
        'inspectStored' => ['read-model-query'],
        'handle' => ['invoke-legacy-handle'],
        'replayProjection' => ['invoke-legacy-project'],
    ];

    /** Query-builder mutation methods and the family each belongs to. */
    private const array BUILDER_SINKS = [
        'insert' => 'query-insert', 'insertGetId' => 'query-insert', 'insertOrIgnore' => 'query-insert', 'insertUsing' => 'query-insert',
        'upsert' => 'query-upsert', 'updateOrInsert' => 'query-upsert',
        'update' => 'query-update', 'updateFrom' => 'query-update', 'incrementEach' => 'query-update', 'decrementEach' => 'query-update',
        'delete' => 'query-delete', 'forceDelete' => 'query-delete',
        'increment' => 'query-increment', 'decrement' => 'query-decrement', 'truncate' => 'query-truncate',
        'create' => 'model-create', 'forceCreate' => 'model-create', 'firstOrCreate' => 'model-create', 'updateOrCreate' => 'model-create', 'createOrFirst' => 'model-create',
    ];

    /** Model-instance mutation methods. */
    private const array MODEL_SINKS = [
        'save' => 'model-save', 'saveQuietly' => 'model-save', 'saveOrFail' => 'model-save', 'push' => 'model-save', 'pushQuietly' => 'model-save',
        'update' => 'model-update', 'updateQuietly' => 'model-update', 'touch' => 'model-update', 'increment' => 'query-increment', 'decrement' => 'query-decrement',
        'delete' => 'model-delete', 'forceDelete' => 'model-delete', 'deleteQuietly' => 'model-delete', 'restore' => 'model-restore',
    ];

    /** Static calls on a model class that write. */
    private const array MODEL_STATIC_SINKS = [
        'create' => 'model-create', 'forceCreate' => 'model-create', 'firstOrCreate' => 'model-create', 'updateOrCreate' => 'model-create', 'createOrFirst' => 'model-create',
        'insert' => 'query-insert', 'insertOrIgnore' => 'query-insert', 'upsert' => 'query-upsert', 'destroy' => 'model-delete', 'truncate' => 'query-truncate',
    ];

    /** Connection methods that run a caller-supplied statement. */
    private const array RAW_SINKS = ['statement', 'unprepared', 'affectingStatement', 'update', 'insert', 'delete'];

    /** Schema-builder structure changes. */
    private const array SCHEMA_SINKS = ['create' => 'schema-create', 'table' => 'schema-alter', 'drop' => 'schema-drop', 'dropIfExists' => 'schema-drop', 'rename' => 'schema-rename', 'dropAllTables' => 'schema-drop', 'dropColumns' => 'schema-alter'];

    /** Eloquent/query builder methods that keep the receiver's target. */
    private const array BUILDER_KEEPS = [
        'where', 'whereIn', 'whereNotIn', 'whereKey', 'whereKeyNot', 'whereNull', 'whereNotNull', 'whereBetween', 'whereColumn', 'whereHas', 'whereDoesntHave', 'whereRaw', 'whereNot',
        'orWhere', 'orWhereIn', 'when', 'unless', 'tap', 'orderBy', 'orderByDesc', 'latest', 'oldest', 'limit', 'take', 'skip', 'offset', 'select', 'selectRaw', 'addSelect',
        'join', 'leftJoin', 'rightJoin', 'joinSub', 'with', 'withCount', 'withTrashed', 'withoutGlobalScopes', 'withoutGlobalScope', 'withGlobalScope', 'lockForUpdate', 'sharedLock', 'lock',
        'groupBy', 'having', 'distinct', 'from', 'useWritePdo', 'setModel', 'withoutTrashed', 'onlyTrashed', 'scopes', 'orderByRaw', 'inRandomOrder', 'reorder', 'forPage', 'toBase', 'getQuery', 'newQuery',
        'newModelQuery', 'newQueryWithoutScopes', 'newQueryWithoutScope', 'newQueryWithoutRelationships', 'query', 'on', 'withTrashed', 'whereMorphedTo', 'whereRelation', 'has', 'doesntHave',
    ];

    /** Builder methods that yield one model of the same target. */
    private const array BUILDER_ONE = ['first', 'firstOrFail', 'find', 'findOrFail', 'sole', 'firstWhere', 'firstOrNew', 'findOrNew', 'getModel', 'make', 'newInstance', 'findSole'];

    /** Builder methods that yield models of the same target. */
    private const array BUILDER_MANY = ['get', 'cursor', 'lazy', 'lazyById', 'findMany', 'all', 'chunk', 'chunkById', 'each'];

    /** Model methods that return the same model. */
    private const array MODEL_KEEPS = ['forceFill', 'fill', 'setAttribute', 'setRelation', 'withoutRelations', 'setConnection', 'setTable', 'setKeyType', 'setIncrementing', 'fresh', 'refresh', 'replicate', 'load', 'loadMissing', 'loadCount', 'unsetRelation', 'syncOriginal', 'makeVisible', 'makeHidden', 'append', 'withTrashed'];

    private const array CONNECTIONS = ['Illuminate\\Database\\ConnectionInterface', 'Illuminate\\Database\\Connection', 'Illuminate\\Database\\DatabaseManager', 'Illuminate\\Database\\ConnectionResolverInterface', 'Illuminate\\Support\\Facades\\DB'];

    private const array SCHEMAS = ['Illuminate\\Database\\Schema\\Builder', 'Illuminate\\Support\\Facades\\Schema', 'Chatom\\Schema\\SpaceSchema'];

    private const array BUILDERS = ['Illuminate\\Database\\Eloquent\\Builder', 'Illuminate\\Database\\Query\\Builder'];

    private const array MODELS = ['Illuminate\\Database\\Eloquent\\Model', 'Illuminate\\Database\\Eloquent\\Relations\\Pivot', 'Illuminate\\Database\\Eloquent\\Relations\\MorphPivot'];

    /** Owners whose files are not scanned: the dev distribution may use any owner (OwnershipGuards::UNSCANNED_OWNERS). */
    private const array UNSCANNED_OWNERS = ['testkit'];

    /** Source roots of an owner: every PHP directory the catalogue can declare. */
    private const array ROOTS = ['src', 'routes', 'database', 'bin'];

    /** @var array<string, array{owner: string, ast: array<Node>, classes: array<string, array<string, mixed>>}> parsed once per path, owner and source digest */
    private static array $parsed = [];

    /** @var array<string, self> analysed scanners per tree and overlay */
    private static array $scanned = [];

    /** @var array<string, array<string, mixed>> fqcn => class facts */
    private array $classes = [];

    /** @var array<string, string> logical entity => schema component */
    private array $logical;

    /** @var array<string, string> schema component => package owner */
    private array $components = [];

    private Standard $printer;

    /** @var list<Sink> */
    private array $sinks = [];

    /** @var array<string, array{file: string, doc: string, node: Node\Stmt\ClassMethod}> "Class::method" => facts */
    private array $methods = [];

    private function __construct(private readonly OwnersCatalogue $catalogue)
    {
        $this->printer = new Standard;
        $this->logical = (array) (json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Schema/logical-ownership.json'), true, flags: JSON_THROW_ON_ERROR)['tables'] ?? []);

        foreach ($catalogue->owners() as $owner) {
            foreach ($catalogue->category($owner, 'schema-components') as $component) {
                $this->components[$component] = $owner;
            }
        }
    }

    /**
     * The registries committed in tests/Fixtures/Ownership (a missing legacy registry is empty: P2.5 installs it).
     *
     * @return Registries
     */
    public static function registries(): array
    {
        $read = static function (string $file, string $key): array {
            $path = dirname(__DIR__, 2).'/Fixtures/Ownership/'.$file;

            if (! is_file($path)) {
                return [];
            }
            $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

            return array_values((array) ($json[$key] ?? []));
        };

        return [
            'seams' => $read('write-seams.json', 'seams'),
            'adapters' => $read('write-adapters.json', 'adapters'),
            'legacy' => $read('legacy-host-adapters.json', 'adapters'),
        ];
    }

    /**
     * The overlay of a fixture directory: files under `packages/<unit>/<root>/…` mapped to the real declared path of
     * that unit, so a fixture injects one source into the real tree without touching it.
     *
     * @return array<string, string> repository-relative path => source
     */
    public static function overlay(OwnersCatalogue $catalogue, string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1));

            if (preg_match('#^packages/([^/]+)/([^/]+)/(.*)$#', $relative, $matches) !== 1) {
                throw new InvalidArgumentException("Fixture file {$relative} is not packages/<unit>/<root>/<path>");
            }
            $root = $catalogue->directories($matches[2])[$matches[1]] ?? throw new InvalidArgumentException("Fixture unit {$matches[1]} declares no {$matches[2]} directory");
            $files[substr($root, strlen($catalogue->root) + 1).'/'.$matches[3]] = (string) file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /**
     * Scan the declared tree with the overlay applied and classify every sink against the registries.
     *
     * @param  array<string, string>  $overlay  repository-relative path => source (added, or replacing a file)
     * @param  Registries|null  $registries  null reads the committed registries
     * @return Report
     */
    public static function report(OwnersCatalogue $catalogue, array $overlay = [], ?array $registries = null): array
    {
        // The scan depends on the tree and the overlay only: registries are applied to a cached analysis.
        $key = $catalogue->root."\0".sha1(serialize($overlay));

        if (! isset(self::$scanned[$key])) {
            $scanner = new self($catalogue);
            $scanner->index($scanner->files($overlay));
            $scanner->analyse();
            self::$scanned[$key] = $scanner;
        }

        return self::$scanned[$key]->classify($registries ?? self::registries());
    }

    /**
     * Raw read events of the scanned tree (read-boundary gate input), without the ones that end in a write sink.
     *
     * @param  array<string, string>  $overlay
     * @return array{reads: list<array<string, mixed>>, classes: array<string, array<string, mixed>>, methods: array<string, string>}
     */
    public static function reads(OwnersCatalogue $catalogue, array $overlay = []): array
    {
        $report = self::report($catalogue, $overlay, ['seams' => [], 'adapters' => [], 'legacy' => []]);
        $scanner = self::$scanned[$catalogue->root."\0".sha1(serialize($overlay))];
        $reads = [];

        foreach ($scanner->readsByFile as $events) {
            foreach ($events as $event) {
                if ($event['origin'] === null || ! isset($scanner->writeCovered[$event['origin']])) {
                    $reads[] = $event;
                }
            }
        }
        usort($reads, static fn (array $a, array $b): int => [$a['file'], $a['line'], $a['kind'], $a['target']] <=> [$b['file'], $b['line'], $b['kind'], $b['target']]);

        $methods = $report['methods'];

        foreach ($reads as $event) {
            if (! isset($methods[$event['caller']]) && ($digest = $scanner->methodDigest($event['caller'])) !== null) {
                $methods[$event['caller']] = $digest;
            }
        }

        foreach (ReadBoundary::registries()['legacy'] as $row) {
            foreach (['method', 'guard_method'] as $key) {
                $method = $row[$key] ?? '';

                if (($digest = $scanner->methodDigest($method)) !== null) {
                    $methods[$method] = $digest;
                }
            }
        }
        $guards = [];
        foreach ($methods as $method => $digest) {
            $guards[$method] = $scanner->legacyGuarded($method);
        }

        return ['reads' => $reads, 'methods' => $methods, 'guards' => $guards,
            'contract_violations' => [...array_values($scanner->contractViolations), ...$scanner->legacyContracts()],
            'classes' => array_map(static fn (array $facts): array => [
                'owner' => $facts['owner'], 'path' => $facts['path'], 'parent' => $facts['parent'], 'traits' => $facts['traits'],
                'props' => array_keys($facts['props']), 'methods' => array_keys($facts['methods']),
                'model' => $scanner->isModel($facts['parent'] ?? ''), 'entity_owner' => $scanner->entityOwnerOf($facts['parent'] ?? ''),
            ], $scanner->classes)];
    }

    /**
     * Development gate result = violations only; strict qualification/closure (`--qualification`, `--closure`) also
     * refuses every migration-pending entry and every nonempty write-seams.json regardless of digest validity.
     *
     * @param  Report  $report
     * @param  Registries|null  $registries
     * @return list<string>
     */
    public static function strictViolations(array $report, ?array $registries = null): array
    {
        $registries ??= self::registries();
        $violations = $report['violations'];

        if ($registries['seams'] !== []) {
            $violations[] = 'write-seams.json is not empty ('.count($registries['seams']).' migration-pending rows): strict qualification refuses migration debt';
        }

        foreach ($report['pending'] as $pending) {
            $violations[] = 'migration_pending sink: '.$pending;
        }

        return $violations;
    }

    /**
     * The package that owns a physical table under one compiled space mapping (`logical => physical`): the logical entity
     * is found through the mapping, never inferred from a prefix, so a custom prefix or an alternate connection keeps the
     * component's owner. A physical name the mapping does not hold is null.
     *
     * @param  array<string, string>  $mapping  logical => physical
     */
    public static function ownerOfMapped(OwnersCatalogue $catalogue, array $mapping, string $physical): ?string
    {
        $logical = array_search($physical, $mapping, true);

        return $logical === false ? null : self::ownerOfLogical($catalogue, (string) $logical);
    }

    /** The package that owns a logical entity (via its schema component), or null when unknown. */
    public static function ownerOfLogical(OwnersCatalogue $catalogue, string $logical): ?string
    {
        $scanner = new self($catalogue);

        return $scanner->ownerOfLogicalName($logical);
    }

    /**
     * @param  array<string, string>  $overlay
     * @return array<string, array{owner: string, source: string}>
     */
    private function files(array $overlay): array
    {
        $files = [];

        foreach (self::ROOTS as $directory) {
            foreach ($this->catalogue->directories($directory) as $unit => $path) {
                $owner = $this->catalogue->ownerOfUnit($unit);

                if (in_array($owner, self::UNSCANNED_OWNERS, true) || ! is_dir($path)) {
                    continue;
                }

                foreach ($this->phpFiles($path) as $file) {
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

    /** @return list<string> */
    private function phpFiles(string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /** @var array<string, array{owner: string, ast: array<Node>}> */
    private array $asts = [];

    /** @var array<string, array<string, array<string, list<?array<string, mixed>>>>> file => "Class::method" => parameter => bindings its in-class callers pass */
    private array $callSitesByFile = [];

    /** @var array<string, list<Sink>> */
    private array $sinksByFile = [];

    private string $currentFile = '';

    /** @var array{0: string, 1: string, 2: string} caller, file and package of the function body being analysed */
    private array $context = ['', '', ''];

    /** Reads are collected only while a real body is analysed, not while a return type is being inferred. */
    private bool $collectReads = true;

    /** @var array<string, array<string, array<string, mixed>>> file => read events keyed to dedupe repeated evaluation of one node */
    private array $readsByFile = [];

    /** @var array<int, true> origin nodes of builders/models that end in a write sink: the read gate ignores them */
    private array $writeCovered = [];

    /** @var array<string, string> */
    private array $contractViolations = [];

    /** @var array<string, array<string, ?array<string, mixed>>> bindings inferred from callers, used by the next pass */
    private array $hints = [];

    /** @var array<string, ?array<string, mixed>> memoized inferred return bindings */
    private array $returns = [];

    /** @var array<string, true> */
    private array $inferring = [];

    /** @param array<string, array{owner: string, source: string}> $files */
    private function index(array $files): void
    {
        $parser = (new ParserFactory)->createForHostVersion();

        foreach ($files as $path => ['owner' => $owner, 'source' => $source]) {
            $key = $this->catalogue->root."\0".$path."\0".$owner."\0".sha1($source);
            $entry = self::$parsed[$key] ??= (function () use ($parser, $source, $owner): array {
                $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse($source) ?? []);
                $facts = [];
                $docs = [];

                $collector = new class($docs) extends NodeVisitorAbstract
                {
                    private string $namespace = '';

                    /** @var array<string, string> */
                    private array $uses = [];

                    /** @param array<string, string> $docs */
                    public function __construct(public array &$docs) {}

                    public function enterNode(Node $node): null
                    {
                        if ($node instanceof Node\Stmt\Namespace_) {
                            $this->namespace = $node->name?->toString() ?? '';
                            $this->uses = [];
                        }

                        if ($node instanceof Node\Stmt\Use_ && $node->type === Node\Stmt\Use_::TYPE_NORMAL) {
                            foreach ($node->uses as $use) {
                                $this->uses[$use->getAlias()->toString()] = $use->name->toString();
                            }
                        }

                        if ($node instanceof Node\Stmt\ClassMethod) {
                            $this->docs[spl_object_id($node)] = $node->getDocComment()?->getText() ?? '';
                        }

                        // Class names a docblock puts into a signature (`CursorPaginator<Message>`), resolved through the file's imports.
                        if (($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Property) && $node->getDocComment() !== null) {
                            $node->setAttribute('chatom_doc_types', $this->docTypes($node->getDocComment()->getText()));
                        }

                        // `/** @var class-string<Attachment> $class */` or `/** @var Attachment $row */` on an assignment.
                        if ($node instanceof Node\Stmt\Expression && $node->expr instanceof Node\Expr\Assign
                            && preg_match('/@var\s+(class-string<)?([\\\\\w]+)>?\s+\$(\w+)/', $node->getDocComment()?->getText() ?? '', $match) === 1) {
                            $node->expr->setAttribute('chatom_var', ['var' => $match[3], 'classString' => $match[1] !== '', 'class' => $this->resolve($match[2])]);
                        }

                        return null;
                    }

                    /** @return list<array{slot: string, classes: list<string>}> */
                    private function docTypes(string $doc): array
                    {
                        $found = [];

                        if (preg_match_all('/@(param|return|var)\s+([^\n]*)/', $doc, $tags, PREG_SET_ORDER) < 1) {
                            return [];
                        }

                        foreach ($tags as [, $tag, $text]) {
                            $text = rtrim($text, " */\t");
                            $slot = $tag === 'return' ? 'return' : '';

                            if ($tag === 'param' && preg_match('/^(.*?)\s*\$(\w+)/', $text, $parts) === 1) {
                                [$text, $slot] = [$parts[1], '$'.$parts[2]];
                            } elseif ($tag === 'var') {
                                $text = preg_replace('/\s*\$\w+.*$/', '', $text) ?? $text;
                                $slot = 'var';
                            }

                            if ($slot === '' || preg_match_all('/\\\\?[A-Za-z_][\w\\\\]*/', $text, $tokens) < 1) {
                                continue;
                            }
                            $classes = [];

                            foreach ($tokens[0] as $token) {
                                if (! in_array(strtolower(ltrim($token, '\\')), ['array', 'string', 'int', 'float', 'bool', 'mixed', 'null', 'void', 'never', 'object', 'callable', 'iterable', 'self', 'static', 'true', 'false', 'class-string', 'non-empty-string', 'list', 'positive-int', 'numeric-string', 'closure', 'key-of', 'value-of'], true)) {
                                    $classes[] = $this->resolve($token);
                                }
                            }

                            if ($classes !== []) {
                                $found[] = ['slot' => $slot, 'classes' => $classes];
                            }
                        }

                        return $found;
                    }

                    private function resolve(string $name): string
                    {
                        if (str_starts_with($name, '\\')) {
                            return ltrim($name, '\\');
                        }
                        [$first] = explode('\\', $name);

                        return isset($this->uses[$first]) ? $this->uses[$first].substr($name, strlen($first)) : ltrim($this->namespace.'\\'.$name, '\\');
                    }
                };
                (new NodeTraverser($collector))->traverse($ast);

                // Digests ignore comments and positions: strip comments once the docblocks are read.
                (new NodeTraverser(new class extends NodeVisitorAbstract
                {
                    public function enterNode(Node $node): null
                    {
                        $node->setAttribute('comments', []);

                        return null;
                    }
                }))->traverse($ast);

                return ['owner' => $owner, 'ast' => $ast, 'classes' => $facts, 'docs' => $docs];
            })();
            $this->asts[$path] = ['owner' => $entry['owner'], 'ast' => $entry['ast']];

            foreach ($this->declaredClasses($entry['ast'], $path, $owner, $entry['docs'] ?? []) as $fqcn => $facts) {
                $this->classes[$fqcn] = $facts;
            }
        }
    }

    /**
     * @param  array<Node>  $ast
     * @param  array<int|string, string>  $docs
     * @return array<string, array<string, mixed>>
     */
    private function declaredClasses(array $ast, string $path, string $owner, array $docs): array
    {
        $found = [];

        foreach ($this->find($ast, Node\Stmt\ClassLike::class) as $type) {
            if ($type->namespacedName === null) {
                continue;
            }
            $consts = [];
            $props = [];
            $propTypes = [];
            $methods = [];

            foreach ($type->stmts as $stmt) {
                if ($stmt instanceof Node\Stmt\ClassConst) {
                    foreach ($stmt->consts as $const) {
                        if ($const->value instanceof Node\Scalar\String_) {
                            $consts[$const->name->toString()] = $const->value->value;
                        }
                    }
                } elseif ($stmt instanceof Node\Stmt\Property) {
                    foreach ($stmt->props as $prop) {
                        if ($prop->default instanceof Node\Scalar\String_) {
                            $props[$prop->name->toString()] = $prop->default->value;
                        }

                        if ($stmt->type !== null) {
                            $propTypes[$prop->name->toString()] = $this->typeNames($stmt->type);
                        }
                    }
                } elseif ($stmt instanceof Node\Stmt\ClassMethod) {
                    $methods[$stmt->name->toString()] = $stmt;

                    foreach ($stmt->params as $param) {
                        if ($stmt->name->toString() === '__construct' && $param->flags !== 0 && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                            if ($param->type !== null) {
                                $propTypes[$param->var->name] = $this->typeNames($param->type);
                            }

                            if ($param->default instanceof Node\Scalar\String_) {
                                $props[$param->var->name] = $param->default->value;
                            }
                        }
                    }
                }
            }
            $fqcn = $type->namespacedName->toString();
            $found[$fqcn] = [
                'path' => $path,
                'owner' => $owner,
                'parent' => $type instanceof Node\Stmt\Class_ ? $type->extends?->toString() : null,
                'traits' => array_map(static fn (Node\Name $name): string => $name->toString(), array_merge(...array_map(static fn (Node\Stmt\TraitUse $use): array => $use->traits, array_filter($type->stmts, static fn (Node $stmt): bool => $stmt instanceof Node\Stmt\TraitUse)))),
                'consts' => $consts,
                'props' => $props,
                'propTypes' => $propTypes,
                'methods' => $methods,
                'docs' => $docs,
            ];
        }

        return $found;
    }

    /** @return list<string> the class-like names of a declared type (union/nullable/intersection flattened) */
    private function typeNames(Node $type): array
    {
        return match (true) {
            $type instanceof Node\NullableType => $this->typeNames($type->type),
            $type instanceof Node\UnionType, $type instanceof Node\IntersectionType => array_merge(...array_map($this->typeNames(...), $type->types)),
            $type instanceof Node\Name => [$type->toString()],
            default => [],
        };
    }

    /**
     * @template T of Node
     *
     * @param  array<Node>  $nodes
     * @param  class-string<T>  $class
     * @return list<T>
     */
    private function find(array $nodes, string $class): array
    {
        $found = [];
        $visitor = new class($class, $found) extends NodeVisitorAbstract
        {
            /** @param list<Node> $found */
            public function __construct(private string $class, public array &$found) {}

            public function enterNode(Node $node): null
            {
                if ($node instanceof $this->class) {
                    $this->found[] = $node;
                }

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($nodes);

        /** @var list<T> */
        return $found;
    }

    // ------------------------------------------------------------------ model facts

    /** The package owning the entity a model class binds, or null when it binds none or is no model. */
    public function entityOwnerOf(string $class): ?string
    {
        if (! $this->isModel($class)) {
            return null;
        }

        return $this->targetOwner($this->modelTarget($class))[0];
    }

    /** Whether a class is an Eloquent model: its extends chain reaches the framework Model. */
    public function isModel(string $fqcn): bool
    {
        for ($class = $fqcn, $guard = 0; $class !== null && $guard < 12; $guard++) {
            if (in_array($class, self::MODELS, true)) {
                return true;
            }
            $class = ($this->classes[$class]['parent'] ?? null);
        }

        return false;
    }

    /**
     * The logical entity (or physical table) a model class binds: `LOGICAL`, `chatomEntity`, `forumTable`, `$table`
     * or the literal passed to `table()` in its `getTable()`, looked up along the extends chain.
     *
     * @return array{logical: ?string, physical: ?string}
     */
    private function modelEntity(string $fqcn): array
    {
        for ($class = $fqcn, $guard = 0; $class !== null && isset($this->classes[$class]) && $guard < 12; $guard++) {
            $facts = $this->classes[$class];

            foreach (['LOGICAL'] as $const) {
                if (isset($facts['consts'][$const])) {
                    return ['logical' => $facts['consts'][$const], 'physical' => null];
                }
            }

            foreach (['chatomEntity', 'forumTable'] as $prop) {
                if (isset($facts['props'][$prop]) && $facts['props'][$prop] !== '') {
                    return ['logical' => $facts['props'][$prop], 'physical' => null];
                }
            }

            if (isset($facts['props']['table'])) {
                return ['logical' => null, 'physical' => $facts['props']['table']];
            }

            if (isset($facts['methods']['getTable'])) {
                foreach ($this->find([$facts['methods']['getTable']], Node\Expr\MethodCall::class) as $call) {
                    $argument = $this->args($call)[0]->value ?? null;

                    if ($call->name instanceof Node\Identifier && $call->name->toString() === 'table' && $argument instanceof Node\Scalar\String_) {
                        return ['logical' => $argument->value, 'physical' => null];
                    }
                }
            }
            $class = $facts['parent'] ?? null;
        }

        return ['logical' => null, 'physical' => null];
    }

    private function ownerOfLogicalName(string $logical): ?string
    {
        $component = $this->logical[$logical] ?? null;

        return $component === null ? null : ($this->components[$component] ?? null);
    }

    /** The package owner a physical table name belongs to: declared table globs first, then the longest logical suffix. */
    private function ownerOfPhysicalName(string $physical): ?string
    {
        $match = null;
        $length = -1;

        foreach ($this->catalogue->owners() as $owner) {
            foreach ($this->catalogue->category($owner, 'tables') as $glob) {
                if (fnmatch($glob, $physical) && strlen($glob) > $length) {
                    $match = $owner;
                    $length = strlen($glob);
                }
            }
        }

        if ($match !== null) {
            return $match;
        }

        // A custom-prefix space keeps the logical name as the suffix (`crm_chat_messages`): the longest logical suffix wins.
        $best = null;
        $bestLength = -1;

        foreach (array_keys($this->logical) as $logical) {
            if (($physical === $logical || str_ends_with($physical, '_'.$logical)) && strlen($logical) > $bestLength) {
                $best = $logical;
                $bestLength = strlen($logical);
            }
        }

        return $best === null ? null : $this->ownerOfLogicalName($best);
    }

    // ------------------------------------------------------------------ analysis

    private function analyse(): void
    {
        // Private helpers receive their target from in-class callers: re-analyse the files whose parameter hints changed.
        $files = null;

        for ($pass = 0; $pass < 4; $pass++) {
            $this->returns = [];
            $this->analysePass($files);
            $hints = [];

            foreach ($this->callSitesByFile as $calls) {
                foreach ($calls as $callee => $parameters) {
                    foreach ($parameters as $parameter => $bindings) {
                        $hints[$callee][$parameter] = [...($hints[$callee][$parameter] ?? []), ...$bindings];
                    }
                }
            }

            foreach ($hints as $callee => $parameters) {
                foreach ($parameters as $parameter => $bindings) {
                    // One caller that passes an unknown value leaves the parameter unproven.
                    $hints[$callee][$parameter] = in_array(null, $bindings, true) ? null : $this->merge($bindings);
                }
            }
            $changed = [];

            foreach ($hints as $callee => $parameters) {
                if (($this->hints[$callee] ?? null) != $parameters) {
                    $changed[$this->classes[explode('::', $callee)[0]]['path']] = true;
                }
            }

            if ($changed === []) {
                break;
            }
            $this->hints = $hints;
            $files = array_keys($changed);
        }
        $this->sinks = array_merge([], ...array_values($this->sinksByFile));
    }

    /** @param list<string>|null $only repository-relative files to (re)analyse; null is every file */
    private function analysePass(?array $only): void
    {
        foreach ($this->asts as $path => ['owner' => $owner, 'ast' => $ast]) {
            if ($only !== null && ! in_array($path, $only, true)) {
                continue;
            }
            $this->currentFile = $path;
            $this->sinksByFile[$path] = [];
            $this->callSitesByFile[$path] = [];
            $this->readsByFile[$path] = [];

            foreach ($this->find($ast, Node\Stmt\ClassLike::class) as $type) {
                if ($type->namespacedName === null) {
                    continue;
                }
                $fqcn = $type->namespacedName->toString();

                $this->signatures($type, $fqcn, $path, $owner);

                foreach ($type->getMethods() as $method) {
                    $this->methods[$fqcn.'::'.$method->name->toString()] = [
                        'file' => $path,
                        'doc' => $this->classes[$fqcn]['docs'][spl_object_id($method)] ?? '',
                        'node' => $method,
                    ];
                    $this->analyseMethod($method, $fqcn, $path, $owner);
                }
            }
            $this->analyseFunctionLike($ast, 'file', '{main}', $path, $owner, [], null);
        }
    }

    private function analyseMethod(Node\Stmt\ClassMethod $method, string $class, string $path, string $owner): void
    {
        $this->analyseFunctionLike($method->stmts ?? [], $class, $method->name->toString(), $path, $owner, $method->params, $class);
    }

    /**
     * @param  array<Node>  $stmts
     * @param  array<Node\Param>  $params
     */
    private function analyseFunctionLike(array $stmts, string $class, string $name, string $path, string $owner, array $params, ?string $self): void
    {
        $caller = $class.'::'.$name;

        $env = $this->parameterEnv($params, $caller);

        $visitor = new class($this, $env, $caller, $path, $owner, $self) extends NodeVisitorAbstract
        {
            /** @param array<string, ?array<string, mixed>> $env */
            public function __construct(private WriteOwnership $scanner, public array $env, private string $caller, private string $path, private string $owner, private ?string $self) {}

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Node\Stmt\ClassLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                $this->scanner->visit($node, $this->env, $this->caller, $this->path, $this->owner, $this->self);

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($stmts);
    }

    /**
     * The environment a function body starts with: typed parameters, and for a private helper the binding its callers
     * pass when the declared type names no entity (a bare `Model`/`Builder`).
     *
     * @param  array<Node\Param>  $params
     * @return array<string, ?array<string, mixed>>
     */
    private function parameterEnv(array $params, string $caller): array
    {
        $env = [];

        foreach ($params as $param) {
            if (! $param->var instanceof Node\Expr\Variable || ! is_string($param->var->name)) {
                continue;
            }
            $declared = $param->type === null ? null : $this->bindingOfTypes($this->typeNames($param->type));
            $hint = $this->hints[$caller][$param->var->name] ?? null;
            $env[$param->var->name] = $hint !== null && ($declared === null || isset($declared['t']['unresolved'])) && $this->isPrivate($caller) ? $hint : $declared;
        }

        return $env;
    }

    private function isPrivate(string $caller): bool
    {
        [$class, $method] = explode('::', $caller) + [1 => ''];
        $declaration = $this->classes[$class]['methods'][$method] ?? null;

        return $declaration instanceof Node\Stmt\ClassMethod && $declaration->isPrivate();
    }

    /**
     * Called by the traversal for every node of one function body, in source order.
     *
     * @param  array<string, ?array<string, mixed>>  $env
     *
     * @internal
     */
    public function visit(Node $node, array &$env, string $caller, string $path, string $owner, ?string $self): void
    {
        $this->context = [$caller, $path, $owner];
        $this->track($node, $env, $self);

        if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
            $receiver = $this->bind($node->var, $env, $self);

            if (($receiver['k'] ?? null) === 'host-api' && $node->name instanceof Node\Identifier && $node->name->toString() === 'upload'
                && ! in_array($owner, ['core', 'testkit'], true)) {
                $this->contractViolations[$path.':'.$node->getStartLine()] = "{$path}:{$node->getStartLine()} {$caller}: host-only model upload is forbidden to first-party callers";
            }

            if (($receiver['k'] ?? null) === 'owner-api' && $node->name instanceof Node\Identifier) {
                $method = $node->name->toString();
                $allowed = match ($method) {
                    'persist', 'reconcile' => 'Chatom\\Documents\\Internal\\Services\\OperationNodeStates::reconcile',
                    'handle' => 'Chatom\\Documents\\Internal\\Pipeline\\NodeActions::applyOwned',
                    'projectAction' => 'Chatom\\Documents\\Internal\\Pipeline\\NodeActions::replayOwned',
                    default => null,
                };

                if ($allowed !== null && $caller !== $allowed && $owner !== 'testkit') {
                    $this->contractViolations[$path.':'.$node->getStartLine()] = "{$path}:{$node->getStartLine()} {$caller}: owner mutation/projection requires the core authorized dispatcher";
                }
            }
            $this->callSite($node, $env, $self);
            $this->methodSink($node, $env, $caller, $path, $owner, $self);
            $this->readCall($node, $env, $self);
        } elseif ($node instanceof Node\Expr\StaticCall) {
            if ($node->class instanceof Node\Name && $node->class->toString() === 'Chatom\\Attachments\\Testing\\StagedAttachment'
                && $node->name instanceof Node\Identifier && $node->name->toString() === 'forSend' && ! in_array($owner, ['core', 'testkit'], true)) {
                $this->contractViolations[$path.':'.$node->getStartLine()] = "{$path}:{$node->getStartLine()} {$caller}: host-only model fixture is forbidden to first-party callers";
            }
            $this->callSite($node, $env, $self);
            $this->staticSink($node, $env, $caller, $path, $owner, $self);
            $this->bind($node, $env, $self);
            $this->readCall($node, $env, $self);
        } elseif ($node instanceof Node\Expr\PropertyFetch && $node->name instanceof Node\Identifier) {
            $this->lazyRelation($node, $env, $self);
        }
    }

    /**
     * The environment effect of a node: assignments (with a `@var` docblock override), foreach values, closure parameters.
     *
     * @param  array<string, ?array<string, mixed>>  $env
     */
    private function track(Node $node, array &$env, ?string $self): void
    {
        if ($node instanceof Node\Expr\Assign && $node->var instanceof Node\Expr\Variable && is_string($node->var->name)) {
            $value = $this->bind($node->expr, $env, $self) ?? $this->nameBinding($node->expr, $env, $self);
            $declared = $node->getAttribute('chatom_var');

            if (is_array($declared) && $declared['var'] === $node->var->name) {
                $typed = $declared['classString'] ? ['k' => 'classstring', 't' => $this->modelTarget($declared['class']), 'class' => $declared['class']] : $this->bindingOfTypes([$declared['class']]);

                // A bare framework `Model`/`Builder` docblock names no entity: keep what the expression resolved.
                if ($typed !== null && ! isset($typed['t']['unresolved'])) {
                    $value = $typed;
                }
            }
            $env[$node->var->name] = $value;
        }

        if ($node instanceof Node\Stmt\Foreach_ && $node->valueVar instanceof Node\Expr\Variable && is_string($node->valueVar->name)) {
            $iterated = $this->bind($node->expr, $env, $self);
            $env[$node->valueVar->name] = $iterated !== null && $iterated['k'] === 'models' ? ['k' => 'model', 't' => $iterated['t']] : null;
        }

        if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            foreach ($node->params as $param) {
                if ($param->var instanceof Node\Expr\Variable && is_string($param->var->name) && $param->type !== null) {
                    $env[$param->var->name] = $this->bindingOfTypes($this->typeNames($param->type));
                }
            }
        }
    }

    /**
     * Remember what a call to a private helper of this class passes, by parameter name (named or positional).
     *
     * @param  array<string, ?array<string, mixed>>  $env
     */
    private function callSite(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $call, array $env, ?string $self): void
    {
        if ($self === null || ! $call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
            return;
        }
        $local = $call instanceof Node\Expr\StaticCall
            ? $call->class instanceof Node\Name && in_array(strtolower($call->class->toString()), ['self', 'static'], true)
            : $call->var instanceof Node\Expr\Variable && $call->var->name === 'this';
        $declaration = $this->classes[$self]['methods'][$call->name->toString()] ?? null;

        if (! $local || ! $declaration instanceof Node\Stmt\ClassMethod || ! $declaration->isPrivate()) {
            return;
        }
        $names = array_map(static fn (Node\Param $param): string => $param->var instanceof Node\Expr\Variable && is_string($param->var->name) ? $param->var->name : '', $declaration->params);

        foreach ($this->args($call) as $position => $argument) {
            $name = $argument->name?->toString() ?? ($names[$position] ?? '');

            if ($name !== '' && ! $argument->unpack) {
                $this->callSitesByFile[$this->currentFile][$self.'::'.$call->name->toString()][$name][] = $this->bind($argument->value, $env, $self) ?? $this->nameBinding($argument->value, $env, $self);
            }
        }
    }

    /**
     * @param  array<string, ?array<string, mixed>>  $env
     * @return ?array<string, mixed>
     */
    private function nameBinding(Node $expr, array $env, ?string $self): ?array
    {
        $name = $this->name($expr, $env, $self);

        return $name === null ? null : ['k' => 'name', 't' => $name];
    }

    // ------------------------------------------------------------------ bindings

    /**
     * What an expression is, as far as one method shows: kind `connection|builder|model|models|modelclass|schema|name`
     * with a target (`logical`, `physical`, `unresolved`) or a name.
     *
     * @param  list<string>  $types
     * @return ?array<string, mixed>
     */
    private function bindingOfTypes(array $types): ?array
    {
        foreach ($types as $type) {
            if ($type === 'Chatom\\Attachments\\Internal\\Services\\AttachmentService') {
                return ['k' => 'host-api', 'class' => $type, 't' => $this->unresolved('host-only model API')];
            }

            if (is_a($type, 'Chatom\\Documents\\Contracts\\NodeStateStore', true) || is_a($type, 'Chatom\\Documents\\Contracts\\ExtensionHandlerV2', true)) {
                return ['k' => 'owner-api', 'class' => $type, 't' => $this->unresolved('owner SPI has no SQL target')];
            }

            if (in_array($type, self::CONNECTIONS, true)) {
                return ['k' => 'connection', 't' => $this->unresolved('connection without a table')];
            }

            if (in_array($type, self::SCHEMAS, true)) {
                return ['k' => 'schema', 't' => $this->unresolved('schema builder')];
            }

            if (in_array($type, self::BUILDERS, true)) {
                return ['k' => 'builder', 't' => $this->unresolved('builder received as a parameter')];
            }

            if ($this->isModel($type)) {
                return ['k' => 'model', 't' => $this->modelTarget($type)];
            }
        }

        foreach ($types as $type) {
            if (isset($this->classes[$type])) {
                return ['k' => 'typed', 'class' => $type, 't' => $this->unresolved('typed receiver '.$type)];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function modelTarget(string $class): array
    {
        $entity = $this->modelEntity($class);

        if ($entity['logical'] !== null) {
            return ['logical' => $entity['logical'], 'model' => $class];
        }

        if ($entity['physical'] !== null) {
            return ['physical' => $entity['physical'], 'model' => $class];
        }

        return $this->unresolved('model '.$class.' binds no entity', $class);
    }

    /** @return array<string, mixed> */
    private function unresolved(string $reason, ?string $model = null): array
    {
        return ['unresolved' => $reason, 'model' => $model];
    }

    /**
     * @param  array<string, ?array<string, mixed>>  $env
     * @return ?array<string, mixed>
     */
    private function bind(Node $expr, array $env, ?string $self): ?array
    {
        switch (true) {
            case $expr instanceof Node\Expr\Variable:
                return is_string($expr->name) ? ($expr->name === 'this' && $self !== null ? $this->bindingOfTypes([$self]) : ($env[$expr->name] ?? null)) : null;

            case $expr instanceof Node\Expr\Assign:
                return $this->bind($expr->expr, $env, $self);

            case $expr instanceof Node\Expr\Clone_:
                return $this->bind($expr->expr, $env, $self);

            case $expr instanceof Node\Expr\PropertyFetch:
            case $expr instanceof Node\Expr\NullsafePropertyFetch:
                if ($expr->var instanceof Node\Expr\Variable && $expr->var->name === 'this' && $self !== null && $expr->name instanceof Node\Identifier) {
                    $types = $this->propertyTypes($self, $expr->name->toString());

                    return $types === [] ? null : $this->bindingOfTypes($types);
                }

                return null;

            case $expr instanceof Node\Expr\New_:
                if ($expr->class instanceof Node\Name) {
                    $class = $this->className($expr->class, $self);

                    return $class !== null && $this->isModel($class) ? ['k' => 'model', 't' => $this->modelTarget($class)] : null;
                }

                $dynamic = $expr->class instanceof Node\Expr\Variable && is_string($expr->class->name) ? ($env[$expr->class->name] ?? null) : null;

                return ['k' => 'model', 't' => $dynamic !== null && $dynamic['k'] === 'classstring' ? $dynamic['t'] : $this->unresolved('new instance of a dynamic class')];

            case $expr instanceof Node\Expr\Ternary:
                $branches = array_filter([$expr->if !== null ? $this->bind($expr->if, $env, $self) : null, $this->bind($expr->else, $env, $self)]);

                return $this->merge(array_values($branches));

            case $expr instanceof Node\Expr\BinaryOp\Coalesce:
                return $this->merge(array_values(array_filter([$this->bind($expr->left, $env, $self), $this->bind($expr->right, $env, $self)])));

            case $expr instanceof Node\Expr\FuncCall:
                if ($expr->name instanceof Node\Name && in_array($expr->name->toString(), ['resolve', 'app'], true) && ($this->args($expr)[0]->value ?? null) instanceof Node\Expr\ClassConstFetch) {
                    $argument = $this->args($expr)[0]->value;
                    $class = $argument instanceof Node\Expr\ClassConstFetch && $argument->class instanceof Node\Name ? $argument->class->toString() : null;

                    return $class !== null ? $this->bindingOfTypes([$class]) : null;
                }

                return null;

            case $expr instanceof Node\Expr\StaticCall:
                return $this->bindStatic($expr, $env, $self);

            case $expr instanceof Node\Expr\MethodCall:
            case $expr instanceof Node\Expr\NullsafeMethodCall:
                return $this->bindMethod($expr, $env, $self);
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $bindings
     * @return ?array<string, mixed>
     */
    private function merge(array $bindings): ?array
    {
        if ($bindings === []) {
            return null;
        }

        if (count($bindings) === 1) {
            return $bindings[0];
        }

        foreach ($bindings as $binding) {
            if ($binding !== $bindings[0]) {
                return ['k' => $bindings[0]['k'], 't' => $this->unresolved('conditional target')];
            }
        }

        return $bindings[0];
    }

    /** @return list<string> */
    private function propertyTypes(string $class, string $property): array
    {
        for ($current = $class, $guard = 0; $current !== null && $guard < 12; $guard++) {
            if (isset($this->classes[$current]['propTypes'][$property])) {
                return $this->classes[$current]['propTypes'][$property];
            }
            $current = $this->classes[$current]['parent'] ?? null;
        }

        return [];
    }

    private function className(Node\Name $name, ?string $self): ?string
    {
        $text = $name->toString();

        return match (strtolower($text)) {
            'self', 'static' => $self,
            'parent' => $self !== null ? ($this->classes[$self]['parent'] ?? null) : null,
            default => $text,
        };
    }

    /**
     * @param  array<string, ?array<string, mixed>>  $env
     * @return ?array<string, mixed>
     */
    private function bindStatic(Node\Expr\StaticCall $call, array $env, ?string $self): ?array
    {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
            return null;
        }
        $class = $this->className($call->class, $self);
        $method = $call->name->toString();

        if ($class === null) {
            return null;
        }

        if ($class === 'Illuminate\\Support\\Facades\\DB') {
            if ($method !== 'table') {
                return match ($method) {
                    'connection' => ['k' => 'connection', 't' => $this->unresolved('connection without a table')],
                    'query' => ['k' => 'builder', 't' => $this->unresolved('query without a table')],
                    default => null,
                };
            }

            return ['k' => 'builder', 't' => $this->origin($this->nameTarget($this->args($call)[0]->value ?? null, $env, $self), $call, 'table')];
        }

        if ($class === 'Illuminate\\Support\\Facades\\Schema') {
            return in_array($method, ['connection'], true) ? ['k' => 'schema', 't' => $this->unresolved('schema builder')] : null;
        }

        if ($this->isModel($class)) {
            $target = $this->modelTarget($class);

            return match (true) {
                in_array($method, ['forSpace', 'make', 'new', 'newInstance'], true) => ['k' => 'model', 't' => $target],
                in_array($method, ['query', 'on', 'newQuery', 'where', 'whereIn', 'whereKey', 'with', 'withTrashed', 'lockForUpdate', 'select', 'orderBy'], true) => ['k' => 'builder', 't' => $this->origin($target, $call, 'model-query')],
                in_array($method, self::BUILDER_ONE, true) => ['k' => 'model', 't' => $this->origin($target, $call, 'model-query')],
                in_array($method, self::BUILDER_MANY, true) => ['k' => 'models', 't' => $this->origin($target, $call, 'model-query')],
                default => null,
            };
        }

        // A helper in a scanned class that declares what it returns: `Values::model($x)` returns a framework Model.
        return $this->returnBinding($class, $method);
    }

    /**
     * What a method of a scanned class returns: its declared type when that names an entity, else the merge of its
     * `return` expressions (bounded, memoized, recursion-guarded).
     *
     * @return ?array<string, mixed>
     */
    private function returnBinding(string $class, string $method): ?array
    {
        $declared = $this->declaredReturn($class, $method);
        $binding = $declared === null ? null : $this->bindingOfTypes($declared);

        if ($binding !== null && ! isset($binding['t']['unresolved'])) {
            return $binding;
        }
        $key = $class.'::'.$method;

        if (array_key_exists($key, $this->returns)) {
            return $this->returns[$key] ?? $binding;
        }

        if (isset($this->inferring[$key])) {
            return $binding;
        }
        $declaration = null;

        for ($current = $class, $guard = 0; $current !== null && isset($this->classes[$current]) && $guard < 12; $guard++) {
            $declaration = $this->classes[$current]['methods'][$method] ?? null;

            if ($declaration !== null) {
                break;
            }
            $current = $this->classes[$current]['parent'] ?? null;
        }

        if (! $declaration instanceof Node\Stmt\ClassMethod || $declaration->stmts === null) {
            return $binding;
        }
        $this->inferring[$key] = true;
        $collecting = $this->collectReads;
        $this->collectReads = false;
        $env = $this->parameterEnv($declaration->params, $key);
        $returns = [];
        $self = $current;
        $tracker = new class($this, $env, $returns, $self) extends NodeVisitorAbstract
        {
            /** @param array<string, ?array<string, mixed>> $env */
            public function __construct(private WriteOwnership $scanner, public array $env, public array &$returns, private ?string $self) {}

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                $this->scanner->trackOnly($node, $this->env, $this->self, $this->returns);

                return null;
            }
        };
        (new NodeTraverser($tracker))->traverse($declaration->stmts);
        unset($this->inferring[$key]);
        $this->collectReads = $collecting;
        $merged = $returns === [] || in_array(null, $returns, true) ? null : $this->merge($returns);

        return $this->returns[$key] = ($merged !== null && ! isset($merged['t']['unresolved']) ? $merged : null) ?? $binding;
    }

    /**
     * @param  array<string, ?array<string, mixed>>  $env
     * @param  list<?array<string, mixed>>  $returns
     *
     * @internal
     */
    public function trackOnly(Node $node, array &$env, ?string $self, array &$returns): void
    {
        $this->track($node, $env, $self);

        if ($node instanceof Node\Stmt\Return_ && $node->expr !== null) {
            $returns[] = $this->bind($node->expr, $env, $self);
        }
    }

    /** @return ?list<string> */
    private function declaredReturn(string $class, string $method): ?array
    {
        for ($current = $class, $guard = 0; $current !== null && isset($this->classes[$current]) && $guard < 12; $guard++) {
            $declaration = $this->classes[$current]['methods'][$method] ?? null;

            if ($declaration instanceof Node\Stmt\ClassMethod) {
                return $declaration->returnType === null ? null : $this->typeNames($declaration->returnType);
            }
            $current = $this->classes[$current]['parent'] ?? null;
        }

        return null;
    }

    /**
     * @param  array<string, ?array<string, mixed>>  $env
     * @return ?array<string, mixed>
     */
    private function bindMethod(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $call, array $env, ?string $self): ?array
    {
        if (! $call->name instanceof Node\Identifier) {
            return null;
        }
        $method = $call->name->toString();
        $isThis = $call->var instanceof Node\Expr\Variable && $call->var->name === 'this';

        // `$space->model('message')` / `$settings->model('attachment')`: the model class bound to an entity key.
        $entity = $method === 'model' && count($this->args($call)) === 1 ? $this->constant($this->args($call)[0]->value, $self) : null;

        if ($entity !== null && ! $isThis) {
            return ['k' => 'classstring', 't' => isset($this->logical[$entity.'s']) ? ['logical' => $entity.'s'] : $this->unresolved("model entity key [{$entity}] maps to no logical table")];
        }

        if ($isThis && $self !== null) {
            return $this->returnBinding($self, $method);
        }
        $receiver = $this->bind($call->var, $env, $self);

        if ($receiver === null) {
            return null;
        }

        switch ($receiver['k']) {
            case 'typed':
                return $this->returnBinding($receiver['class'], $method);

            case 'connection':
                return match ($method) {
                    'query' => ['k' => 'builder', 't' => $this->unresolved('query without a table')],
                    'table' => ['k' => 'builder', 't' => $this->origin($this->nameTarget($this->args($call)[0]->value ?? null, $env, $self), $call, 'table')],
                    'getSchemaBuilder' => ['k' => 'schema', 't' => $this->unresolved('schema builder')],
                    default => null,
                };

            case 'builder':
                if ($method === 'from') {
                    return ['k' => 'builder', 't' => $this->origin($this->nameTarget($this->args($call)[0]->value ?? null, $env, $self), $call, 'table')];
                }

                if (in_array($method, self::BUILDER_ONE, true)) {
                    return ['k' => 'model', 't' => $receiver['t']];
                }

                if (in_array($method, self::BUILDER_MANY, true)) {
                    return ['k' => 'models', 't' => $receiver['t']];
                }

                return in_array($method, self::BUILDER_KEEPS, true) ? $receiver : null;

            case 'model':
                if (in_array($method, ['newQuery', 'newModelQuery', 'newQueryWithoutScopes', 'newQueryWithoutScope', 'query'], true)) {
                    return ['k' => 'builder', 't' => $this->origin($receiver['t'], $call, 'model-query')];
                }

                if ($method === 'getConnection') {
                    return ['k' => 'connection', 't' => $receiver['t']];
                }

                return in_array($method, self::MODEL_KEEPS, true) ? $receiver : null;

            case 'models':
                return in_array($method, ['first', 'last', 'sole', 'firstOrFail', 'pop', 'shift', 'find'], true) ? ['k' => 'model', 't' => $receiver['t']] : null;
        }

        return null;
    }

    /**
     * The target a table-name expression names.
     *
     * @param  array<string, ?array<string, mixed>>  $env
     * @return array<string, mixed>
     */
    private function nameTarget(?Node $expr, array $env, ?string $self): array
    {
        $name = $expr === null ? null : $this->name($expr, $env, $self);

        if ($name === null) {
            return $this->unresolved('dynamic table name');
        }

        return $name;
    }

    /**
     * Resolve a scalar table-name helper using its actual arguments and literal defaults.
     * The return expression must itself resolve; a helper name is never permission to use a table.
     *
     * @param  array<string, ?array<string, mixed>>  $env
     * @return ?array<string, mixed>
     */
    private function returnedName(Node\Expr\MethodCall|Node\Expr\StaticCall $call, array $env, ?string $self): ?array
    {
        $collecting = $this->collectReads;
        $this->collectReads = false;

        try {
            return $this->inferReturnedName($call, $env, $self);
        } finally {
            $this->collectReads = $collecting;
        }
    }

    /**
     * @param  array<string, ?array<string, mixed>>  $env
     * @return ?array<string, mixed>
     */
    private function inferReturnedName(Node\Expr\MethodCall|Node\Expr\StaticCall $call, array $env, ?string $self): ?array
    {
        if (! $call->name instanceof Node\Identifier) {
            return null;
        }
        $method = $call->name->toString();
        $receiver = $call instanceof Node\Expr\MethodCall ? $this->bind($call->var, $env, $self) : null;
        $class = $call instanceof Node\Expr\StaticCall
            ? ($call->class instanceof Node\Name ? $this->className($call->class, $self) : null)
            : (($call->var instanceof Node\Expr\Variable && $call->var->name === 'this') ? $self : ($receiver['class'] ?? null));
        $key = 'name:'.$class.'::'.$method;

        if ($class === null || isset($this->inferring[$key])) {
            return null;
        }
        $declaration = $this->classes[$class]['methods'][$method] ?? null;

        if (! $declaration instanceof Node\Stmt\ClassMethod || $declaration->stmts === null) {
            return null;
        }
        $this->inferring[$key] = true;
        $locals = [];
        $arguments = $this->args($call);
        foreach ($declaration->params as $index => $parameter) {
            if (! $parameter->var instanceof Node\Expr\Variable || ! is_string($parameter->var->name)) {
                continue;
            }
            $argument = null;
            foreach ($arguments as $position => $candidate) {
                if (($candidate->name?->toString() ?? '') === $parameter->var->name || ($candidate->name === null && $position === $index)) {
                    $argument = $candidate->value;

                    break;
                }
            }
            $locals[$parameter->var->name] = $argument !== null
                ? ($this->bind($argument, $env, $self) ?? $this->nameBinding($argument, $env, $self))
                : ($parameter->default === null ? null : $this->nameBinding($parameter->default, [], $class));
        }
        $targets = [];
        foreach ($this->find($declaration->stmts, Node\Stmt\Return_::class) as $return) {
            $target = $return->expr === null ? null : $this->name($return->expr, $locals, $class);

            if ($target === null) {
                unset($this->inferring[$key]);

                return null;
            }
            $targets[] = ['k' => 'name', 't' => $target];
        }
        unset($this->inferring[$key]);

        return $this->merge($targets)['t'] ?? null;
    }

    /**
     * @param  array<string, ?array<string, mixed>>  $env
     * @return ?array<string, mixed> `['logical' => …]`, `['physical' => …]` or an unresolved target; null when not a name
     */
    private function name(Node $expr, array $env, ?string $self): ?array
    {
        switch (true) {
            case $expr instanceof Node\Scalar\String_:
                return $this->literalTarget($expr->value);

            case $expr instanceof Node\Expr\MethodCall:
                // `$space->table('logical')`, `$schema->table('logical')`: the logical name resolved through the space.
                if ($expr->name instanceof Node\Identifier && $expr->name->toString() === 'table') {
                    $argument = $this->args($expr)[0]->value ?? null;

                    if ($argument !== null) {
                        $inner = $this->constant($argument, $self);
                        $bound = $this->name($argument, $env, $self);

                        return $inner !== null ? ['logical' => $inner] : ($bound ?? $this->unresolved('dynamic space table'));
                    }
                }

                if ($expr->name instanceof Node\Identifier && $expr->name->toString() === 'getTable') {
                    $receiver = $this->bind($expr->var, $env, $self);

                    return $receiver !== null && in_array($receiver['k'], ['model', 'builder', 'modelclass'], true) ? $receiver['t'] : null;
                }

                return $this->returnedName($expr, $env, $self);

            case $expr instanceof Node\Expr\StaticCall:
                return $this->returnedName($expr, $env, $self);

            case $expr instanceof Node\Expr\ClassConstFetch:
            case $expr instanceof Node\Expr\BinaryOp\Concat:
                $value = $this->constant($expr, $self);

                return $value === null ? null : $this->literalTarget($value);

            case $expr instanceof Node\Expr\Variable:
                $binding = is_string($expr->name) ? ($env[$expr->name] ?? null) : null;

                return $binding !== null && $binding['k'] === 'name' ? $binding['t'] : null;

            case $expr instanceof Node\Expr\PropertyFetch:
                // A promoted/declared string property with a literal default: `private string $table = 'chatom_audit_records'`.
                if ($expr->var instanceof Node\Expr\Variable && $expr->var->name === 'this' && $self !== null && $expr->name instanceof Node\Identifier) {
                    for ($class = $self, $guard = 0; $class !== null && isset($this->classes[$class]) && $guard < 12; $guard++) {
                        if (isset($this->classes[$class]['props'][$expr->name->toString()])) {
                            return $this->literalTarget($this->classes[$class]['props'][$expr->name->toString()]);
                        }
                        $class = $this->classes[$class]['parent'] ?? null;
                    }
                }

                return null;
        }

        return null;
    }

    private function constant(Node $expr, ?string $self): ?string
    {
        return match (true) {
            $expr instanceof Node\Scalar\String_ => $expr->value,
            $expr instanceof Node\Expr\ClassConstFetch && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier => $this->classConstant($expr->class, $expr->name->toString(), $self),
            $expr instanceof Node\Expr\BinaryOp\Concat => ($left = $this->constant($expr->left, $self)) !== null && ($right = $this->constant($expr->right, $self)) !== null ? $left.$right : null,
            default => null,
        };
    }

    private function classConstant(Node\Name $class, string $name, ?string $self): ?string
    {
        $fqcn = $this->className($class, $self);

        for ($current = $fqcn, $guard = 0; $current !== null && isset($this->classes[$current]) && $guard < 12; $guard++) {
            if (isset($this->classes[$current]['consts'][$name])) {
                return $this->classes[$current]['consts'][$name];
            }
            $current = $this->classes[$current]['parent'] ?? null;
        }

        return null;
    }

    /** A literal is a physical table when a package declares it (or a logical suffix matches), else a logical name. */
    private function literalTarget(string $value): array
    {
        // `chatom_forum_topics as t`: the alias is not part of the table name.
        $value = preg_split('/\s+as\s+/i', trim($value))[0];

        if (isset($this->logical[$value])) {
            return ['logical' => $value];
        }

        return ['physical' => $value];
    }

    // ------------------------------------------------------------------ signatures

    /**
     * Public signatures that name a model another package owns: parameters, returns and properties, native and PHPDoc
     * generics. The members are the attributes/calls the method itself uses on that parameter.
     */
    private function signatures(Node\Stmt\ClassLike $type, string $fqcn, string $path, string $owner): void
    {
        $this->context = ['', $path, $owner];

        foreach ($type->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Property && $stmt->isPublic()) {
                foreach ($stmt->props as $prop) {
                    $this->signatureTypes($fqcn.'::$'.$prop->name->toString(), $stmt, 'var', $stmt->type === null ? [] : $this->typeNames($stmt->type), $stmt, []);
                }
            }

            if (! $stmt instanceof Node\Stmt\ClassMethod || ! $stmt->isPublic()) {
                continue;
            }
            $caller = $fqcn.'::'.$stmt->name->toString();

            foreach ($stmt->params as $param) {
                $slot = $param->var instanceof Node\Expr\Variable && is_string($param->var->name) ? '$'.$param->var->name : '$?';
                $this->signatureTypes($caller, $param, $slot, $param->type === null ? [] : $this->typeNames($param->type), $stmt, $this->usage($stmt, ltrim($slot, '$')));
            }
            $this->signatureTypes($caller, $stmt, 'return', $stmt->returnType === null ? [] : $this->typeNames($stmt->returnType), $stmt, []);
        }
    }

    /**
     * @param  list<string>  $native
     * @param  list<string>  $members
     */
    private function signatureTypes(string $caller, Node $node, string $slot, array $native, Node $docOwner, array $members): void
    {
        $classes = $native;

        foreach ((array) $docOwner->getAttribute('chatom_doc_types', []) as $doc) {
            if ($doc['slot'] === $slot || ($slot === 'var' && $doc['slot'] === 'var')) {
                array_push($classes, ...$doc['classes']);
            }
        }
        [, $path, $package] = $this->context;
        $own = explode('::', $caller)[0];

        foreach (array_unique($classes) as $class) {
            if ($class === $own || ! $this->isModel($class) || $this->extendsOrSame($own, $class)) {
                continue;
            }
            $target = $this->modelTarget($class);
            [$owner, $label] = $this->targetOwner($target);

            if ($owner === null || $owner === $package) {
                continue;
            }
            $key = implode("\0", [$path, $caller, $slot, $class]);
            $this->readsByFile[$path][$key] ??= [
                'kind' => 'signature',
                'file' => $path,
                'line' => $node->getStartLine(),
                'caller' => $caller,
                'package' => $package,
                'target' => $class,
                'target_owner' => $owner,
                'reason' => null,
                'members' => $members,
                'slot' => $slot,
                'origin' => null,
            ];
        }
    }

    private function extendsOrSame(string $class, string $other): bool
    {
        for ($current = $class, $guard = 0; $current !== null && $guard < 12; $guard++) {
            if ($current === $other) {
                return true;
            }
            $current = $this->classes[$current]['parent'] ?? null;
        }

        return false;
    }

    /**
     * What a method does with one parameter: attributes read (`$m->body`, `getAttribute('body')`) and other calls.
     *
     * @return list<string>
     */
    private function usage(Node\Stmt\ClassMethod $method, string $parameter): array
    {
        $used = [];

        foreach ($this->find($method->stmts ?? [], Node\Expr\PropertyFetch::class) as $fetch) {
            if ($fetch->var instanceof Node\Expr\Variable && $fetch->var->name === $parameter && $fetch->name instanceof Node\Identifier) {
                $used[] = $fetch->name->toString();
            }
        }

        foreach ([...$this->find($method->stmts ?? [], Node\Expr\MethodCall::class), ...$this->find($method->stmts ?? [], Node\Expr\NullsafeMethodCall::class)] as $call) {
            if ($call->var instanceof Node\Expr\Variable && $call->var->name === $parameter && $call->name instanceof Node\Identifier) {
                $literal = $this->args($call)[0]->value ?? null;
                $used[] = $call->name->toString().'('.($literal instanceof Node\Scalar\String_ ? $literal->value : '').')';
            }
        }
        $used = array_values(array_unique($used));
        sort($used);

        return $used;
    }

    // ------------------------------------------------------------------ read events

    /**
     * Tag a target with the node that created its builder and emit the read event of that creation point.
     *
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private function origin(array $target, Node $node, string $kind): array
    {
        $target['o'] = spl_object_id($node);
        $this->emitRead($kind, $node, $target, $target['o']);

        return $target;
    }

    /**
     * One read event: a first-party access to a table or model another package owns, or to an unresolvable one.
     *
     * @param  array<string, mixed>  $target
     */
    private function emitRead(string $kind, Node $node, array $target, ?int $origin = null, array $members = []): void
    {
        if (! $this->collectReads || $this->context[1] === '') {
            return;
        }
        [$caller, $path, $package] = $this->context;
        [$owner, $label] = $this->targetOwner($target);

        // A host bridge may query only its guarded external descriptor, even though the bridge is implemented in core.
        $hostSql = in_array(explode('::', $caller)[0], self::LEGACY_HOST_CLASSES, true)
            && in_array($kind, ['model-query', 'table', 'raw-table'], true);

        // Other own access is legal; an undeclared name is a framework table (jobs, cache).
        if (($owner === $package && ! $hostSql) || ($owner === null && ! isset($target['unresolved']))) {
            return;
        }
        $key = implode("\0", [$path, $node->getStartLine(), spl_object_id($node), $kind, $label]);
        $this->readsByFile[$path][$key] ??= [
            'kind' => $kind,
            'file' => $path,
            'line' => $node->getStartLine(),
            'caller' => $caller,
            'package' => $package,
            'target' => $label,
            'target_owner' => $owner,
            'reason' => $target['unresolved'] ?? null,
            'members' => $members,
            'origin' => $origin,
        ];
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array{0: ?string, 1: string} owner and a label
     */
    private function targetOwner(array $target): array
    {
        if (isset($target['logical'])) {
            return [$this->ownerOfLogicalName($target['logical']), 'logical:'.$target['logical']];
        }

        if (isset($target['physical'])) {
            return [$this->ownerOfPhysicalName($target['physical']), 'physical:'.$target['physical']];
        }

        return [null, 'unresolved:'.($target['unresolved'] ?? 'unknown')];
    }

    /**
     * Join/from with a literal table, and raw SQL reads: tables named by a literal in an unbound builder or statement.
     *
     * @param  array<string, ?array<string, mixed>>  $env
     */
    private function readCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $call, array $env, ?string $self): void
    {
        if (! $call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
            return;
        }
        $method = $call->name->toString();
        $first = $this->args($call)[0]->value ?? null;

        if ($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall) {
            $relation = in_array($method, ['getAttribute', 'getRelationValue', 'getRelation'], true)
                ? ($first instanceof Node\Scalar\String_ ? $first->value : null) : ($call->args === [] ? $method : null);

            if ($relation !== null) {
                $this->lazyRelation(new Node\Expr\PropertyFetch($call->var, $relation, $call->getAttributes()), $env, $self);
            }
        }

        if (in_array($method, ['from', 'join', 'leftJoin', 'rightJoin', 'crossJoin', 'joinSub', 'fromSub'], true) && $first !== null) {
            $literal = $this->constant($first, $self);
            $target = $literal === null ? $this->name($first, $env, $self) : $this->literalTarget(preg_split('/\s+as\s+/i', trim($literal))[0]);

            // A subquery is traversed separately. A named join is a read even when the
            // outer builder writes; `from` is the builder's target and shares its origin.
            if ($target !== null) {
                $origin = $method === 'from' ? spl_object_id($call) : null;
                $this->emitRead('table', $call, [...$target, 'o' => $origin], $origin);
            }

            return;
        }

        if (in_array($method, ['select', 'selectOne', 'cursor', 'scalar', 'selectRaw', 'whereRaw', 'orderByRaw', 'fromRaw', 'joinRaw', 'havingRaw', 'whereExists'], true) && $first !== null) {
            $sql = $this->sqlText($first, $self);

            if ($sql !== null && preg_match_all('/\b(?:from|join)\s+[`"\[]?([A-Za-z_][\w.]*)/i', $sql, $matches) > 0) {
                foreach ($matches[1] as $table) {
                    $this->emitRead('raw-table', $call, $this->literalTarget($table));
                }
            }
        }
    }

    /** The static text of a SQL expression: literals, constant concatenation and an interpolated string's literal parts. */
    private function sqlText(Node $expr, ?string $self): ?string
    {
        return match (true) {
            $expr instanceof Node\Scalar\String_ => $expr->value,
            $expr instanceof Node\Scalar\InterpolatedString => implode(' ? ', array_map(static fn (Node $part): string => $part instanceof Node\InterpolatedStringPart ? $part->value : '', $expr->parts)),
            $expr instanceof Node\Expr\BinaryOp\Concat => ($this->sqlText($expr->left, $self) ?? ' ? ').($this->sqlText($expr->right, $self) ?? ' ? '),
            $expr instanceof Node\Expr\ClassConstFetch => $this->constant($expr, $self),
            default => null,
        };
    }

    /**
     * `$foreignModel->relation` on a model another package owns: a lazy relation load.
     *
     * @param  array<string, ?array<string, mixed>>  $env
     */
    private function lazyRelation(Node\Expr\PropertyFetch $fetch, array $env, ?string $self): void
    {
        $receiver = $this->bind($fetch->var, $env, $self);
        $class = $receiver !== null && in_array($receiver['k'], ['model'], true) ? ($receiver['t']['model'] ?? null) : null;

        if ($class === null || ! $fetch->name instanceof Node\Identifier) {
            return;
        }
        $name = $fetch->name->toString();

        for ($current = $class, $guard = 0; $current !== null && isset($this->classes[$current]) && $guard < 12; $guard++) {
            $declaration = $this->classes[$current]['methods'][$name] ?? null;

            if ($declaration instanceof Node\Stmt\ClassMethod && $declaration->returnType !== null
                && array_filter($this->typeNames($declaration->returnType), static fn (string $type): bool => str_starts_with($type, 'Illuminate\\Database\\Eloquent\\Relations\\')) !== []) {
                $target = $receiver['t'];
                foreach ($declaration->getAttribute('chatom_doc_types', []) as $doc) {
                    foreach ($doc['classes'] as $type) {
                        if ($this->isModel($type)) {
                            $candidate = $this->modelTarget($type);

                            if (($candidate['logical'] ?? $candidate['physical'] ?? null) !== null) {
                                $target = $candidate;

                                break 2;
                            }
                        }
                    }
                }
                $this->emitRead('lazy-relation', $fetch, [...$target, 'relation' => $name], null, [$name]);

                return;
            }
            $current = $this->classes[$current]['parent'] ?? null;
        }
    }

    // ------------------------------------------------------------------ sinks

    /** @param array<string, ?array<string, mixed>> $env */
    private function methodSink(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $call, array $env, string $caller, string $path, string $owner, ?string $self): void
    {
        if (! $call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
            return;
        }
        $method = $call->name->toString();
        $receiver = $this->bind($call->var, $env, $self);

        if ($receiver === null) {
            return;
        }

        switch ($receiver['k']) {
            case 'builder':
                if (isset(self::BUILDER_SINKS[$method])) {
                    $this->record($call, self::BUILDER_SINKS[$method], $method, $receiver['t'], $caller, $path, $owner);
                }

                break;

            case 'model':
                if (isset(self::MODEL_SINKS[$method])) {
                    $this->record($call, self::MODEL_SINKS[$method], $method, $receiver['t'], $caller, $path, $owner);
                }

                break;

            case 'connection':
                if (in_array($method, self::RAW_SINKS, true)) {
                    $this->rawSink($call, $method, $caller, $path, $owner, $env, $self);
                }

                break;

            case 'schema':
                if (isset(self::SCHEMA_SINKS[$method]) && ($method !== 'table' || count($this->args($call)) >= 2)) {
                    $this->record($call, self::SCHEMA_SINKS[$method], $method, $this->nameTarget($this->args($call)[0]->value ?? null, $env, $self), $caller, $path, $owner);
                }

                break;
        }
    }

    /** @param array<string, ?array<string, mixed>> $env */
    private function staticSink(Node\Expr\StaticCall $call, array $env, string $caller, string $path, string $owner, ?string $self): void
    {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
            return;
        }
        $class = $this->className($call->class, $self);
        $method = $call->name->toString();

        if ($class === 'Illuminate\\Support\\Facades\\Schema') {
            if (isset(self::SCHEMA_SINKS[$method]) && ($method !== 'table' || count($this->args($call)) >= 2)) {
                $this->record($call, self::SCHEMA_SINKS[$method], $method, $this->nameTarget($this->args($call)[0]->value ?? null, $env, $self), $caller, $path, $owner);
            }

            return;
        }

        if ($class === 'Illuminate\\Support\\Facades\\DB') {
            if (in_array($method, self::RAW_SINKS, true)) {
                $this->rawSink($call, $method, $caller, $path, $owner, $env, $self);
            }

            return;
        }

        if ($class !== null && $this->isModel($class) && isset(self::MODEL_STATIC_SINKS[$method])) {
            $this->record($call, self::MODEL_STATIC_SINKS[$method], $method, $this->modelTarget($class), $caller, $path, $owner);
        }
    }

    /**
     * A statement run through a connection. Transaction control and reads are no data mutation; a mutation whose
     * leading literal names its table resolves like any literal; a statement not known at its start stays unresolved.
     *
     * @param  array<string, ?array<string, mixed>>  $env
     */
    private function rawSink(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $call, string $method, string $caller, string $path, string $owner, array $env, ?string $self): void
    {
        $statement = $this->args($call)[0]->value ?? null;
        $prefix = $statement === null ? null : $this->leadingLiteral($statement, $self);
        $keyword = $prefix === null ? '' : strtolower(strtok(ltrim($prefix), " \t\n(") ?: '');

        if (in_array($keyword, ['savepoint', 'rollback', 'release', 'begin', 'commit', 'start', 'set', 'pragma', 'select', 'show', 'lock', 'unlock', 'explain'], true)) {
            return;
        }

        if ($prefix !== null && preg_match('/^\s*(?:insert\s+(?:ignore\s+|or\s+\w+\s+)?into|update|delete\s+from|replace\s+into|truncate(?:\s+table)?|alter\s+table|create\s+(?:unique\s+)?(?:table|index)(?:\s+if\s+not\s+exists)?|drop\s+(?:table|index)(?:\s+if\s+exists)?)\s+[`"\[]?([\w.]+)/i', $prefix, $match) === 1 && ! in_array($keyword, ['create', 'drop'], true)) {
            $this->record($call, 'raw-sql', $method, $this->literalTarget($match[1]), $caller, $path, $owner);

            return;
        }
        $this->record($call, 'raw-sql', $method, $this->unresolved($prefix === null ? 'raw SQL statement unknown at its start' : 'raw SQL mutation without a literal table'), $caller, $path, $owner);
    }

    /** The statement text known from the start of an expression: a literal, a constant concatenation or an interpolated string's head. */
    private function leadingLiteral(Node $expr, ?string $self): ?string
    {
        return match (true) {
            $expr instanceof Node\Scalar\String_ => $expr->value,
            $expr instanceof Node\Scalar\InterpolatedString => ($expr->parts[0] ?? null) instanceof Node\InterpolatedStringPart ? $expr->parts[0]->value : null,
            $expr instanceof Node\Expr\BinaryOp\Concat => ($left = $this->constant($expr->left, $self)) !== null ? $left.($this->leadingLiteral($expr->right, $self) ?? '') : $this->leadingLiteral($expr->left, $self),
            $expr instanceof Node\Expr\ClassConstFetch => $this->constant($expr, $self),
            default => null,
        };
    }

    /**
     * The ordinary arguments of a call: none for a first-class callable or partial application (`f(...)`), which the
     * parser refuses to enumerate.
     *
     * @return list<Node\Arg>
     */
    private function args(Node\Expr\CallLike $call): array
    {
        return $call->isFirstClassCallable() || $call->isPartialFunctionApplication() ? [] : array_values($call->getArgs());
    }

    /** @param array<string, mixed> $target */
    private function record(Node $sink, string $family, string $method, array $target, string $caller, string $path, string $owner): void
    {
        $targetOwner = null;
        $label = '';

        if (isset($target['logical'])) {
            $targetOwner = $this->ownerOfLogicalName($target['logical']);
            $label = 'logical:'.$target['logical'];
        } elseif (isset($target['physical'])) {
            $targetOwner = $this->ownerOfPhysicalName($target['physical']);
            $label = 'physical:'.$target['physical'];
        } else {
            $label = 'unresolved:'.($target['unresolved'] ?? 'unknown');
        }

        if ($label !== '' && ! str_starts_with($label, 'unresolved:') && $targetOwner === null) {
            $label .= ' (no owner)';
        }

        if (isset($target['o'])) {
            $this->writeCovered[$target['o']] = true;
        }
        $this->sinksByFile[$path][] = [
            'file' => $path,
            'line' => $sink->getStartLine(),
            'caller' => $caller,
            'package' => $owner,
            'family' => $family,
            'sink' => $method,
            'target' => $label,
            'target_owner' => $targetOwner,
            'status' => '',
            'digest' => sha1($this->printer->prettyPrintExpr($sink instanceof Node\Expr ? $sink : new Node\Scalar\String_(''))),
            'reason' => isset($target['unresolved']) ? $target['unresolved'] : null,
        ];
    }

    // ------------------------------------------------------------------ classification

    /**
     * @param  Registries  $registries
     * @return Report
     */
    private function classify(array $registries): array
    {
        $violations = array_values($this->contractViolations);
        $pending = [];
        $matched = ['seams' => [], 'adapters' => [], 'legacy' => []];
        $sinks = $this->sinks;
        usort($sinks, static fn (array $a, array $b): int => [$a['file'], $a['line'], $a['digest']] <=> [$b['file'], $b['line'], $b['digest']]);
        $firstParty = $this->catalogue->owners();

        foreach ($sinks as $index => $sink) {
            $where = "{$sink['file']}:{$sink['line']} {$sink['caller']}";
            $known = $sink['target_owner'];

            if ($known !== null && in_array(explode('::', $sink['caller'])[0], self::LEGACY_HOST_CLASSES, true)) {
                $sinks[$index]['status'] = 'foreign';
                $violations[] = "{$where}: legacy host bridge cannot write a first-party target ({$sink['target']})";

                continue;
            }

            if (str_ends_with($sink['caller'], '::projectAction') && is_a(explode('::', $sink['caller'])[0], 'Chatom\\Documents\\Contracts\\ExtensionHandlerV2', true)) {
                $violations[] = "{$where}: readonly projectAction cannot write owned state";
            }

            if ($known !== null && $known === $sink['package']) {
                $sinks[$index]['status'] = 'own';

                continue;
            }

            if ($known !== null) {
                // A positively identified foreign table stays a violation: no registry row or annotation authorizes it
                // except an exact starting-debt row of write-seams.json (frozen, migration_pending).
                $seam = $this->findRow($registries['seams'], $sink, $matched['seams'], true);

                if ($seam !== null) {
                    $sinks[$index]['status'] = 'migration_pending';
                    $pending[] = "{$where} {$sink['family']} → {$sink['target']} (owner {$known})";

                    continue;
                }
                $sinks[$index]['status'] = 'foreign';
                $violations[] = "{$where}: {$sink['family']} writes {$sink['target']} owned by {$known}, not by {$sink['package']}";

                continue;
            }

            // No owner resolved: unresolved dynamic target, or a name no package declares.
            $legacy = $this->findRow($registries['legacy'], $sink, $matched['legacy'], false, true);
            $adapter = $legacy === null ? $this->findRow($registries['adapters'], $sink, $matched['adapters'], false, true) : null;
            $seam = $this->findRow($registries['seams'], $sink, $matched['seams'], true);

            if ($seam !== null && ($legacy !== null || $adapter !== null)) {
                $violations[] = "{$where}: {$sink['family']} is both migration debt and a host/permanent adapter sink (first-party debt cannot be reclassified as compatibility)";
                $sinks[$index]['status'] = 'laundering';

                continue;
            }

            if ($legacy !== null) {
                $sinks[$index]['status'] = 'host-adapter';
            } elseif ($adapter !== null) {
                $sinks[$index]['status'] = 'adapter';
            } elseif ($seam !== null) {
                $sinks[$index]['status'] = 'migration_pending';
                $pending[] = "{$where} {$sink['family']} → {$sink['target']}";
            } else {
                $sinks[$index]['status'] = 'unresolved';
                $violations[] = "{$where}: {$sink['family']} target is unresolved ({$sink['reason']}); resolve the owner or register an exact reviewed adapter";
            }
        }

        array_push($violations, ...$this->registryViolations($registries, $matched, $sinks, $firstParty));
        $this->annotationViolations($registries, $sinks, $violations);
        sort($violations);
        sort($pending);

        return ['sinks' => array_values($sinks), 'violations' => array_values(array_unique($violations)), 'pending' => $pending, 'methods' => $this->reportedDigests($registries, $sinks)];
    }

    /**
     * The registry row that exactly names a sink (caller, family and sink AST digest) and is not used yet.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int, true>  $used
     * @param  Sink  $sink
     * @return ?array<string, mixed>
     */
    private function findRow(array $rows, array $sink, array &$used, bool $seam, bool $methodScoped = false): ?array
    {
        foreach ($rows as $index => $row) {
            $caller = $seam ? ($row['caller'] ?? null) : ($row['method'] ?? null);

            if ($caller !== $sink['caller']) {
                continue;
            }

            if ($seam) {
                if (($row['sink_family'] ?? null) !== $sink['family'] || ($row['sink_ast_digest'] ?? null) !== $sink['digest'] || ($row['package'] ?? null) !== $sink['package']) {
                    continue;
                }
            } else {
                $families = (array) ($row['sink_families'] ?? $row['operations'] ?? []);

                if (! in_array($sink['family'], $families, true) || ! $this->methodDigestMatches($row, $sink['caller'])) {
                    continue;
                }
            }
            $used[$index] = true;

            return $row;
        }

        return null;
    }

    /** @var array<string, string> */
    private array $digests = [];

    /** The digest of a method's AST (comments and positions ignored), computed on demand. */
    private function methodDigest(string $caller): ?string
    {
        if (! isset($this->methods[$caller])) {
            return null;
        }

        return $this->digests[$caller] ??= sha1($this->printer->prettyPrint([$this->methods[$caller]['node']]));
    }

    /**
     * Digests of the methods that matter to a report: callers of a sink and every method a registry row names.
     *
     * @param  Registries  $registries
     * @param  array<int, Sink>  $sinks
     * @return array<string, string>
     */
    private function reportedDigests(array $registries, array $sinks): array
    {
        $names = array_column($sinks, 'caller');

        foreach ([...$registries['adapters'], ...$registries['legacy']] as $row) {
            array_push($names, (string) ($row['method'] ?? ''), (string) ($row['guard_method'] ?? ''));
        }
        $digests = [];

        foreach (array_unique($names) as $name) {
            if (($digest = $this->methodDigest($name)) !== null) {
                $digests[$name] = $digest;
            }
        }

        return $digests;
    }

    /** @param array<string, mixed> $row */
    private function methodDigestMatches(array $row, string $caller): bool
    {
        return isset($this->methods[$caller]) && ($row['method_ast_digest'] ?? $row['structural_digest'] ?? null) === $this->methodDigest($caller);
    }

    /**
     * Stale, malformed and laundering registry rows.
     *
     * @param  Registries  $registries
     * @param  array{seams: array<int, true>, adapters: array<int, true>, legacy: array<int, true>}  $matched
     * @param  list<Sink>  $sinks
     * @param  list<string>  $firstParty
     * @return list<string>
     */
    private function registryViolations(array $registries, array $matched, array $sinks, array $firstParty): array
    {
        $violations = [];

        foreach ($registries['seams'] as $index => $row) {
            $name = 'write-seams.json '.($row['caller'] ?? '?').' ('.($row['sink_family'] ?? '?').')';

            if (! isset($matched['seams'][$index])) {
                $violations[] = "{$name}: stale row, no sink with this caller, family and digest remains (migrate or remove the debt)";
            }

            // A row names another first-party package, or (kind own-unresolved) the package's own generic child state
            // whose target the scanner cannot resolve; neither is ever a host-compatibility exception.
            $own = ($row['kind'] ?? '') === 'own-unresolved';

            if (! in_array($row['target_owner'] ?? null, $firstParty, true) || (($row['target_owner'] ?? null) === ($row['package'] ?? null)) !== $own) {
                $violations[] = "{$name}: target_owner must be another first-party package (the same package only for kind own-unresolved)";
            }

            if (! $this->testExists((string) ($row['regression_test'] ?? ''))) {
                $violations[] = "{$name}: regression_test does not exist";
            }

            if (($row['sink_ast_digest'] ?? null) === null) {
                $violations[] = "{$name}: sink_ast_digest is not filled";
            }
        }

        foreach ($registries['adapters'] as $index => $row) {
            $name = 'write-adapters.json '.($row['method'] ?? '?');

            if (! isset($matched['adapters'][$index])) {
                $violations[] = "{$name}: stale entry or changed method digest";
            }

            if (empty($row['components']) || empty($row['sink_families']) || empty($row['test']) || empty($row['reason'])) {
                $violations[] = "{$name}: owner component set, sink family, reason and executable test are mandatory";
            }

            if (! isset($row['package']) || ! in_array($row['package'], $firstParty, true)) {
                $violations[] = "{$name}: package must be a first-party owner";
            } elseif (isset($row['guard_method'])) {
                // A schema executor runs steps of every component: the permitted set is finite, and the named guard method
                // (digest-pinned) is what compares the logical table to the step's own component before any write.
                $guard = (string) $row['guard_method'];

                if (! isset($this->methods[$guard]) || ($row['guard_method_ast_digest'] ?? null) !== $this->methodDigest($guard)) {
                    $violations[] = "{$name}: guard_method is missing or its digest changed";
                }

                if (array_diff((array) ($row['components'] ?? []), array_keys($this->components)) !== []) {
                    $violations[] = "{$name}: components must be declared schema components";
                }
            } elseif (! $this->ownedBy($row)) {
                $violations[] = "{$name}: package must own every permitted component";
            }

            if (! $this->testExists((string) ($row['test'] ?? ''))) {
                $violations[] = "{$name}: the executable invariant test does not exist";
            }
        }

        foreach ($registries['legacy'] as $index => $row) {
            $name = 'legacy-host-adapters.json '.($row['method'] ?? '?');
            $class = explode('::', (string) ($row['method'] ?? ''))[0];

            if (($row['file'] ?? null) !== ($this->classes[$class]['path'] ?? null)) {
                $violations[] = "{$name}: stale or moved host adapter file";
            }

            if (! isset($matched['legacy'][$index]) && array_intersect((array) ($row['operations'] ?? []), ['model-save', 'model-create', 'query-delete']) !== []) {
                $violations[] = "{$name}: stale entry, changed method digest or a sink family outside the registered operations";
            }

            if (! $this->methodDigestMatches($row, (string) ($row['method'] ?? '')) || ! $this->legacyGuarded((string) ($row['method'] ?? ''))
                || ($row['guard_method'] ?? null) !== self::LEGACY_HOST_CLASSES[0].'::guard'
                || ($row['guard_method_ast_digest'] ?? null) !== $this->methodDigest(self::LEGACY_HOST_CLASSES[0].'::guard')) {
                $violations[] = "{$name}: missing guard or changed structural/guard digest";
            }

            if (! in_array($class, self::LEGACY_HOST_CLASSES, true)) {
                $violations[] = "{$name}: only the exact legacy host adapter classes may be registered";
            }
            $method = explode('::', (string) ($row['method'] ?? ''))[1] ?? '';

            if (($row['operations'] ?? []) !== (self::LEGACY_OPERATIONS[$method] ?? null)) {
                $violations[] = "{$name}: unmodeled host operations or moved method";
            }

            if (empty($row['guard']) || empty($row['test']) || empty($row['operations'])) {
                $violations[] = "{$name}: guard diagnostic, operations and test are mandatory";
            } elseif (! $this->testExists((string) $row['test'])) {
                $violations[] = "{$name}: the executable test does not exist";
            } elseif (isset($this->methods[$row['method']]) && ! $this->methodSource($row['method'], (string) $row['guard'])) {
                $violations[] = "{$name}: the guard diagnostic does not appear in the method";
            }

            if (in_array($row['host_owner'] ?? null, $firstParty, true) || empty($row['host_owner'])) {
                $violations[] = "{$name}: a first-party owner cannot be a host-compatibility owner";
            }

            foreach ($registries['seams'] as $seam) {
                if (isset($row['method']) && $row['method'] === ($seam['caller'] ?? null) && isset($this->methods[$row['method']])) {
                    $violations[] = "{$name}: the method is first-party migration debt and cannot be reclassified as host compatibility";
                }
            }
        }

        return $violations;
    }

    /** `path/to/Test.php` or `path/to/Test.php::test name`: the file exists and names the test. */
    private function testExists(string $reference): bool
    {
        [$file, $name] = explode('::', $reference, 2) + [1 => null];
        $path = $this->catalogue->root.'/'.$file;

        return $file !== '' && is_file($path) && ($name === null || str_contains((string) file_get_contents($path), $name));
    }

    /** @param array<string, mixed> $row */
    private function ownedBy(array $row): bool
    {
        foreach ((array) ($row['components'] ?? []) as $component) {
            if (($this->components[$component] ?? null) !== $row['package']) {
                return false;
            }
        }

        return true;
    }

    private function methodSource(string $method, string $guard): bool
    {
        [$class, $name] = explode('::', $method) + [1 => ''];
        $declaration = $this->classes[$class]['methods'][$name] ?? null;

        return $declaration instanceof Node\Stmt\ClassMethod
            && str_contains($this->printer->prettyPrint([$declaration]), $guard);
    }

    /** The first executable statement must validate the exact external descriptor, before any SQL or bridge. */
    private function legacyGuarded(string $method): bool
    {
        if (! isset($this->methods[$method])) {
            return false;
        }
        $declaration = $this->methods[$method]['node'];
        $first = $declaration->stmts[0] ?? null;
        $expression = $first instanceof Node\Stmt\Expression ? $first->expr : null;
        $call = $expression instanceof Node\Expr\Assign ? $expression->expr : $expression;

        $class = explode('::', $method)[0];

        if (! $call instanceof Node\Expr\MethodCall) {
            return false;
        }
        $receiver = $call->var;
        $validReceiver = $class === self::LEGACY_HOST_CLASSES[0]
            ? $receiver instanceof Node\Expr\Variable && $receiver->name === 'this'
            : $class === self::LEGACY_HOST_CLASSES[1] && $receiver instanceof Node\Expr\PropertyFetch
                && $receiver->var instanceof Node\Expr\Variable && $receiver->var->name === 'this'
                && $receiver->name instanceof Node\Identifier && $receiver->name->toString() === 'states';

        return $validReceiver && $call->name instanceof Node\Identifier && $call->name->toString() === 'guard'
            && ($call->args[2]->value ?? null) instanceof Node\Scalar\String_
            && in_array($call->args[2]->value->value, ['LEGACY_HOST_NODE_REQUIRED', 'LEGACY_HOST_EXTENSION_REQUIRED'], true);
    }

    /** Closed first-party policy; import aliases and FQCN strings are inspected in the same resolved AST. */
    private function legacyContracts(): array
    {
        $legacy = ['Chatom\\Documents\\Contracts\\ExtensionHandler', 'Chatom\\Documents\\Contracts\\ProjectsActionState',
            'Chatom\\Messages\\Contracts\\MessagePurgeMember', 'Chatom\\Messages\\Contracts\\MessageLookup',
            'Chatom\\Channels\\Contracts\\ChannelLookup', 'Chatom\\Messages\\Contracts\\MessageTransitions',
            'Chatom\\Messages\\MessageVisibility', 'Chatom\\Messages\\ViewerProjection'];
        $violations = [];
        foreach ($this->asts as $path => $entry) {
            if (in_array($entry['owner'], ['core', 'testkit'], true)) {
                continue;
            }
            foreach ([Node\Name::class, Node\Scalar\String_::class, Node\Expr\PropertyFetch::class, Node\Expr\MethodCall::class, Node\Arg::class] as $type) {
                foreach ($this->find($entry['ast'], $type) as $node) {
                    $name = $node instanceof Node\Name ? $node->toString() : ($node instanceof Node\Scalar\String_ ? ltrim($node->value, '\\') : '');
                    $model = $node instanceof Node\Expr\PropertyFetch && $node->name instanceof Node\Identifier && $node->name->toString() === 'stateModel';
                    $storage = $node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toString() === 'storage'
                        && isset($node->args[1]) && ! $node->args[1]->value instanceof Node\Expr\ConstFetch;

                    $named = $node instanceof Node\Arg && $node->name?->toString() === 'stateModel'
                        && ! ($node->value instanceof Node\Expr\ConstFetch && $node->value->name->toLowerString() === 'null');

                    if (in_array($name, $legacy, true) || $model || $storage || $named) {
                        $violations[] = "{$path}:{$node->getStartLine()}: first-party legacy model SPI is host-only; use owner stores and immutable ports";
                    }
                }
            }
        }

        return array_values(array_unique($violations));
    }

    /**
     * `@chatom-write-owner <component>` is never sufficient: it must match a registry row of that exact method.
     *
     * @param  Registries  $registries
     * @param  list<Sink>  $sinks
     * @param  list<string>  $violations
     */
    private function annotationViolations(array $registries, array $sinks, array &$violations): void
    {
        $registered = array_merge(array_column($registries['adapters'], 'method'), array_column($registries['legacy'], 'method'));

        foreach ($this->methods as $method => $facts) {
            if (preg_match('/@chatom-write-owner\s+(\S+)/', $facts['doc'], $match) !== 1) {
                continue;
            }
            $row = null;

            foreach ($registries['adapters'] as $candidate) {
                if (($candidate['method'] ?? null) === $method) {
                    $row = $candidate;
                }
            }

            if (! in_array($method, $registered, true)) {
                $violations[] = "{$facts['file']} {$method}: @chatom-write-owner {$match[1]} has no exact write-adapters.json row (an annotation never authorizes by itself)";
            } elseif ($row !== null && ! in_array($match[1], (array) ($row['components'] ?? []), true)) {
                $violations[] = "{$facts['file']} {$method}: @chatom-write-owner {$match[1]} is outside the registered components";
            }
        }
    }
}
