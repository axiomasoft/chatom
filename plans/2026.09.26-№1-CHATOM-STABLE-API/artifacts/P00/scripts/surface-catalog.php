<?php

declare(strict_types=1);

/*
 * Surface catalog (PLAN2.P00.2): every PHP type under packages/<p>/src, who references it across
 * package boundaries, foreign-namespace types, and owners of external surfaces (tables, config
 * keys, publish tags, artisan commands, routes, event wire names).
 *
 * Usage: php surface-catalog.php --root=<repo> --out=<file.json> [--ts=<ts-imports.json>]
 *
 * Static analysis only (nikic/php-parser from <root>/vendor); walks `git ls-files`, so vendor
 * and node_modules never enter the catalog. Output is deterministic: sorted arrays, recursively
 * sorted objects, no timestamps, repository-relative paths.
 */

use Composer\InstalledVersions;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

$options = getopt('', ['root:', 'out:', 'ts::']);
$root = rtrim((string) ($options['root'] ?? getcwd()), '/');
$out = (string) ($options['out'] ?? '');
if ($out === '' || ! is_file("$root/vendor/autoload.php")) {
    fwrite(STDERR, "usage: php surface-catalog.php --root=<repo with vendor/> --out=<file.json> [--ts=<json>]\n");
    exit(2);
}
require "$root/vendor/autoload.php";
if (! class_exists(ParserFactory::class)) {
    fwrite(STDERR, "nikic/php-parser is not installed in $root/vendor — stop (research/P00-design.md §4 P00.2)\n");
    exit(3);
}
$scannerFile = "$root/tests/Arch/Support/ArchitectureGateScanner.php";
if (! class_exists(Chatom\Tests\Arch\Support\ArchitectureGateScanner::class)) {
    require_once $scannerFile;
}

/** Package roots whose own namespace is expected (ADR-0004 COMPANION_PREFIXES, D21 layout). */
const OWN_ROOT = ['forum' => 'Forum', 'poll' => 'Poll', 'voice' => 'Voice', 'push' => 'Push'];
/** Packages that still publish into core's `Chatom\` namespace: every type is foreign. */
const NO_OWN_ROOT = ['attachments', 'delivery', 'presence', 'search'];
const SNAPSHOT_FQCN_SECTIONS = ['contracts', 'facade', 'exceptions', 'enums'];

function gitFiles(string $root, string ...$patterns): array
{
    $cmd = 'git -C '.escapeshellarg($root).' ls-files -- '.implode(' ', array_map('escapeshellarg', $patterns));
    $lines = array_filter(explode("\n", (string) shell_exec($cmd)), static fn (string $line): bool => $line !== '');
    sort($lines, SORT_STRING);

    return array_values($lines);
}

function packageOf(string $path): string
{
    return explode('/', $path)[1];
}

function sortRecursive(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    $value = array_map('sortRecursive', $value);
    if (array_is_list($value)) {
        if ($value !== [] && ! is_array($value[0])) {
            sort($value, SORT_STRING);
        } else {
            usort($value, static fn (mixed $a, mixed $b): int => strcmp(json_encode($a), json_encode($b)));
        }

        return $value;
    }
    ksort($value, SORT_STRING);

    return $value;
}

function literal(?Node $node): ?string
{
    return $node instanceof Node\Scalar\String_ ? $node->value : null;
}

/** String class constants (`FQCN::NAME` => value), filled by collect(); resolves `Model::TABLE`. */
$GLOBALS['classConstants'] = [];

/** First argument as a table name: 'x', $panel->table('x') or Model::TABLE (string constant). */
function tableArg(Node\Expr\CallLike $call): ?string
{
    if ($call->isFirstClassCallable()) {
        return null;
    }
    $args = $call->getArgs();
    if ($args === []) {
        return null;
    }
    $value = $args[0]->value;
    if (($text = literal($value)) !== null) {
        return $text;
    }
    if ($value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name\FullyQualified
        && $value->name instanceof Node\Identifier) {
        return $GLOBALS['classConstants'][$value->class->toString().'::'.$value->name->toString()] ?? null;
    }
    if ($value instanceof Node\Expr\MethodCall && $value->name instanceof Node\Identifier
        && ! $value->isFirstClassCallable()
        && $value->name->toString() === 'table' && isset($value->getArgs()[0])) {
        return literal($value->getArgs()[0]->value);
    }

    return null;
}

