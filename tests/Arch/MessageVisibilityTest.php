<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * D18: every read of a messages table whose rows, counts or ids reach a reader narrows through
 * Chatom\Messages\MessageVisibility. A method touches a messages table when it resolves the message model
 * (`model('message')`) or the messages table (any call with the argument 'messages'), calls or instantiates a message
 * model class, loads a message relation, or calls a helper of its own class that does. Such a method must name
 * MessageVisibility (or call constrain()/shows() on a value of it), or be listed in message-visibility-allowlist.php
 * with the reason it serves no reader directly (a write, a row lock, a point lookup whose caller decides, a projection,
 * the trusted PHP API...). A method that looks a message up by id through a message repository or contract
 * (MESSAGE_LOOKUP_PROPERTIES) decides with MessageVisibility or a gate applying it, or is listed under `lookups` with
 * the place that decides. The status that withholds a message is read only by MessageVisibility and the moderation
 * writes that set it, and a moderator decision bypassing forViewer() (decided()) only on locked rows.
 *
 * The gate is syntactic, and closes the three ways round the predicate that a call-shaped scan misses (C10): a relation
 * read as a property of another value (`$pin->message`), raw SQL naming a messages table (`whereRaw`, `DB::select`...),
 * and a lookup through a property of another name whose declared type is a message repository or contract. The
 * differential matrix (VisibilityMatrixTest) still covers every route end to end.
 */
const MESSAGE_MODEL_CLASSES = [
    'Chatom\\Messages\\Models\\Message',
    'Chatom\\Messages\\Internal\\Models\\DefaultMessage',
    'Chatom\\Forum\\Internal\\Models\\ForumMessage',
];

const MESSAGE_RELATIONS = ['message', 'messages', 'replyTo'];

/** Relations that are not also plain collection names on unrelated values; read as a property of another value they load a message. */
const MESSAGE_RELATION_PROPERTIES = ['message', 'replyTo'];

/**
 * Point lookups of messages through a repository or contract held in a property of these names (MessageRepository,
 * MessageLookup, Messages, MessageBatchReader): the row comes back whatever its status, so the calling method decides
 * with MessageVisibility (or a gate that applies it), or is listed under `lookups` with the reason it serves no reader.
 */
const MESSAGE_LOOKUP_PROPERTIES = ['messages', 'messageViews', 'batch'];
const MESSAGE_LOOKUP_METHODS = ['find', 'findWithTrashed', 'findByClientMessageId', 'findMany'];

/** A property of one of these types is a message lookup whatever it is called. */
const MESSAGE_LOOKUP_TYPES = [
    'Chatom\\Messages\\Internal\\Contracts\\MessageRepository',
    'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository',
    'Chatom\\Messages\\Internal\\Persistence\\MessageBatchReader',
    'Chatom\\Messages\\Contracts\\MessageLookup',
];

/** The query-builder and connection methods that take a SQL string. */
const RAW_SQL_METHODS = [
    'raw', 'selectRaw', 'whereRaw', 'orWhereRaw', 'havingRaw', 'orHavingRaw', 'orderByRaw', 'groupByRaw', 'fromRaw', 'joinRaw',
    'statement', 'select', 'selectOne', 'scalar', 'insert', 'update', 'delete', 'unprepared', 'affectingStatement', 'cursor',
];

/** Gates that apply MessageVisibility to the row they are handed. */
const MESSAGE_VISIBILITY_GATES = ['visibleMessageOrFail', 'lockShownPost'];

/**
 * The touching methods of $paths and how each is narrowed, keyed by `Class::method`.
 *
 * @param  list<string>  $paths
 * @return array<string, array{file: string, line: int, touches: bool, narrowed: bool, status: bool, decided: bool, looksUp: bool}>
 */
