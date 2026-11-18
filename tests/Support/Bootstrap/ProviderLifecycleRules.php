<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Bootstrap;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Registration rules of a first-party service provider, checked on its syntax tree. Laravel's `Application::register()`
 * binds a provider's `$bindings`/`$singletons` even when it does nothing else, and calls `boot()` of every registered
 * provider, so a package provider:
 *
 * - extends `ServiceProvider` itself and uses no trait (a trait or a parent could carry `$bindings`/`$singletons`, which
 *   Laravel reads from the instance), declares neither property (nor a promoted constructor parameter of that name) and
 *   no constructor of its own;
 * - is not deferred (a deferred provider registers when a service is asked for, past the plugin list);
 * - starts `register()` with `Plugins::add($this->app, <Name>Plugin::class);` (its own plugin, in `<Name>ServiceProvider`);
 * - keeps no activation flag: whether the plugin runs is the graph's answer (`chatom.plugins.disabled`), not the provider's.
 */
final class ProviderLifecycleRules
{
    /**
     * Every rule the provider class in $source breaks; empty when it follows all of them.
     *
     * @return list<string>
     */
    public static function violations(string $source): array
    {
        $ast = (new ParserFactory)->createForHostVersion()->parse($source) ?? [];
        $ast = (new NodeTraverser(new NameResolver))->traverse($ast);
        $finder = new NodeFinder;
        $class = $finder->findFirstInstanceOf($ast, Class_::class);

        if (! $class instanceof Class_) {
            return ['no class declared'];
        }
        $violations = [];

        if ($class->extends?->getLast() !== 'ServiceProvider') {
            $violations[] = 'does not extend ServiceProvider directly';
        }

        foreach ($class->getTraitUses() as $traitUse) {
            foreach ($traitUse->traits as $trait) {
                if ($trait->toString() !== 'Packman\\Foundation\\Concerns\\RegistersPackageRegistrars') {
                    $violations[] = 'uses a trait';

                    break 2;
                }
            }
        }

        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if (in_array($prop->name->toString(), ['bindings', 'singletons', 'active'], true)) {
                    $violations[] = "declares \${$prop->name->toString()}";
                }
            }
        }

        $constructor = $class->getMethod('__construct');

        if ($constructor !== null) {
            $violations[] = 'declares a constructor';

            foreach ($constructor->params as $param) {
                if ($param->flags !== 0 && $param->var instanceof Variable && in_array($param->var->name, ['bindings', 'singletons'], true)) {
                    $violations[] = "promotes \${$param->var->name}";
                }
            }
        }

        foreach ($class->implements as $interface) {
            if ($interface->getLast() === 'DeferrableProvider') {
                $violations[] = 'is a deferred provider';
            }
        }

        $violations = [...$violations, ...self::register($class, $class->getMethod('register')), ...self::boot($class->getMethod('boot'))];

        if ($class->getMethod('offerInactiveSpace') !== null) {
            $violations[] = 'declares offerInactiveSpace()';
        }

        return $violations;
    }

    /** @return list<string> */
    private static function register(Class_ $class, ?ClassMethod $method): array
    {
        $stmts = $method?->stmts ?? [];
        $first = $stmts[0] ?? null;

        if ($first instanceof Stmt\Expression
            && $first->expr instanceof StaticCall
            && self::isStaticCall($first->expr, 'Plugins', 'add')
            && self::isOwnPlugin($first->expr, $class)) {
            return [];
        }

        if (self::usesPackmanRegistrars($class)) {
            $index = 0;

            if (isset($stmts[0]) && $stmts[0] instanceof Stmt\Expression
                && $stmts[0]->expr instanceof MethodCall
                && self::isThisMethod($stmts[0]->expr, 'mergeConfigFrom')) {
                $index = 1;
            }

            $registrarCall = $stmts[$index] ?? null;

            if ($registrarCall instanceof Stmt\Expression
                && $registrarCall->expr instanceof MethodCall
                && self::isThisMethod($registrarCall->expr, 'registerPackageRegistrars')
                && self::hasOwnExtensionRegistrar($class)) {
                return [];
            }
        }

        return ['register() does not start with `Plugins::add($this->app, <Name>Plugin::class)`'];
    }

    private static function usesPackmanRegistrars(Class_ $class): bool
    {
        foreach ($class->getTraitUses() as $traitUse) {
            foreach ($traitUse->traits as $trait) {
                if ($trait->toString() === 'Packman\\Foundation\\Concerns\\RegistersPackageRegistrars') {
                    return true;
                }
            }
        }

        return false;
    }

    private static function hasOwnExtensionRegistrar(Class_ $class): bool
    {
        if ($class->name === null || ! str_ends_with($class->name->toString(), 'ServiceProvider')) {
            return false;
        }
        $prefix = substr($class->name->toString(), 0, -strlen('ServiceProvider'));
        $expected = $prefix.'ExtensionRegistrar';

        foreach ($class->stmts as $stmt) {
            if (! $stmt instanceof ClassConst) {
                continue;
            }

            foreach ($stmt->consts as $const) {
                if ($const->name->toString() !== 'REGISTRARS' || ! $const->value instanceof Array_) {
                    continue;
                }

                $first = $const->value->items[0]->value ?? null;

                return $first instanceof ClassConstFetch
                    && $first->class instanceof Name
                    && $first->name instanceof Identifier
                    && $first->name->toString() === 'class'
                    && $first->class->getLast() === $expected;
            }
        }

        return false;
    }

    private static function isThisMethod(MethodCall $call, string $name): bool
    {
        return self::isThis($call->var)
            && $call->name instanceof Identifier
            && $call->name->toString() === $name;
    }

    /** `Plugins::add($this->app, <Name>Plugin::class)` inside `<Name>ServiceProvider`: the plugin the provider owns. */
    private static function isOwnPlugin(StaticCall $call, Class_ $class): bool
    {
        $app = $call->args[0]->value ?? null;
        $plugin = $call->args[1]->value ?? null;

        if (count($call->args) !== 2 || ! $app instanceof PropertyFetch || ! self::isThis($app->var)
            || ! $app->name instanceof Identifier || $app->name->toString() !== 'app') {
            return false;
        }

        return $plugin instanceof ClassConstFetch && $plugin->class instanceof Name
            && $plugin->name instanceof Identifier && $plugin->name->toString() === 'class'
            && $class->name !== null
            && $class->name->toString() === substr($plugin->class->getLast(), 0, -strlen('Plugin')).'ServiceProvider'
            && str_ends_with($plugin->class->getLast(), 'Plugin');
    }

    /** @return list<string> */
    private static function boot(?ClassMethod $method): array
    {
        if ($method === null) {
            return [];
        }
        $finder = new NodeFinder;
        $reads = $finder->findFirst($method->stmts ?? [], static fn (Node $node): bool => $node instanceof PropertyFetch
            && self::isThis($node->var) && $node->name instanceof Identifier && $node->name->toString() === 'active');

        return $reads === null ? [] : ['boot() reads an activation flag'];
    }

    private static function isThis(Node $node): bool
    {
        return $node instanceof Variable && $node->name === 'this';
    }

    private static function isStaticCall(StaticCall $call, string $class, string $method): bool
    {
        return $call->class instanceof Name && $call->class->getLast() === $class
            && $call->name instanceof Identifier && $call->name->toString() === $method;
    }
}