/** Schema::create(), $schema->create(), X::schema(..)->create(), Schema::connection(..)->create(). */
function isSchemaBuilder(Node\Expr\CallLike $call, ?string $class): bool
{
    if ($class === 'Schema') {
        return true;
    }
    if (! $call instanceof Node\Expr\MethodCall) {
        return false;
    }
    $var = $call->var;
    if ($var instanceof Node\Expr\Variable) {
        return $var->name === 'schema';
    }

    return ($var instanceof Node\Expr\MethodCall || $var instanceof Node\Expr\StaticCall)
        && $var->name instanceof Node\Identifier
        && in_array($var->name->toString(), ['schema', 'connection'], true);
}

function layerOf(string $fqcn): string
{
    $scanner = Chatom\Tests\Arch\Support\ArchitectureGateScanner::class;
    $starts = static fn (array $prefixes): bool => array_filter($prefixes, static fn (string $p): bool => str_starts_with($fqcn, $p)) !== [];

    return match (true) {
        str_starts_with($fqcn, 'Chatom\\Contracts\\') => 'contract',
        str_starts_with($fqcn, 'Chatom\\Facades\\') => 'facade',
        str_starts_with($fqcn, 'Chatom\\Data\\') => 'data',
        in_array($fqcn, $scanner::IMPLEMENTER_PUBLIC_CLASSES, true), $starts($scanner::IMPLEMENTER_PUBLIC_PREFIXES) => 'implementer-public',
        $starts($scanner::INTERNAL_CORE_PREFIXES) => 'internal-core',
        default => 'unknown',
    };
}

function foreignNamespace(string $package, string $fqcn): bool
{
    $segment = explode('\\', $fqcn)[1] ?? '';
    if (in_array($package, NO_OWN_ROOT, true)) {
        return true;
    }
    if (isset(OWN_ROOT[$package])) {
        return $segment !== OWN_ROOT[$package];
    }

    return $package === 'core' && in_array($segment, OWN_ROOT, true);
}

function collect(string $root, array $srcFiles): array
{
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $finder = new NodeFinder();
    $types = [];
    $refs = [];   // path => list<fqcn>
    foreach ($srcFiles as $path) {
        $ast = $parser->parse((string) file_get_contents("$root/$path")) ?? [];
        $uses = [];
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Use_::class) as $use) {
            foreach ($use->uses as $item) {
                $uses[] = $item->name->toString();
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\GroupUse::class) as $group) {
            foreach ($group->uses as $item) {
                $uses[] = $group->prefix->toString().'\\'.$item->name->toString();
            }
        }
        $traverser = new NodeTraverser(new NameResolver());
        $ast = $traverser->traverse($ast);
        foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $node) {
            if ($node->name === null) {
                continue;
            }
            $fqcn = $node->namespacedName->toString();
            foreach ($node->getConstants() as $constants) {
                foreach ($constants->consts as $const) {
                    if (($value = literal($const->value)) !== null) {
                        $GLOBALS['classConstants'][$fqcn.'::'.$const->name->toString()] = $value;
                    }
                }
            }
            $types[$fqcn] = [
                'fqcn' => $fqcn,
                'package' => packageOf($path),
                'path' => $path,
                'kind' => match (true) {
                    $node instanceof Node\Stmt\Interface_ => 'interface',
                    $node instanceof Node\Stmt\Enum_ => 'enum',
                    $node instanceof Node\Stmt\Trait_ => 'trait',
                    default => 'class',
                },
                'final' => $node instanceof Node\Stmt\Class_ && $node->isFinal(),
                'abstract' => $node instanceof Node\Stmt\Class_ && $node->isAbstract(),
                'readonly' => $node instanceof Node\Stmt\Class_ && $node->isReadonly(),
            ];
        }
        $names = array_map(static fn (Node\Name $name): string => $name->toString(),
            $finder->findInstanceOf($ast, Node\Name\FullyQualified::class));
        array_push($names, ...$uses);
        $refs[$path] = array_values(array_unique($names));
    }

    return [$types, $refs];
}

