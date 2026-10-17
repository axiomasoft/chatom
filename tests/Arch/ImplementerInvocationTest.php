<?php

declare(strict_types=1);

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Repair\Contracts\EnumeratesProjectionTargets;
use Chatom\Tests\Arch\Support\ApiSurface;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/**
 * Implementer invocation (release-gate#architecture-ci, I20, contracts#rules): core and the built-in modules call
 * every Implement method positionally, because a third-party implementer may name its parameters freely; an external
 * plugin (examples/acme-badge) reaches Chatom only through public types. Built-in modules get no exemption.
 */

/**
 * Implement-contract method name => the abstract types that declare it with at least one parameter.
 *
 * @return array<string, list<class-string>>
 */
function implementerMethods(): array
{
    static $methods = null;

    if ($methods !== null) {
        return $methods;
    }

    $methods = [];

    foreach ([...glob(dirname(__DIR__, 2).'/packages/*/src') ?: [], ...glob(dirname(__DIR__, 2).'/packages/core/modules/*/src') ?: []] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';

            if (! str_contains($source, 'SpiKind::Implement')
                || preg_match('/^namespace ([^;]+);/m', $source, $namespace) !== 1
                || preg_match('/^(?:(?:final|abstract|readonly) )*(?:interface|class|enum|trait) (\w+)/m', $source, $name) !== 1) {
                continue;
            }

            $type = $namespace[1].'\\'.$name[1];
            $reflection = new ReflectionClass($type);
            $spi = $reflection->getAttributes(Spi::class)[0] ?? null;

            if ($spi === null || $spi->newInstance()->kind !== SpiKind::Implement) {
                continue;
            }

            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() === $type && $method->getNumberOfParameters() > 0
                    && ($reflection->isInterface() || $method->isAbstract())) {
                    $methods[$method->getName()][] = $type;
                }
            }
        }
    }

    ksort($methods);

    return $methods;
}

/**
 * The declared types of a receiver expression; null when the scanner cannot tell (the call then counts as an
 * Implement call, so an unclear receiver fails closed).
 *
 * @return list<string>|null
 */
function implementerReceiverTypes(Expr $receiver, Node $call, ?string $class): ?array
{
    if ($receiver instanceof Expr\PropertyFetch && $receiver->var instanceof Expr\Variable && $receiver->var->name === 'this'
        && $receiver->name instanceof Node\Identifier) {
        $property = $receiver->name->toString();

        for ($parent = $call->getAttribute('parent'); $parent !== null; $parent = $parent->getAttribute('parent')) {
            if (! $parent instanceof Node\Stmt\ClassLike) {
                continue;
            }

            foreach ($parent->getProperties() as $declaration) {
                foreach ($declaration->props as $prop) {
                    if ($prop->name->toString() === $property) {
                        return $declaration->type === null ? null : implementerAstTypeNames($declaration->type);
                    }
                }
            }

            foreach ($parent->getMethod('__construct')?->getParams() ?? [] as $param) {
                if ($param->flags !== 0 && $param->var instanceof Expr\Variable && $param->var->name === $property) {
                    return $param->type === null ? null : implementerAstTypeNames($param->type);
                }
            }

            break;
        }

        // An inherited property: its declaration lives in a parent class.
        if ($class !== null && class_exists($class) && (new ReflectionClass($class))->hasProperty($property)) {
            return implementerTypeNames((new ReflectionClass($class))->getProperty($property)->getType());
        }

        return null;
    }

    if (! $receiver instanceof Expr\Variable || ! is_string($receiver->name)) {
        return implementerExpressionTypes($receiver);
    }

    for ($scope = $call->getAttribute('parent'); $scope !== null; $scope = $scope->getAttribute('parent')) {
        if (! $scope instanceof FunctionLike) {
            continue;
        }

        foreach ($scope->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && $param->var->name === $receiver->name) {
                return $param->type === null ? null : implementerAstTypeNames($param->type);
            }
        }

        $assigned = implementerAssignedTypes($scope, $receiver->name, $call->getStartLine());

        if ($assigned !== false) {
            return $assigned;
        }

        // A closure sees an outer variable only through `use`; an arrow function sees the whole outer scope.
        if (! $scope instanceof Expr\ArrowFunction && ! ($scope instanceof Expr\Closure && implementerClosureUses($scope, $receiver->name))) {
            return null;
        }
    }

    return null;
}