function messageVisibilityScan(array $paths): array
{
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $methods = [];
    $relationModels = messageVisibilityRelationModels($paths);

    foreach ($paths as $path) {
        $traverser = new NodeTraverser(new NameResolver);
        $tree = $traverser->traverse($parser->parse((string) file_get_contents($path)) ?? []);

        foreach ($finder->findInstanceOf($tree, ClassLike::class) as $class) {
            if (! $class->namespacedName instanceof Name) {
                continue;
            }

            $own = [];
            $calls = [];
            $touches = [];
            $narrows = [];
            $propertyTypes = messageVisibilityPropertyTypes($class);
            $lookups = [...MESSAGE_LOOKUP_PROPERTIES, ...messageVisibilityTypedLookupProperties($propertyTypes)];

            foreach ($class->getMethods() as $method) {
                $name = $method->name->toString();
                $own[$name] = $method;
                $calls[$name] = messageVisibilitySelfCalls($method, $finder);
                $touches[$name] = messageVisibilityTouches($method, $finder, $relationModels, $propertyTypes);
                $narrows[$name] = messageVisibilityNarrows($method, $finder);
            }

            // Within a class, a helper passes on what it leaves open: one that only narrows (takes a query and
            // constrains it) narrows its caller, one that touches a messages table without narrowing (a model or table
            // factory) makes its caller touch it. A helper that both touches and narrows passes on neither.
            do {
                $changed = false;

                foreach ($own as $name => $method) {
                    foreach ($calls[$name] as $helper) {
                        if (! isset($own[$helper]) || $helper === $name) {
                            continue;
                        }

                        if ($narrows[$helper] && ! $touches[$helper] && ! $narrows[$name]) {
                            $narrows[$name] = $changed = true;
                        }

                        if ($touches[$helper] && ! $narrows[$helper] && ! $touches[$name]) {
                            $touches[$name] = $changed = true;
                        }
                    }
                }
            } while ($changed);

            foreach ($own as $name => $method) {
                $key = $class->namespacedName->toString().'::'.$name;
                $status = messageVisibilityReadsStatus($method, $finder);
                $decided = messageVisibilityCallsDecided($method, $finder);
                $looksUp = messageVisibilityLooksUp($method, $finder, $lookups);

                if (! $touches[$name] && ! $status && ! $decided && ! $looksUp) {
                    continue;
                }

                $methods[$key] = [
                    'file' => $path,
                    'line' => $method->getStartLine(),
                    'touches' => $touches[$name],
                    'narrowed' => $narrows[$name],
                    'status' => $status,
                    'decided' => $decided,
                    'looksUp' => $looksUp,
                ];
            }
        }
    }

    ksort($methods);

    return $methods;
}

/**
 * @param  array<string, list<string>>  $relationModels  relation name => the classes that define it
 * @param  array<string, list<string>>  $typedProperties  property name => its declared class types
 */
