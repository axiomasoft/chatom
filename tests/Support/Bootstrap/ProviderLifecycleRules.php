<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Bootstrap;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * D8 activation rules of a module service provider, checked on its syntax tree (O3.6, p3-relocation pair (e)).
 * Laravel's `Application::register()` binds a provider's `$bindings`/`$singletons` even when `register()` returns
 * early, and calls `boot()` of every registered provider, so a module provider:
 *
 * - declares neither property (nor a promoted constructor parameter of that name) and no constructor of its own;
 * - is not deferred (a deferred provider registers when a service is asked for, past the activation decision);
 * - starts `register()` with `$this->active = Plugins::module($this->app, <Plugin>::class);` followed by
 *   `if (! $this->active) { [$this->offerInactiveSpace();] return; }` — nothing registers before the answer;
 * - starts `boot()`, when it has one, with `if (! $this->active) { return; }`;
 * - never calls `Plugins::add()`.
 */
final class ProviderLifecycleRules
{
    /** The one call an inactive module may make before returning (D33: it names its space, nothing is bound). */
    private const string INACTIVE_CALL = 'offerInactiveSpace';

    /**
     * Every rule the provider class in $source breaks; empty when it follows all of them.
     *
     * @return list<string>
     */
    public static function violations(string $source): array
    {
        $ast = (new ParserFactory)->createForHostVersion()->parse($source) ?? [];
        $finder = new NodeFinder;
        $class = $finder->findFirstInstanceOf($ast, Class_::class);

        if (! $class instanceof Class_) {
            return ['no class declared'];
        }
        $violations = [];

        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if (in_array($prop->name->toString(), ['bindings', 'singletons'], true)) {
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

        $violations = [...$violations, ...self::register($class->getMethod('register')), ...self::boot($class->getMethod('boot'))];

        foreach ($finder->findInstanceOf($class->stmts, StaticCall::class) as $call) {
            if (self::isStaticCall($call, 'Plugins', 'add')) {
                $violations[] = 'calls Plugins::add()';
            }
        }

        return $violations;
    }

    /** @return list<string> */
    private static function register(?ClassMethod $method): array
    {
        $stmts = $method?->stmts ?? [];

        if ($method === null || count($stmts) < 2) {
            return ['register() does not start with the Plugins::module() decision and its guard'];
        }
        $first = $stmts[0];
        $decides = $first instanceof Stmt\Expression
            && $first->expr instanceof Assign
            && self::isActiveFetch($first->expr->var)
            && $first->expr->expr instanceof StaticCall
            && self::isStaticCall($first->expr->expr, 'Plugins', 'module')
            && count($first->expr->expr->args) === 2;

        if (! $decides) {
            return ['register() does something before `$this->active = Plugins::module(...)`'];
        }

        return self::isGuard($stmts[1], allowInactiveCall: true) ? [] : ['register() does not return right after `if (! $this->active)`'];
    }

    /** @return list<string> */
    private static function boot(?ClassMethod $method): array
    {
        if ($method === null) {
            return [];
        }

        return isset($method->stmts[0]) && self::isGuard($method->stmts[0], allowInactiveCall: false) ? [] : ['boot() is not guarded by `if (! $this->active) { return; }`'];
    }

    /** `if (! $this->active) { [$this->offerInactiveSpace();] return; }` without elseif/else. */
    private static function isGuard(Node $stmt, bool $allowInactiveCall): bool
    {
        if (! $stmt instanceof Stmt\If_ || $stmt->elseifs !== [] || $stmt->else !== null) {
            return false;
        }

        if (! $stmt->cond instanceof BooleanNot || ! self::isActiveFetch($stmt->cond->expr)) {
            return false;
        }
        $body = $stmt->stmts;
        $return = array_pop($body);

        if (! $return instanceof Stmt\Return_ || $return->expr !== null) {
            return false;
        }

        if ($body === []) {
            return true;
        }

        return $allowInactiveCall && count($body) === 1 && $body[0] instanceof Stmt\Expression
            && $body[0]->expr instanceof MethodCall
            && $body[0]->expr->var instanceof Variable && $body[0]->expr->var->name === 'this'
            && $body[0]->expr->name instanceof Identifier && $body[0]->expr->name->toString() === self::INACTIVE_CALL;
    }

    private static function isActiveFetch(Node $node): bool
    {
        return $node instanceof PropertyFetch
            && $node->var instanceof Variable && $node->var->name === 'this'
            && $node->name instanceof Identifier && $node->name->toString() === 'active';
    }

    private static function isStaticCall(StaticCall $call, string $class, string $method): bool
    {
        return $call->class instanceof Name && $call->class->getLast() === $class
            && $call->name instanceof Identifier && $call->name->toString() === $method;
    }
}