function resolveUsage(array $types, array $refs): array
{
    $imports = [];
    $external = [];
    foreach ($refs as $path => $names) {
        $from = packageOf($path);
        foreach ($names as $fqcn) {
            if (! isset($types[$fqcn])) {
                if (str_starts_with($fqcn, 'Chatom\\')) {
                    $external[$fqcn][] = $path;
                }
                continue;
            }
            $to = $types[$fqcn]['package'];
            if ($to === $from) {
                continue;
            }
            $types[$fqcn]['used_by'][$from] = true;
            $imports[$from][$to]['count'] = ($imports[$from][$to]['count'] ?? 0) + 1;
            $imports[$from][$to]['fqcns'][$fqcn] = true;
        }
    }
    foreach ($types as $fqcn => $type) {
        $types[$fqcn]['used_by'] = array_keys($type['used_by'] ?? []);
    }
    foreach ($imports as $from => $targets) {
        foreach ($targets as $to => $edge) {
            $imports[$from][$to]['fqcns'] = array_keys($edge['fqcns']);
        }
    }
    $externalRefs = [];
    foreach ($external as $fqcn => $paths) {
        $externalRefs[] = ['fqcn' => $fqcn, 'from' => array_values(array_unique($paths))];
    }

    return [$types, $imports, $externalRefs];
}

function ownership(string $root, array $files): array
{
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $finder = new NodeFinder();
    $own = ['tables' => [], 'config_keys' => [], 'publish_tags' => [], 'artisan' => [], 'routes' => [], 'event_wire' => []];
    $unresolved = [];
    $site = static fn (string $path, Node $node): array => ['package' => packageOf($path), 'at' => $path.':'.$node->getStartLine()];
    foreach ($files as $path) {
        $ast = $parser->parse((string) file_get_contents("$root/$path")) ?? [];
        $ast = (new NodeTraverser(new NameResolver()))->traverse($ast);
        if (preg_match('#^packages/[^/]+/config/([^/]+)\.php$#', $path, $m) === 1) {
            $return = $finder->findFirstInstanceOf($ast, Node\Stmt\Return_::class);
            foreach ($return?->expr instanceof Node\Expr\Array_ ? $return->expr->items : [] as $item) {
                if (($key = literal($item?->key)) !== null) {
                    $own['config_keys'][$m[1].'.'.$key]['declared_in'][] = $site($path, $item);
                }
            }
        }
        foreach ($finder->find($ast, static fn (Node $n): bool => $n instanceof Node\Expr\CallLike) as $call) {
            if ($call instanceof Node\Expr\New_ || $call->isFirstClassCallable()) {
                continue;
            }
            $name = $call instanceof Node\Expr\FuncCall
                ? ($call->name instanceof Node\Name ? strtolower($call->name->getLast()) : '')
                : (($call->name ?? null) instanceof Node\Identifier ? $call->name->toString() : '');
            $class = $call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name ? $call->class->getLast() : null;
            $first = $call->getArgs()[0]->value ?? null;
            if ($name === 'create' && isSchemaBuilder($call, $class)) {
                ($table = tableArg($call)) !== null
                    ? $own['tables'][$table]['declared_in'][] = $site($path, $call)
                    : $unresolved[] = ['kind' => 'table', 'at' => $path.':'.$call->getStartLine()];
            } elseif (($name === 'table' && in_array($class, ['Schema', 'DB'], true)) || ($name === 'from' && $call instanceof Node\Expr\MethodCall)) {
                if (($table = tableArg($call)) !== null) {
                    $own['tables'][$table]['used_in'][] = $site($path, $call);
                }
            } elseif (($name === 'config' && $call instanceof Node\Expr\FuncCall) || ($class === 'Config' && $name === 'get')) {
                if (($key = literal($first)) !== null) {
                    $prefix = implode('.', array_slice(explode('.', $key), 0, 2));
                    $own['config_keys'][$prefix]['used_in'][] = $site($path, $call);
                } elseif ($first !== null && ! $first instanceof Node\Expr\Array_) {
                    $unresolved[] = ['kind' => 'config', 'at' => $path.':'.$call->getStartLine()];
                }
            } elseif ($name === 'publishes') {
                $tag = literal($call->getArgs()[1]->value ?? null);
                $tag !== null
                    ? $own['publish_tags'][$tag]['declared_in'][] = $site($path, $call)
                    : $unresolved[] = ['kind' => 'publish_tag', 'at' => $path.':'.$call->getStartLine()];
            } elseif ($class === 'Route' && in_array($name, ['get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match'], true)
                && str_contains($path, '/routes/')) {
                $uri = literal($name === 'match' ? ($call->getArgs()[1]->value ?? null) : $first);
                $uri !== null
                    ? $own['routes'][strtoupper($name).' '.$uri]['declared_in'][] = $site($path, $call)
                    : $unresolved[] = ['kind' => 'route', 'at' => $path.':'.$call->getStartLine()];
            } elseif ($name === 'fact' && $class === 'self' && str_ends_with($path, 'Events/EventFamilyRegistry.php')) {
                if (($wire = literal($first)) !== null) {
                    $own['event_wire'][$wire]['declared_in'][] = $site($path, $call);
                }
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Property::class) as $property) {
            if ($property->props[0]->name->toString() === 'signature' && ($sig = literal($property->props[0]->default)) !== null) {
                $own['artisan'][strtok(trim($sig), " \n")]['declared_in'][] = $site($path, $property);
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Attribute::class) as $attribute) {
            if ($attribute->name->getLast() === 'AsCommand' && ($cmd = literal($attribute->args[0]->value ?? null)) !== null) {
                $own['artisan'][$cmd]['declared_in'][] = $site($path, $attribute);
            }
        }
    }
    foreach (gitFiles($root, 'packages/*/resources/contracts/events/*.json') as $path) {
        $own['event_wire']['file:'.basename($path, '.json')]['declared_in'][] = ['package' => packageOf($path), 'at' => $path];
    }
    foreach ($own as $kind => $entries) {
        foreach ($entries as $key => $entry) {
            $owners = array_values(array_unique(array_column($entry['declared_in'] ?? [], 'package')));
            $own[$kind][$key] = ['declared_in' => $entry['declared_in'] ?? [], 'used_in' => $entry['used_in'] ?? [], 'owners' => $owners];
        }
    }

    return [$own, $unresolved];
}