/** @return list<string>|null|false false = no assignment of the variable in this scope */
function implementerAssignedTypes(FunctionLike $scope, string $variable, int $beforeLine): array|null|false
{
    $last = null;

    foreach ((new NodeFinder)->findInstanceOf($scope->getStmts() ?? [], Expr\Assign::class) as $assign) {
        if ($assign->var instanceof Expr\Variable && $assign->var->name === $variable && $assign->getStartLine() <= $beforeLine
            && implementerOwnScope($assign) === $scope) {
            $last = $assign;
        }
    }

    if ($last === null) {
        return false;
    }

    $statement = $last->getAttribute('parent');
    $doc = $statement instanceof Node ? $statement->getDocComment()?->getText() : null;

    if ($doc !== null && preg_match('/@var\s+([\\\\\w|]+)\s+\$'.preg_quote($variable, '/').'\b/', $doc, $match) === 1) {
        return implementerDocTypeNames($match[1], $last);
    }

    return implementerExpressionTypes($last->expr);
}

/**
 * The class an expression builds or resolves: `new X`, `resolve(X::class)`, `app(X::class)`, `$c->make(X::class)`.
 *
 * @return list<string>|null
 */
function implementerExpressionTypes(Expr $expr): ?array
{
    if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
        return [$expr->class->toString()];
    }

    $args = match (true) {
        $expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && in_array($expr->name->toString(), ['resolve', 'app'], true) => $expr->args,
        $expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier && in_array($expr->name->toString(), ['make', 'get'], true) => $expr->args,
        default => [],
    };
    $first = $args[0] ?? null;

    if ($first instanceof Node\Arg && $first->value instanceof Expr\ClassConstFetch && $first->value->class instanceof Node\Name
        && $first->value->name instanceof Node\Identifier && $first->value->name->toString() === 'class') {
        return [$first->value->class->toString()];
    }

    return null;
}

function implementerOwnScope(Node $node): ?FunctionLike
{
    for ($parent = $node->getAttribute('parent'); $parent !== null; $parent = $parent->getAttribute('parent')) {
        if ($parent instanceof FunctionLike) {
            return $parent;
        }
    }

    return null;
}

function implementerClosureUses(Expr\Closure $closure, string $variable): bool
{
    foreach ($closure->uses as $use) {
        if ($use->var->name === $variable) {
            return true;
        }
    }

    return false;
}

/** @return list<string> */
function implementerAstTypeNames(Node $type): array
{
    return match (true) {
        $type instanceof Node\NullableType => implementerAstTypeNames($type->type),
        $type instanceof Node\UnionType, $type instanceof Node\IntersectionType => array_merge(...array_map(implementerAstTypeNames(...), $type->types)),
        $type instanceof Node\Name => [$type->toString()],
        default => [],
    };
}

/** @return list<string>|null */
function implementerTypeNames(?ReflectionType $type): ?array
{
    return match (true) {
        $type instanceof ReflectionNamedType => $type->isBuiltin() ? [] : [$type->getName()],
        $type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => array_merge(...array_map(
            static fn (ReflectionType $part): array => implementerTypeNames($part) ?? [], $type->getTypes())),
        default => null,
    };
}