function messageVisibilityTouches(ClassMethod $method, NodeFinder $finder, array $relationModels = [], array $typedProperties = []): bool
{
    // A relation read as a property (`$pin->message`) loads the message row unnarrowed. The receiver is known by its
    // declared type: a parameter (or typed property of the class) whose class defines that relation.
    $receivers = messageVisibilityReceivers($method, $finder, $typedProperties);

    foreach ($finder->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\NullsafePropertyFetch) as $fetch) {
        if (! $fetch->name instanceof Node\Identifier) {
            continue;
        }

        $relation = $fetch->name->toString();
        $holder = match (true) {
            $fetch->var instanceof Variable && is_string($fetch->var->name) => $receivers['variables'][$fetch->var->name] ?? [],
            ($fetch->var instanceof Node\Expr\PropertyFetch || $fetch->var instanceof Node\Expr\NullsafePropertyFetch) && $fetch->var->var instanceof Variable && $fetch->var->var->name === 'this'
                && $fetch->var->name instanceof Node\Identifier => $receivers['properties'][$fetch->var->name->toString()] ?? [],
            default => [],
        };

        foreach ($holder as $type) {
            if (in_array($type, $relationModels[$relation] ?? [], true)) {
                return true;
            }
        }
    }

    foreach ($finder->findInstanceOf($method->stmts ?? [], CallLike::class) as $node) {
        if ($node instanceof New_ && $node->class instanceof Name && in_array($node->class->toString(), MESSAGE_MODEL_CLASSES, true)) {
            return true;
        }

        if ($node instanceof StaticCall && $node->class instanceof Name && in_array($node->class->toString(), MESSAGE_MODEL_CLASSES, true)) {
            return true;
        }

        // The shared owner-local factory returns the configured Message for this
        // literal entity, just as model('message') did before extraction.
        if ($node instanceof StaticCall && $node->class instanceof Name
            && $node->class->toString() === 'Chatom\\Spaces\\Internal\\Persistence\\SpaceBoundModel'
            && $node->name instanceof Node\Identifier && $node->name->toString() === 'make') {
            $entity = $node->getArgs()[3]->value ?? null;
            foreach ($node->getArgs() as $argument) {
                if ($argument->name?->toString() === 'entity') {
                    $entity = $argument->value;
                }
            }

            if ($entity instanceof String_ && $entity->value === 'message') {
                return true;
            }
        }

        if ($node->isFirstClassCallable()) {
            continue;
        }

        $called = match (true) {
            $node instanceof MethodCall, $node instanceof StaticCall, $node instanceof Node\Expr\NullsafeMethodCall => $node->name instanceof Node\Identifier ? $node->name->toString() : null,
            $node instanceof FuncCall => $node->name instanceof Name ? $node->name->toString() : null,
            default => null,
        };

        if (($node instanceof MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) && in_array($called, MESSAGE_RELATIONS, true) && $node->getArgs() === []) {
            return true;
        }

        foreach ($node->getArgs() as $argument) {
            if (in_array($called, RAW_SQL_METHODS, true) && messageVisibilityNamesMessagesTable($argument->value)) {
                return true;
            }

            if (! $argument->value instanceof String_) {
                continue;
            }

            $value = $argument->value->value;

            if (($value === 'messages' && in_array($called, ['table', 'spaceTable', 'model', 'from', 'join', 'leftJoin', 'rightJoin', 'setTable'], true))
                || ($value === 'message' && $called === 'model')
                || (in_array($value, MESSAGE_RELATIONS, true) && in_array($called, ['with', 'load', 'loadMissing', 'has', 'whereHas', 'whereRelation', 'withWhereHas'], true))) {
                return true;
            }
        }
    }

    return false;
}

/** Whether a SQL string literal (or the literal parts of an interpolated or concatenated one) names a messages table. */
function messageVisibilityNamesMessagesTable(Node $value): bool
{
    $literal = match (true) {
        $value instanceof String_ => $value->value,
        $value instanceof Node\Scalar\InterpolatedString => implode(' ', array_map(static fn (Node $part): string => $part instanceof Node\InterpolatedStringPart ? $part->value : ' ', $value->parts)),
        $value instanceof Node\Expr\BinaryOp\Concat => messageVisibilityNamesMessagesTable($value->left) || messageVisibilityNamesMessagesTable($value->right) ? 'messages' : '',
        default => '',
    };

    return preg_match('/messages\b/i', $literal) === 1;
}

/** @return list<string> the class names a declared type names (nullable and union members included) */
function messageVisibilityTypeNames(?Node $type): array
{
    $types = $type instanceof Node\NullableType ? [$type->type] : ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType ? $type->types : [$type]);

    return array_values(array_map(
        static fn (Name $name): string => $name->toString(),
        array_filter($types, static fn (?Node $candidate): bool => $candidate instanceof Name),
    ));
}

/**
 * The declared class types of the parameters of $method (closures inside it included) by variable name, and of the
 * typed properties of its class by property name.
 *
 * @param  array<string, list<string>>  $typedProperties
 * @return array{variables: array<string, list<string>>, properties: array<string, list<string>>}
 */
function messageVisibilityReceivers(ClassMethod $method, NodeFinder $finder, array $typedProperties): array
{
    $variables = [];

    foreach ([...$method->params, ...$finder->findInstanceOf($method->stmts ?? [], Node\Param::class)] as $param) {
        if ($param->var instanceof Variable && is_string($param->var->name)) {
            $variables[$param->var->name] = [...($variables[$param->var->name] ?? []), ...messageVisibilityTypeNames($param->type)];
        }
    }

    return ['variables' => $variables, 'properties' => $typedProperties];
}

/**
 * The relations to a message that models define (`message()`, `replyTo()` returning an Eloquent relation), by relation
 * name, with the classes that define each.
 *
 * @param  list<string>  $paths
 * @return array<string, list<string>>
 */