function emit(string $root, string $out, array $catalog): void
{
    $json = json_encode(sortRecursive($catalog), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    file_put_contents($out, $json."\n");
}

$srcFiles = array_values(array_filter(gitFiles($root, 'packages/*/src/*.php'), static fn (string $p): bool => str_ends_with($p, '.php')));
$ownFiles = array_values(array_unique(array_merge($srcFiles, gitFiles($root, 'packages/*/config/*.php', 'packages/*/routes/*.php', 'packages/*/database/*.php'))));
sort($ownFiles, SORT_STRING);

[$types, $refs] = collect($root, $srcFiles);
[$types, $phpImports, $externalRefs] = resolveUsage($types, $refs);
[$ownership, $unresolved] = ownership($root, $ownFiles);

$snapshot = require "$root/tests/Arch/__snapshots__/api-surface.snapshot.php";
$inSnapshot = [];
foreach (SNAPSHOT_FQCN_SECTIONS as $section) {
    foreach (array_keys($snapshot[$section] ?? []) as $fqcn) {
        $inSnapshot[$fqcn] = true;
    }
}
$foreign = [];
foreach ($types as $fqcn => $type) {
    $types[$fqcn]['layer'] = layerOf($fqcn);
    $types[$fqcn]['in_api_snapshot'] = isset($inSnapshot[$fqcn]);
    if (foreignNamespace($type['package'], $fqcn)) {
        $foreign[] = ['fqcn' => $fqcn, 'package' => $type['package'], 'path' => $type['path']];
    }
}
$ts = isset($options['ts']) && is_string($options['ts']) ? json_decode((string) file_get_contents($options['ts']), true, flags: JSON_THROW_ON_ERROR) : null;

emit($root, $out, [
    'generator' => [
        'commit' => trim((string) shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD')),
        'script_sha256' => hash_file('sha256', __FILE__),
        'parser' => 'nikic/php-parser '.InstalledVersions::getPrettyVersion('nikic/php-parser'),
    ],
    'types' => array_values($types),
    'imports' => ['php' => $phpImports, 'ts' => $ts['imports_ts'] ?? []],
    'foreign_namespace' => $foreign,
    'external_refs' => $externalRefs,
    'ownership' => $ownership,
    'unresolved' => $unresolved,
]);