/** @return list<string>|null */
function implementerDocTypeNames(string $doc, Node $context): ?array
{
    $names = [];

    foreach (explode('|', $doc) as $part) {
        if (in_array(strtolower($part), ['null', 'mixed', 'object'], true)) {
            continue;
        }

        if (! str_contains($part, '\\') && ! str_starts_with($part, '\\')) {
            return null; // short doc names are not resolved against `use` imports
        }

        $names[] = ltrim($part, '\\');
    }

    return $names;
}

/**
 * Named-argument calls of Implement methods in one source: "<path>:<line> <method>".
 *
 * @return list<string>
 */
function implementerNamedCalls(string $source, string $path): array
{
    $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
    $tree = (new NodeTraverser(new NameResolver, new ParentConnectingVisitor))->traverse($tree);
    $methods = implementerMethods();
    $violations = [];

    foreach ((new NodeFinder)->find($tree, static fn (Node $node): bool => $node instanceof Expr\MethodCall
        || $node instanceof Expr\NullsafeMethodCall) as $call) {
        if (! $call->name instanceof Node\Identifier || ! isset($methods[$call->name->toString()])) {
            continue;
        }

        $named = array_filter($call->args, static fn (Node $arg): bool => $arg instanceof Node\Arg && $arg->name !== null);

        // $this->method(name: …) calls the class's own declaration, whose parameter names it owns.
        if ($named === [] || ($call->var instanceof Expr\Variable && $call->var->name === 'this')) {
            continue;
        }

        $class = null;

        for ($parent = $call->getAttribute('parent'); $parent !== null; $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof Node\Stmt\ClassLike && $parent->namespacedName !== null) {
                $class = $parent->namespacedName->toString();

                break;
            }
        }

        $types = implementerReceiverTypes($call->var, $call, $class);
        $implement = $types === null || array_filter($types, static function (string $type) use ($methods, $call): bool {
            if (! interface_exists($type) && ! class_exists($type)) {
                return false;
            }

            $reflection = new ReflectionClass($type);

            if (! $reflection->isInterface() && ! $reflection->isAbstract()) {
                return false; // a concrete class names its own parameters
            }

            foreach ($methods[$call->name->toString()] as $contract) {
                if ($type === $contract || is_subclass_of($type, $contract)) {
                    return true;
                }
            }

            return false;
        }) !== [];

        // A declared type without the method means an instanceof narrowing the scanner cannot follow: fail closed.
        $declared = array_filter($types ?? [], static fn (string $type): bool => interface_exists($type) || class_exists($type));
        $implement = $implement || ($declared !== [] && array_filter(
            $declared,
            static fn (string $type): bool => (new ReflectionClass($type))->hasMethod($call->name->toString()),
        ) === []);

        if ($implement) {
            $violations[] = $path.':'.$call->getStartLine().' '.$call->name->toString();
        }
    }

    return $violations;
}

/** @return list<string> PHP files under the directories */
function implementerPhpFiles(string ...$directories): array
{
    $files = [];

    foreach ($directories as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }

    sort($files);

    return $files;
}

/** @return list<string> Chatom internal names referenced by one source */
function implementerInternalReferences(string $source, string $path): array
{
    $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
    $tree = (new NodeTraverser(new NameResolver))->traverse($tree);
    $hits = [];

    foreach ((new NodeFinder)->findInstanceOf($tree, Node\Name::class) as $name) {
        $resolved = ($name->getAttribute('resolvedName') ?? $name)->toString();

        if (str_starts_with($resolved, 'Chatom\\') && ApiSurface::isInternal($resolved)) {
            $hits[] = $path.':'.$name->getStartLine().' '.$resolved;
        }
    }

    // Class strings ('Chatom\…\Internal\…') reach internals without an import.
    foreach ((new NodeFinder)->findInstanceOf($tree, Node\Scalar\String_::class) as $string) {
        if (preg_match('/^\\\\?Chatom\\\\.*\\\\Internal\\\\/', $string->value) === 1) {
            $hits[] = $path.':'.$string->getStartLine().' '.ltrim($string->value, '\\');
        }
    }

    return $hits;
}