function messageVisibilityRelationModels(array $paths): array
{
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $models = [];

    foreach ($paths as $path) {
        $tree = (new NodeTraverser(new NameResolver))->traverse($parser->parse((string) file_get_contents($path)) ?? []);

        foreach ($finder->findInstanceOf($tree, ClassLike::class) as $class) {
            if (! $class->namespacedName instanceof Name) {
                continue;
            }

            foreach ($class->getMethods() as $method) {
                $returns = array_map(static fn (string $name): string => substr(strrchr('\\'.$name, '\\') ?: '', 1), messageVisibilityTypeNames($method->returnType));

                if (in_array($method->name->toString(), MESSAGE_RELATION_PROPERTIES, true) && array_intersect($returns, ['BelongsTo', 'HasOne', 'HasMany', 'MorphTo', 'MorphOne', 'MorphMany']) !== []) {
                    $models[$method->name->toString()][] = $class->namespacedName->toString();
                }
            }
        }
    }

    return $models;
}

/**
 * The declared class types of the properties of $class by name (constructor-promoted or not).
 *
 * @return array<string, list<string>>
 */
function messageVisibilityPropertyTypes(ClassLike $class): array
{
    $types = [];

    foreach ($class->getMethods() as $method) {
        foreach ($method->params as $param) {
            if ($param->flags !== 0 && $param->var instanceof Variable && is_string($param->var->name)) {
                $types[$param->var->name] = messageVisibilityTypeNames($param->type);
            }
        }
    }

    foreach ($class->getProperties() as $property) {
        foreach ($property->props as $item) {
            $types[$item->name->toString()] = messageVisibilityTypeNames($property->type);
        }
    }

    return $types;
}

/**
 * The properties of a class declared with a message repository or contract type: a lookup through them is a lookup
 * whatever the property is called.
 *
 * @param  array<string, list<string>>  $propertyTypes
 * @return list<string>
 */
function messageVisibilityTypedLookupProperties(array $propertyTypes): array
{
    return array_keys(array_filter($propertyTypes, static fn (array $names): bool => array_intersect($names, MESSAGE_LOOKUP_TYPES) !== []));
}

/**
 * Whether $method looks a message up by id through a property holding a message repository or contract.
 *
 * @param  list<string>  $properties
 */
function messageVisibilityLooksUp(ClassMethod $method, NodeFinder $finder, array $properties = MESSAGE_LOOKUP_PROPERTIES): bool
{
    foreach ($finder->findInstanceOf($method->stmts ?? [], MethodCall::class) as $call) {
        if ($call->name instanceof Node\Identifier && in_array($call->name->toString(), MESSAGE_LOOKUP_METHODS, true)
            && $call->var instanceof Node\Expr\PropertyFetch && $call->var->var instanceof Variable && $call->var->var->name === 'this'
            && $call->var->name instanceof Node\Identifier && in_array($call->var->name->toString(), $properties, true)) {
            return true;
        }
    }

    return false;
}

/** @return list<string> the methods of its own class $method calls ($this->x(), self::x(), static::x()) */
function messageVisibilitySelfCalls(ClassMethod $method, NodeFinder $finder): array
{
    $calls = [];

    foreach ($finder->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof StaticCall) as $call) {
        $own = $call instanceof MethodCall
            ? $call->var instanceof Variable && $call->var->name === 'this'
            : $call->class instanceof Name && in_array(strtolower($call->class->toString()), ['self', 'static'], true);

        if ($own && $call->name instanceof Node\Identifier) {
            $calls[] = $call->name->toString();
        }
    }

    return $calls;
}

function messageVisibilityNarrows(ClassMethod $method, NodeFinder $finder): bool
{
    foreach ($finder->find([$method], static fn (Node $node): bool => $node instanceof Name || $node instanceof MethodCall) as $node) {
        if ($node instanceof Name && in_array($node->toString(), ['Chatom\\Messages\\MessageVisibility', 'Chatom\\Messages\\Internal\\Reads\\ReadVisibilityRule'], true)) {
            return true;
        }

        if ($node instanceof MethodCall && $node->name instanceof Node\Identifier && in_array($node->name->toString(), ['constrain', 'shows', ...MESSAGE_VISIBILITY_GATES], true)) {
            return true;
        }
    }

    return false;
}

/** Whether $method decides by the withholding status itself (MessageStatus::Pending/Hidden, isHiddenFromStream()). */
function messageVisibilityReadsStatus(ClassMethod $method, NodeFinder $finder): bool
{
    foreach ($finder->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof ClassConstFetch || $node instanceof MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) as $node) {
        if ($node instanceof ClassConstFetch && $node->class instanceof Name && $node->class->toString() === 'Chatom\\Messages\\Enums\\MessageStatus'
            && $node->name instanceof Node\Identifier && in_array($node->name->toString(), ['Pending', 'Hidden'], true)) {
            return true;
        }

        if (! $node instanceof ClassConstFetch && $node->name instanceof Node\Identifier && $node->name->toString() === 'isHiddenFromStream') {
            return true;
        }
    }

    return false;
}

function messageVisibilityCallsDecided(ClassMethod $method, NodeFinder $finder): bool
{
    foreach ($finder->findInstanceOf($method->stmts ?? [], StaticCall::class) as $call) {
        if ($call->class instanceof Name && in_array($call->class->toString(), ['Chatom\\Messages\\MessageVisibility', 'Chatom\\Messages\\Internal\\Reads\\ReadVisibilityRule'], true)
            && $call->name instanceof Node\Identifier && $call->name->toString() === 'decided') {
            return true;
        }
    }

    return false;
}

/**
 * @param  array<string, array{file: string, line: int, touches: bool, narrowed: bool, status: bool, decided: bool, looksUp: bool}>  $scan
 * @param  array{reads: array<string, string>, status: array<string, string>, decided: array<string, string>, lookups: array<string, string>}  $allowlist
 * @return list<string>
 */
function messageVisibilityViolations(array $scan, array $allowlist): array
{
    $violations = [];

    foreach ($scan as $key => $method) {
        $where = $method['file'].':'.$method['line'];

        if ($method['touches'] && ! $method['narrowed'] && ! isset($allowlist['reads'][$key])) {
            $violations[] = "{$key} ({$where}) reads a messages table without MessageVisibility";
        }

        if ($method['status'] && ! isset($allowlist['status'][$key])) {
            $violations[] = "{$key} ({$where}) decides by the withholding status outside MessageVisibility";
        }

        if ($method['looksUp'] && ! $method['narrowed'] && ! isset($allowlist['lookups'][$key])) {
            $violations[] = "{$key} ({$where}) looks a message up without MessageVisibility";
        }

        if ($method['decided'] && ! isset($allowlist['decided'][$key])) {
            $violations[] = "{$key} ({$where}) calls MessageVisibility::decided() off a locked Reauthorize decision";
        }
    }

    foreach (['reads' => 'touches', 'status' => 'status', 'decided' => 'decided', 'lookups' => 'looksUp'] as $list => $flag) {
        foreach ($allowlist[$list] as $key => $reason) {
            if (trim($reason) === '') {
                $violations[] = "{$list} allowlist entry {$key} has no reason";
            }

            if (! ($scan[$key][$flag] ?? false) || (in_array($list, ['reads', 'lookups'], true) && ($scan[$key]['narrowed'] ?? false))) {
                $violations[] = "{$list} allowlist entry {$key} is stale";
            }
        }
    }

    return $violations;
}

/** @return list<string> */
function messageVisibilitySources(): array
{
    $paths = [];

    foreach ((glob(dirname(__DIR__, 2).'/packages/*/src') ?: []) as $root) {
        // The testkit drives tests; it serves no reader.
        if (str_ends_with($root, '/packages/testkit/src')) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            // A schema step creates tables and foreign keys; it reads no row.
            if ($file->isFile() && $file->getExtension() === 'php' && ! str_contains($file->getPathname(), '/Schema/Steps/')) {
                $paths[] = $file->getPathname();
            }
        }
    }

    sort($paths);

    return $paths;
}