it('finds the Implement methods it guards', function (): void {
    $methods = implementerMethods();

    expect($methods)->toHaveKeys(['files', 'probe', 'make', 'hydrate', 'search', 'toChannel', 'toUser', 'toPresence',
        'send', 'sendBulk', 'channel', 'presence', 'user', 'select', 'scan', 'inspect', 'applyOne'])
        ->and($methods['scan'])->toBe([EnumeratesProjectionTargets::class]);
});

it('calls every Implement method positionally from core and the built-in modules', function (): void {
    $root = dirname(__DIR__, 2);
    $violations = [];

    foreach (implementerPhpFiles(...([...glob($root.'/packages/*/src') ?: [], ...glob($root.'/packages/core/modules/*/src') ?: []])) as $file) {
        $violations = [...$violations, ...implementerNamedCalls((string) file_get_contents($file), substr($file, strlen($root) + 1))];
    }

    expect($violations)->toBe([]);
});

it('keeps examples/acme-badge free of Chatom internals', function (): void {
    $root = dirname(__DIR__, 2);
    $acme = $root.'/examples/acme-badge';
    $files = implementerPhpFiles(...array_filter([$acme.'/src', $acme.'/tests', $acme.'/routes'], is_dir(...)));
    $hits = [];

    foreach ($files as $file) {
        $hits = [...$hits, ...implementerInternalReferences((string) file_get_contents($file), substr($file, strlen($root) + 1))];
    }

    expect($files)->not->toBeEmpty()
        ->and($hits)->toBe([]);
});

it('negative control: named calls through an Implement contract fail, positional and concrete calls pass', function (): void {
    $source = <<<'PHP'
        <?php
        namespace Fixture;

        use Chatom\Documents\Contracts\ExtensionHandler;
        use Chatom\Documents\Contracts\ProjectsActionState;
        use Chatom\Messages\Contracts\SearchDriver;
        use Chatom\Messages\Data\SearchQuery;
        use Chatom\Realtime\Contracts\ChannelNamer;
        use Chatom\Repair\Contracts\EnumeratesProjectionTargets;

        final class Caller
        {
            public function __construct(private ChannelNamer $namer, private Concrete $concrete) {}

            public function run(SearchDriver $driver, SearchQuery $query, $unknown): void
            {
                $driver->search(query: $query);
                $driver->search($query);
                $this->namer->user(actor: $x);
                $this->concrete->user(actor: $x);
                $unknown->scan(space: $s, scope: $c, limit: 1, cursor: null);
                $scanner = resolve(EnumeratesProjectionTargets::class);
                $scanner->scan(space: $s, scope: $c, limit: 1, cursor: null);
                $fn = fn () => $driver?->search(query: $query);
                $this->user(actor: $x);
            }

            public function narrowed(ExtensionHandler $handler): void
            {
                if ($handler instanceof ProjectsActionState) {
                    $handler->projectAction(instance: $i, actor: $a);
                }
            }
        }

        final class Concrete
        {
            public function user(mixed $actor): string { return ''; }
        }
        PHP;

    expect(implementerNamedCalls($source, 'fixture.php'))->toBe([
        'fixture.php:17 search',
        'fixture.php:19 user',
        'fixture.php:21 scan',
        'fixture.php:23 scan',
        'fixture.php:24 search',
        'fixture.php:31 projectAction',
    ]);
});

it('negative control: an Internal import or class string in the external plugin fails', function (): void {
    $source = <<<'PHP'
        <?php
        namespace Acme;

        use Chatom\Plugins\Internal\PluginContributions;

        final class Leak
        {
            public string $class = 'Chatom\Storage\Internal\MediaProbes';
        }
        PHP;

    expect(implementerInternalReferences($source, 'leak.php'))->toBe([
        'leak.php:4 Chatom\Plugins\Internal\PluginContributions',
        'leak.php:8 Chatom\Storage\Internal\MediaProbes',
    ]);
});