it('reads every messages table through MessageVisibility or an explained exception', function (): void {
    $allowlist = require __DIR__.'/message-visibility-allowlist.php';

    expect(messageVisibilityViolations(messageVisibilityScan(messageVisibilitySources()), $allowlist))->toBe([]);
});

it('detects an unnarrowed read through the extracted space-bound model factory', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'chatom-visibility-factory-');

    try {
        file_put_contents($path, <<<'PHP'
<?php
class BoundFactoryReadProbe
{
    public function read(): void
    {
        $model = \Chatom\Spaces\Internal\Persistence\SpaceBoundModel::make(entity: 'message', spaces: $spaces, transactions: $transactions, space: 'default');
        $model->newQuery()->get();
    }
}
PHP);
        $scan = messageVisibilityScan([$path]);
        expect($scan['BoundFactoryReadProbe::read']['touches'])->toBeTrue()
            ->and($scan['BoundFactoryReadProbe::read']['narrowed'])->toBeFalse()
            ->and(messageVisibilityViolations($scan, ['reads' => [], 'status' => [], 'decided' => [], 'lookups' => []]))->toHaveCount(1);
    } finally {
        unlink($path);
    }
});

it('detects an unnarrowed read, an ungated lookup, a status decision and a stale exception', function (): void {
    $path = __DIR__.'/fixtures/message-visibility/UnnarrowedReads.php';
    $scan = messageVisibilityScan([$path]);
    $class = 'Chatom\\Tests\\Arch\\Fixtures\\MessageVisibility\\UnnarrowedReads';

    expect(messageVisibilityViolations($scan, ['reads' => ["{$class}::factory" => 'resolves the model', "{$class}::gone" => 'stale'], 'status' => [], 'decided' => [], 'lookups' => []]))->toBe([
        "{$class}::byHelper ({$path}:24) reads a messages table without MessageVisibility",
        "{$class}::byStatus ({$path}:29) decides by the withholding status outside MessageVisibility",
        "{$class}::byTable ({$path}:34) reads a messages table without MessageVisibility",
        "{$class}::decides ({$path}:39) calls MessageVisibility::decided() off a locked Reauthorize decision",
        "{$class}::lookup ({$path}:54) looks a message up without MessageVisibility",
        "{$class}::relation ({$path}:49) reads a messages table without MessageVisibility",
        "reads allowlist entry {$class}::gone is stale",
    ])
        ->and($scan["{$class}::narrowed"]['narrowed'])->toBeTrue()
        ->and($scan["{$class}::gated"]['narrowed'])->toBeTrue();
});

it('detects a relation read as a property, raw SQL on a messages table and a lookup through another name', function (): void {
    $path = __DIR__.'/fixtures/message-visibility/SyntacticBypasses.php';
    $scan = messageVisibilityScan([$path, dirname(__DIR__, 2).'/packages/core/src/Pins/Models/Pin.php']);
    $class = 'Chatom\\Tests\\Arch\\Fixtures\\MessageVisibility\\SyntacticBypasses';
    $none = ['reads' => [], 'status' => [], 'decided' => [], 'lookups' => []];

    $violations = array_values(array_filter(
        messageVisibilityViolations($scan, $none),
        static fn (string $line): bool => str_starts_with($line, $class),
    ));

    expect($violations)->toBe([
        "{$class}::lookupThroughAnotherName ({$path}:53) looks a message up without MessageVisibility",
        "{$class}::rawInterpolated ({$path}:48) reads a messages table without MessageVisibility",
        "{$class}::rawStatement ({$path}:43) reads a messages table without MessageVisibility",
        "{$class}::rawWhere ({$path}:38) reads a messages table without MessageVisibility",
        "{$class}::relationProperty ({$path}:23) reads a messages table without MessageVisibility",
        "{$class}::relationPropertyInClosure ({$path}:28) reads a messages table without MessageVisibility",
        "{$class}::relationPropertyOfTypedProperty ({$path}:33) reads a messages table without MessageVisibility",
    ])
        ->and(array_keys($scan))->not->toContain("{$class}::plainProperty")
        ->and(array_keys($scan))->not->toContain("{$class}::rawWithoutMessages")
        ->and(array_keys($scan))->not->toContain("{$class}::propertyOfAnotherType");
});
