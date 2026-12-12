<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use FilesystemIterator;
use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Static purity gate for public value paths. It parses source and the PHP API manifests.
 * It does not execute constructors and it is not a sandbox for arbitrary reflection.
 */
final class ValueObjectPurity
{
    /** Exact legacy host adapters. Not a namespace allowlist. */
    public const array LEGACY_HOST_FACTORIES = [
        'Chatom\\Audit\\Data\\AuditRecord::forActor',
        'Chatom\\Audit\\Data\\AuditId::generate',
        'Chatom\\Agents\\Contracts\\AgentTrigger::withInvocation',
    ];

    /**
     * Pure public values outside a Data namespace. A Data-only manifest walk would miss them.
     * Not a namespace allowlist: a readonly manifest class that is absent here and from EXCLUDED is unclassified.
     *
     * @var list<string>
     */
    public const array CATALOGUE = [
        'Chatom\\Agents\\Contracts\\AgentTrigger',
        'Chatom\\Agents\\Triggers\\ChannelTypeTrigger',
        'Chatom\\Agents\\Triggers\\CommandTrigger',
        'Chatom\\Agents\\Triggers\\DirectChannelTrigger',
        'Chatom\\Agents\\Triggers\\MentionTrigger',
        'Chatom\\Agents\\Triggers\\TextMentionTrigger',
        'Chatom\\Channels\\Events\\ChannelArchived',
        'Chatom\\Channels\\Events\\ChannelCreated',
        'Chatom\\Channels\\Events\\ChannelUpdated',
        'Chatom\\Documents\\Events\\ExtensionUpdated',
        'Chatom\\Documents\\NodeDefinition',
        'Chatom\\Documents\\Pipeline\\NodeMutation',
        'Chatom\\Events\\EventDelivery',
        'Chatom\\Events\\EventEnvelope',
        'Chatom\\Events\\EventFamily',
        'Chatom\\Events\\EventId',
        'Chatom\\Events\\EventSubscription',
        'Chatom\\Events\\IntegrationEvent',
        'Chatom\\Http\\RouteContribution',
        'Chatom\\Members\\Events\\MemberAdded',
        'Chatom\\Members\\Events\\MemberRemoved',
        'Chatom\\Members\\Events\\MemberRoleChanged',
        'Chatom\\Members\\Pipeline\\BootstrappedMembers',
        'Chatom\\Members\\Pipeline\\MembershipMutation',
        'Chatom\\Messages\\Events\\MessageDeleted',
        'Chatom\\Messages\\Events\\MessageEdited',
        'Chatom\\Messages\\Events\\MessageSent',
        'Chatom\\Messages\\Pipeline\\CompletedMessage',
        'Chatom\\Messages\\Pipeline\\MessageMutation',
        'Chatom\\Messages\\Pipeline\\PersistedMessage',
        'Chatom\\Operations\\Pipeline\\OperationDefinition',
        'Chatom\\Operations\\Pipeline\\StageDefinition',
        'Chatom\\Pins\\Events\\MessagePinned',
        'Chatom\\Pins\\Events\\MessageUnpinned',
        'Chatom\\Reactions\\Events\\ReactionAdded',
        'Chatom\\Reactions\\Events\\ReactionRemoved',
        'Chatom\\Reactions\\Pipeline\\ReactionMutation',
        'Chatom\\ReadState\\Events\\MessagesRead',
        'Chatom\\ReadState\\Pipeline\\ReadMutation',
        'Chatom\\Realtime\\Events\\PresenceChanged',
        'Chatom\\Realtime\\Events\\TypingStarted',
        'Chatom\\Realtime\\Events\\TypingStopped',
    ];

    /**
     * Readonly manifest types that are not value-only paths. Each entry is one class, with the reason it stays out.
     *
     * @var array<string, string>
     */
    public const array EXCLUDED = [
        'Chatom\\Attachments\\Configuration\\AttachmentsOptions' => 'options factory, not a value',
        'Chatom\\Audit\\AuditIntents' => 'audit intent service, not a value',
        'Chatom\\Audit\\Audits' => 'host audit service, not a value',
        'Chatom\\Authorization\\Policies\\ChannelPolicy' => 'authorization policy, not a value',
        'Chatom\\Chatom' => 'root service, not a value',
        'Chatom\\Configuration\\ChatomOptions' => 'options factory, not a value',
        'Chatom\\Events\\EventFamilyRegistry' => 'event family registry, not a value',
        'Chatom\\Forum\\Configuration\\ForumOptions' => 'options factory, not a value',
        'Chatom\\Messages\\MessageVisibility' => 'host visibility policy resolves the authorizer and reads channel models',
        'Chatom\\Messages\\Pipeline\\SentMessage' => 'deprecated host carrier stores Chatom\\Messages\\Models\\Message',
        'Chatom\\Messages\\ViewerProjection' => 'deprecated host projection service resolves the container',
        'Chatom\\Operations\\Data\\MessageTransition' => 'legacy host transition carries the channel and message models',
        'Chatom\\Operations\\Data\\OperationResult' => 'operation result carries stage fact objects, not a readonly value',
        'Chatom\\Operations\\Data\\MessageTransitionOutcome' => 'legacy host transition result carries the message model',
        'Chatom\\Operations\\Pipeline\\OperationSnapshot' => 'pipeline snapshot carries the host Actor, not a readonly value',
        'Chatom\\Outbox\\DeliveryWriter' => 'delivery writer service, not a value',
        'Chatom\\Outbox\\OutboxWriter' => 'outbox writer service, not a value',
        'Chatom\\Plugins\\ChatomCorePlugin' => 'extension plugin descriptor, not a value',
        'Chatom\\Plugins\\PluginManifest' => 'plugin manifest service, not a value',
        'Chatom\\Search\\SearchProjectionSource' => 'search projection source, not a value',
        'Chatom\\Search\\SearchProjectionWriter' => 'search projection writer, not a value',
        'Chatom\\Spaces\\PackmanTenantContext' => 'tenant context adapter, not a value',
        'Chatom\\Telemetry\\Signals' => 'telemetry service, not a value',
        'Chatom\\VoiceMessage\\Configuration\\VoiceMessageOptions' => 'options factory, not a value',
        'Chatom\\Webhooks\\Configuration\\WebhooksOptions' => 'options factory, not a value',
    ];

    private const array HELPERS = ['resolve', 'app', 'config', 'env'];

    private const array CLOCKS = ['now', 'time', 'microtime', 'hrtime'];

    private const array SCALARS = [
        'int', 'integer', 'string', 'float', 'double', 'bool', 'boolean', 'true', 'false', 'null', 'mixed',
        'array', 'iterable', 'void', 'never', 'scalar', 'numeric', 'array-key', 'class-string', 'non-empty-string',
        'positive-int', 'negative-int', 'non-negative-int', 'non-positive-int', 'non-empty-list', 'list', 'self',
        'static', 'parent', 'callable-string',
    ];

    /** @var array<string, array{kind: string, readonly: bool, file: string, uses: array<string, string>, namespace: string, node: Class_|Enum_|Interface_|Trait_}> */
    private array $parsed = [];

    /** @var array<string, true> */
    private array $queued = [];

    /** @var list<string> */
    private array $scanned = [];

    /** @var list<array{code: string, subject: string, reason: string}> */
    private array $violations = [];

    /** @var array<string, string>|null */
    private ?array $prefixes = null;

    private bool $evaluated = false;

    /**
     * @param  list<string>  $manifests
     * @param  list<string>  $sources
     * @param  list<string>  $catalogue
     * @param  list<string>  $legacy
     * @param  array<string, string>  $excluded
     */
    public function __construct(
        private readonly string $root,
        private readonly array $manifests,
        private readonly array $sources,
        private readonly array $catalogue,
        private readonly array $legacy,
        private readonly array $excluded,
    ) {}

    public static function repository(string $root): self
    {
        return new self(
            $root,
            glob($root.'/packages/*/resources/contracts/php-api.json') ?: [],
            glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [],
            self::CATALOGUE,
            self::LEGACY_HOST_FACTORIES,
            self::EXCLUDED,
        );
    }

    public static function fixture(string $directory): self
    {
        return new self($directory, [$directory.'/manifest.json'], [$directory.'/src'], [], self::LEGACY_HOST_FACTORIES, []);
    }

    /** @return list<string> */
    public function scanned(): array
    {
        $this->evaluate();

        return $this->scanned;
    }

    /** @return list<array{code: string, subject: string, reason: string}> */
    public function violations(): array
    {
        $this->evaluate();

        return $this->violations;
    }

    private function evaluate(): void
    {
        if ($this->evaluated) {
            return;
        }

        $this->evaluated = true;

        $required = $this->requiredTypes();
        $pending = array_keys($required);
        $done = [];

        while ($pending !== []) {
            $class = array_shift($pending);

            if (isset($done[$class])) {
                continue;
            }

            $done[$class] = true;

            if (isset($this->excluded[$class])) {
                continue;
            }

            $this->scanned[] = $class;
            $this->scanClass($class);

            foreach (array_keys($this->queued) as $extra) {
                if (! isset($done[$extra])) {
                    $pending[] = $extra;
                }
            }
        }

        sort($this->scanned);
        $this->scanLegacyCalls();
        $this->guardUnclassified();
        usort($this->violations, static fn (array $a, array $b): int => [$a['code'], $a['subject'], $a['reason']] <=> [$b['code'], $b['subject'], $b['reason']]);
    }

    /** @return array<string, true> */
    private function requiredTypes(): array
    {
        $required = [];

        foreach ($this->manifests as $manifest) {
            if (! is_file($manifest)) {
                $this->hit('manifest-missing', $manifest, 'PHP API manifest is missing');

                continue;
            }

            $decoded = json_decode((string) file_get_contents($manifest), true);
            $types = is_array($decoded) ? ($decoded['types'] ?? $decoded['symbols'] ?? null) : null;

            if (! is_array($types)) {
                $this->hit('manifest-invalid', $manifest, 'PHP API manifest has no types object');

                continue;
            }

            foreach ($types as $class => $type) {
                if (is_string($class) && preg_match('/\\\\Data\\\\[^\\\\]+$/', $class) === 1) {
                    $required[$class] = true;
                }
            }
        }

        foreach ($this->catalogue as $class) {
            $required[$class] = true;
        }

        ksort($required);

        return $required;
    }

    private function scanClass(string $class): void
    {
        $info = $this->describe($class);

        if ($info === null) {
            $this->hit('unclassified-data', $class, 'public Data or catalogue value has no source file');

            return;
        }

        if ($info['kind'] === 'enum') {
            $this->scanMethods($class, $info['node'], $info['file']);

            return;
        }

        if ($info['kind'] !== 'class') {
            $this->hit('unknown-mutable', $class, 'public value path is not a readonly class');

            return;
        }

        if (! $info['readonly']) {
            $this->hit('not-readonly', $class, 'value path is not a readonly class');

            return;
        }

        $this->scanMethods($class, $info['node'], $info['file']);
        $this->scanState($class, $info['node'], $info['uses'], $info['namespace']);
    }

    private function scanMethods(string $class, Class_|Enum_|Interface_|Trait_ $node, string $file): void
    {
        if (! $node instanceof Class_ && ! $node instanceof Enum_ && ! $node instanceof Trait_) {
            return;
        }

        foreach ($node->getMethods() as $method) {
            $name = $method->name->toString();
            $label = $class.'::'.$name;

            if (! $method->isStatic() && $name !== '__construct') {
                continue;
            }

            if (in_array($label, $this->legacy, true)) {
                $doc = $method->getDocComment()?->getText() ?? '';

                if (! str_contains($doc, '@deprecated') || ! str_contains($doc, 'Host-only')) {
                    $this->hit('legacy-not-deprecated', $label, 'legacy host factory is missing the host-only deprecation');
                }

                continue;
            }

            foreach ((new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => true) as $child) {
                $impurity = $this->impurity($child);

                if ($impurity !== null) {
                    $this->hit($impurity[0], $label, $impurity[1].' at line '.$child->getStartLine());

                    break;
                }
            }
        }
    }

    /** @param array<string, string> $uses */
    private function scanState(string $class, Class_ $node, array $uses, string $namespace): void
    {
        $templates = $this->templates(($node->getDocComment()?->getText() ?? '').($this->constructorDoc($node)));
        $parameters = $this->parameterDocs($node);

        foreach ($node->getProperties() as $property) {
            $var = $this->varDoc($property->getDocComment()?->getText() ?? '');

            foreach ($property->props as $prop) {
                $name = $prop->name->toString();
                $docs = array_values(array_filter(
                    [$parameters[$name] ?? null, $var],
                    static fn (?string $type): bool => $type !== null && $type !== '',
                ));
                $this->acceptStored(
                    $node,
                    $name,
                    $this->nativeType($property->type),
                    $docs,
                    $class.'::$'.$name,
                    $uses,
                    $namespace,
                    $templates,
                );
            }
        }

        foreach ($node->getMethods() as $method) {
            if ($method->name->toString() !== '__construct') {
                continue;
            }

            foreach ($method->params as $param) {
                if (! $param->isPromoted() || ! $param->var instanceof Node\Expr\Variable || ! is_string($param->var->name)) {
                    continue;
                }

                $name = $param->var->name;
                $documented = $parameters[$name] ?? null;
                $this->acceptStored(
                    $node,
                    $name,
                    $this->nativeType($param->type),
                    $documented === null || $documented === '' ? [] : [$documented],
                    $class.'::$'.$name,
                    $uses,
                    $namespace,
                    $templates,
                );
            }
        }
    }

    /**
     * @param  list<string>  $docs
     * @param  array<string, string>  $uses
     * @param  list<string>  $templates
     */
    private function acceptStored(Class_ $node, string $property, ?string $native, array $docs, string $subject, array $uses, string $namespace, array $templates): void
    {
        $expressions = $docs;

        if ($native !== null && $native !== '') {
            $expressions[] = $native;
        }

        if ($expressions === []) {
            return;
        }

        $issue = null;

        foreach ($expressions as $expression) {
            $found = $this->containerIssue($expression, $uses, $namespace, $templates);

            if ($found === null) {
                return;
            }

            $issue ??= $found;
        }

        if ($issue === null) {
            return;
        }

        if ($issue[0] === 'unknown-mutable' && $this->storesNormalized($node, $property)) {
            return;
        }

        $this->hit($issue[0], $subject, $issue[1]);
    }

    /**
     * @param  array<string, string>  $uses
     * @param  list<string>  $templates
     * @return array{0: string, 1: string}|null
     */
    private function containerIssue(string $expression, array $uses, string $namespace, array $templates): ?array
    {
        $bad = $this->unprovenType($expression, $uses, $namespace, $templates);

        if ($bad === null) {
            return null;
        }

        if (in_array(strtolower($bad), ['callable', 'closure'], true) || str_ends_with($bad, '\\Closure')) {
            return ['service-callback', 'stores a callback'];
        }

        if ($this->isMutable($bad)) {
            return ['mutable-child', 'reaches mutable type '.$bad];
        }

        return ['unknown-mutable', 'stores unproven '.$bad];
    }

    /**
     * @param  array<string, string>  $uses
     * @param  list<string>  $templates
     */
    private function unprovenType(string $type, array $uses, string $namespace, array $templates): ?string
    {
        $type = trim($this->stripClassStrings($type));

        if ($type === '') {
            return null;
        }

        foreach ($this->splitTop($type, '|') as $part) {
            $part = trim($part);

            if ($part === '' || strcasecmp($part, 'null') === 0) {
                continue;
            }

            $bad = $this->unprovenAtomic($part, $uses, $namespace, $templates);

            if ($bad !== null) {
                return $bad;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $uses
     * @param  list<string>  $templates
     */
    private function unprovenAtomic(string $type, array $uses, string $namespace, array $templates): ?string
    {
        $type = trim($type);

        if (str_starts_with($type, '?')) {
            return $this->unprovenType(substr($type, 1), $uses, $namespace, $templates);
        }

        if (str_starts_with($type, '(') && str_ends_with($type, ')')) {
            return $this->unprovenType(substr($type, 1, -1), $uses, $namespace, $templates);
        }

        if (str_ends_with($type, '[]')) {
            return $this->unprovenType(substr($type, 0, -2), $uses, $namespace, $templates);
        }

        $lower = strtolower($type);

        if (in_array($lower, ['array', 'iterable', 'mixed', 'non-empty-array'], true)) {
            return $lower === 'non-empty-array' ? 'array' : $lower;
        }

        if (preg_match('/^(?:non-empty-)?list\s*<(.+)>$/i', $type, $list) === 1) {
            return $this->unprovenType($list[1], $uses, $namespace, $templates);
        }

        if (preg_match('/^(?:array|iterable|non-empty-array)\s*<(.*)>$/is', $type, $generic) === 1) {
            $args = $this->splitTop($generic[1], ',');

            return $this->unprovenType($args === [] ? 'mixed' : $args[count($args) - 1], $uses, $namespace, $templates);
        }

        if (preg_match('/^array\s*\{(.*)\}$/is', $type, $shape) === 1) {
            foreach ($this->splitTop($shape[1], ',') as $field) {
                $field = trim($field);

                if ($field === '') {
                    continue;
                }

                $colon = $this->splitPosition($field, ':');
                $fieldType = $colon === null ? $field : trim(substr($field, $colon + 1));
                $bad = $this->unprovenType($fieldType, $uses, $namespace, $templates);

                if ($bad !== null) {
                    return $bad;
                }
            }

            return null;
        }

        if (preg_match('/^(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)\s*<.*>$/s', $type, $genericClass) === 1) {
            return $this->unprovenAtomic($genericClass[1], $uses, $namespace, $templates);
        }

        if (in_array($lower, self::SCALARS, true) || in_array($type, $templates, true)) {
            return null;
        }

        $class = $this->qualify(ltrim($type, '\\'), $uses, $namespace);

        if (in_array($class, $templates, true) || in_array(strtolower($class), self::SCALARS, true)) {
            return null;
        }

        if (in_array($class, ['DateTimeImmutable', 'Carbon\\CarbonImmutable', 'SensitiveParameterValue'], true)) {
            return null;
        }

        if ($this->isMutable($class)) {
            return $class;
        }

        $info = $this->describe($class);

        if ($info === null) {
            return $class;
        }

        if ($info['kind'] === 'enum' || $this->isEnumContract($info)) {
            return null;
        }

        if ($info['kind'] === 'class' && $info['readonly']) {
            $this->queued[$class] = true;

            return null;
        }

        return $class;
    }

    /** @return list<string> */
    private function splitTop(string $type, string $delimiter): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        $length = strlen($type);

        for ($i = 0; $i < $length; $i++) {
            $char = $type[$i];

            if ($char === '<' || $char === '{' || $char === '(') {
                $depth++;
            } elseif (($char === '>' || $char === '}' || $char === ')') && $depth > 0) {
                $depth--;
            } elseif ($depth === 0 && $char === $delimiter) {
                $parts[] = substr($type, $start, $i - $start);
                $start = $i + 1;
            }
        }

        $parts[] = substr($type, $start);

        return $parts;
    }

    private function splitPosition(string $type, string $delimiter): ?int
    {
        $depth = 0;
        $length = strlen($type);

        for ($i = 0; $i < $length; $i++) {
            $char = $type[$i];

            if ($char === '<' || $char === '{' || $char === '(') {
                $depth++;
            } elseif (($char === '>' || $char === '}' || $char === ')') && $depth > 0) {
                $depth--;
            } elseif ($depth === 0 && $char === $delimiter) {
                return $i;
            }
        }

        return null;
    }

    private function storesNormalized(Class_ $class, string $property): bool
    {
        foreach ($class->getMethods() as $method) {
            if ($method->name->toString() !== '__construct') {
                continue;
            }

            foreach ($method->stmts ?? [] as $statement) {
                if (! $statement instanceof Node\Stmt\Expression || ! $statement->expr instanceof Node\Expr\Assign) {
                    continue;
                }

                if (! $this->assignsProperty($statement->expr->var, $property)) {
                    continue;
                }

                return $this->isNormalizedExpr($statement->expr->expr);
            }
        }

        return false;
    }

    private function assignsProperty(Node\Expr $var, string $property): bool
    {
        return $var instanceof Node\Expr\PropertyFetch
            && $var->var instanceof Node\Expr\Variable
            && $var->var->name === 'this'
            && $var->name instanceof Node\Identifier
            && $var->name->toString() === $property;
    }

    private function isNormalizedExpr(Node\Expr $expr): bool
    {
        if ($expr instanceof Node\Expr\StaticCall) {
            return $this->isNormalizerCall($expr);
        }

        if ($expr instanceof Node\Expr\Ternary) {
            return $this->isNormalizedOrEmpty($expr->if ?? $expr->cond) && $this->isNormalizedOrEmpty($expr->else);
        }

        if ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name && strtolower($expr->name->toString()) === 'array_map') {
            $callback = $expr->args[0]->value ?? null;

            return $callback instanceof Node\Expr && $this->isNormalizerRef($callback);
        }

        return false;
    }

    private function isNormalizedOrEmpty(Node\Expr $expr): bool
    {
        if ($expr instanceof Node\Expr\ConstFetch && strtolower($expr->name->toString()) === 'null') {
            return true;
        }

        return $this->isNormalizedExpr($expr);
    }

    private function isNormalizerRef(Node\Expr $expr): bool
    {
        if ($expr instanceof Node\Expr\StaticCall) {
            return $this->isNormalizerCall($expr);
        }

        if ($expr instanceof Node\Expr\ArrowFunction) {
            return $this->isNormalizedExpr($expr->expr);
        }

        if ($expr instanceof Node\Expr\Closure) {
            foreach ($expr->stmts as $statement) {
                if ($statement instanceof Node\Stmt\Return_ && $statement->expr instanceof Node\Expr && $this->isNormalizedExpr($statement->expr)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isNormalizerCall(Node\Expr\StaticCall $call): bool
    {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
            return false;
        }

        $class = $call->class->toString();
        $method = strtolower($call->name->toString());

        return (str_ends_with($class, 'ImmutableJson') && in_array($method, ['object', 'copy'], true))
            || (str_ends_with($class, 'ReadonlyValues') && $method === 'groups');
    }

    /** @return array<string, string> */
    private function parameterDocs(Class_ $node): array
    {
        $docs = [];

        if (preg_match_all('/@param\s+([^\r\n*]+?)\s+\$([A-Za-z_][A-Za-z0-9_]*)/', $this->constructorDoc($node), $matches, PREG_SET_ORDER) < 1) {
            return $docs;
        }

        foreach ($matches as $match) {
            $docs[$match[2]] = trim($match[1]);
        }

        return $docs;
    }

    private function varDoc(string $doc): ?string
    {
        if (preg_match('/@var\s+([^\r\n*]+)/', $doc, $match) !== 1) {
            return null;
        }

        return trim($match[1]);
    }

    private function nativeType(?Node $type): ?string
    {
        if ($type instanceof Node\NullableType) {
            $inner = $this->nativeType($type->type);

            return $inner === null ? null : '?'.$inner;
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $glue = $type instanceof Node\UnionType ? '|' : '&';

            return implode($glue, array_map(fn (Node $part): string => $this->nativeType($part) ?? 'mixed', $type->types));
        }

        if ($type instanceof Node\Identifier || $type instanceof Node\Name) {
            return $type->toString();
        }

        return null;
    }

    private function guardUnclassified(): void
    {
        $scanned = array_fill_keys($this->scanned, true);

        foreach ($this->manifestTypes() as $class) {
            $info = $this->describe($class);

            if ($info === null || $info['kind'] !== 'class' || ! $info['readonly']) {
                continue;
            }

            if (isset($this->excluded[$class]) || isset($scanned[$class])) {
                continue;
            }

            $this->hit('unclassified-value', $class, 'readonly manifest value is neither scanned nor excluded');
        }
    }

    /** @return list<string> */
    private function manifestTypes(): array
    {
        $types = [];

        foreach ($this->manifests as $manifest) {
            if (! is_file($manifest)) {
                continue;
            }

            $decoded = json_decode((string) file_get_contents($manifest), true);
            $manifestTypes = is_array($decoded) ? ($decoded['types'] ?? $decoded['symbols'] ?? null) : null;

            if (! is_array($manifestTypes)) {
                continue;
            }

            foreach ($manifestTypes as $class => $type) {
                if (is_string($class)) {
                    $types[$class] = true;
                }
            }
        }

        return array_keys($types);
    }

    private function constructorDoc(Class_ $node): string
    {
        foreach ($node->getMethods() as $method) {
            if ($method->name->toString() === '__construct') {
                return $method->getDocComment()?->getText() ?? '';
            }
        }

        return '';
    }

    /** @return list<string> */
    private function templates(string $doc): array
    {
        preg_match_all('/@template(?:-covariant|-contravariant)?\s+([A-Za-z_][A-Za-z0-9_]*)/', $doc, $matches);

        return $matches[1];
    }

    /**
     * @param  array{kind: string, readonly: bool, file: string, uses: array<string, string>, namespace: string, node: Class_|Enum_|Interface_|Trait_}  $info
     */
    private function isEnumContract(array $info): bool
    {
        if (! $info['node'] instanceof Interface_) {
            return false;
        }

        foreach ($info['node']->extends as $name) {
            $extended = $name->toString();

            if (in_array($extended, ['BackedEnum', 'UnitEnum'], true) || str_ends_with($extended, '\\BackedEnum') || str_ends_with($extended, '\\UnitEnum')) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: string}|null */
    private function impurity(Node $node): ?array
    {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower($node->name->toString());

            if (in_array($name, self::HELPERS, true)) {
                return ['resolve-helper', 'calls '.$name.'()'];
            }

            if (in_array($name, self::CLOCKS, true)) {
                return ['clock', 'calls '.$name.'()'];
            }
        }

        if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name) {
            $class = $node->class->toString();
            $method = $node->name instanceof Node\Identifier ? $node->name->toString() : '';

            if (str_contains($class, '\\Facades\\') || $class === 'Illuminate\\Container\\Container' || str_ends_with($class, '\\Facade')) {
                return ['static-container', 'resolves '.$class.'::'.$method.'()'];
            }

            if (strtolower($method) === 'now' && str_contains($class, 'Carbon')) {
                return ['clock', 'reads the clock through '.$class.'::'.$method.'()'];
            }

            if ($class === 'Illuminate\\Support\\Str' && in_array(strtolower($method), ['uuid', 'uuid7', 'ordereduuid'], true)) {
                return ['context-mint', 'mints a context-dependent UUID through Str::'.$method.'()'];
            }
        }

        if ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name) {
            $class = $node->class->toString();

            if ($this->isMutable($class) || $class === 'DateTime') {
                return ['mutable-child', 'constructs '.$class];
            }

            if (($class === 'DateTimeImmutable' || str_ends_with($class, '\\DateTimeImmutable')) && $node->args === []) {
                return ['clock', 'constructs the current time'];
            }
        }

        return null;
    }

    private function scanLegacyCalls(): void
    {
        foreach ($this->sources as $source) {
            if (! is_dir($source)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = $file->getPathname();
                $code = (string) file_get_contents($path);
                $needles = ['withInvocation'];

                foreach ($this->legacy as $label) {
                    [$owner, $method] = explode('::', $label, 2);
                    $needles[] = substr($owner, strrpos($owner, '\\') + 1).'::'.$method;
                }

                $matched = false;

                foreach ($needles as $needle) {
                    if (str_contains($code, $needle)) {
                        $matched = true;

                        break;
                    }
                }

                if (! $matched) {
                    continue;
                }

                $ast = $this->parse($code, $path);

                foreach ((new NodeFinder)->find($ast, static fn (Node $node): bool => $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) as $call) {
                    if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier) {
                        $label = $call->class->toString().'::'.$call->name->toString();

                        if (in_array($label, $this->legacy, true)) {
                            $this->hit('first-party-legacy-call', $this->relative($path), 'calls '.$label);
                        }
                    }

                    if (($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall) && $call->name instanceof Node\Identifier && $call->name->toString() === 'withInvocation') {
                        $this->hit('first-party-legacy-call', $this->relative($path), 'calls AgentTrigger::withInvocation');
                    }
                }
            }
        }
    }

    private function returnsSelf(Node\Stmt\ClassMethod $method, string $class): bool
    {
        $type = $method->returnType;

        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        if (! $type instanceof Node\Name) {
            return false;
        }

        $name = $type->toString();

        return in_array(strtolower($name), ['self', 'static'], true) || $name === $class;
    }

    private function isMutable(string $class): bool
    {
        return in_array($class, [
            'ArrayObject', 'ArrayIterator', 'DateTime', 'stdClass',
            'Illuminate\\Support\\Collection', 'Illuminate\\Database\\Eloquent\\Collection',
            'Illuminate\\Database\\Eloquent\\Model', 'Illuminate\\Contracts\\Container\\Container',
            'Carbon\\Carbon',
        ], true) || str_contains($class, '\\Models\\') || str_ends_with($class, '\\Collection') || str_ends_with($class, '\\Model');
    }

    /** @param array<string, string> $uses */
    private function qualify(string $name, array $uses, string $namespace): string
    {
        $name = ltrim($name, '\\');

        if (in_array(strtolower($name), ['self', 'static', 'parent'], true)) {
            return $namespace;
        }

        if (isset($uses[$name])) {
            return $uses[$name];
        }

        $head = strstr($name, '\\', true) ?: $name;

        if (isset($uses[$head])) {
            return $uses[$head].substr($name, strlen($head));
        }

        if (! str_contains($name, '\\')) {
            if (in_array($name, ['DateTimeImmutable', 'DateTimeZone', 'DateTime', 'ArrayObject', 'ArrayIterator', 'Closure', 'stdClass', 'Stringable', 'Traversable', 'UnitEnum', 'BackedEnum', 'JsonSerializable'], true)) {
                return $name;
            }

            if ($namespace !== '') {
                $candidate = $namespace.'\\'.$name;

                if ($this->locate($candidate) !== null) {
                    return $candidate;
                }
            }
        }

        return $name;
    }

    /**
     * @return array{kind: string, readonly: bool, file: string, uses: array<string, string>, namespace: string, node: Class_|Enum_|Interface_|Trait_}|null
     */
    private function describe(string $class): ?array
    {
        if (isset($this->parsed[$class])) {
            return $this->parsed[$class];
        }

        $file = $this->locate($class);

        if ($file === null) {
            return null;
        }

        $this->parseFile($file);

        return $this->parsed[$class] ?? null;
    }

    private function parseFile(string $file): void
    {
        $ast = $this->parse((string) file_get_contents($file), $file);

        foreach ($ast as $node) {
            if (! $node instanceof Namespace_) {
                continue;
            }

            $namespace = $node->name?->toString() ?? '';
            $uses = $this->uses($node);

            foreach ($node->stmts as $stmt) {
                if (! $stmt instanceof Class_ && ! $stmt instanceof Enum_ && ! $stmt instanceof Interface_ && ! $stmt instanceof Trait_) {
                    continue;
                }

                $name = $stmt->name?->toString();

                if ($name === null) {
                    continue;
                }

                $this->parsed[$namespace === '' ? $name : $namespace.'\\'.$name] = [
                    'kind' => match (true) {
                        $stmt instanceof Enum_ => 'enum',
                        $stmt instanceof Interface_ => 'interface',
                        $stmt instanceof Trait_ => 'trait',
                        default => 'class',
                    },
                    'readonly' => $stmt instanceof Class_ && $stmt->isReadonly(),
                    'file' => $file,
                    'uses' => $uses,
                    'namespace' => $namespace,
                    'node' => $stmt,
                ];
            }
        }
    }

    /** @return array<string, string> */
    private function uses(Namespace_ $namespace): array
    {
        $uses = [];

        foreach ($namespace->stmts as $stmt) {
            if ($stmt instanceof Use_) {
                foreach ($stmt->uses as $use) {
                    $uses[$use->alias?->toString() ?? $use->name->getLast()] = $use->name->toString();
                }
            }

            if ($stmt instanceof GroupUse) {
                foreach ($stmt->uses as $use) {
                    $uses[$use->alias?->toString() ?? $use->name->getLast()] = $stmt->prefix->toString().'\\'.$use->name->toString();
                }
            }
        }

        return $uses;
    }

    /** @return list<Node\Stmt> */
    private function parse(string $code, string $file): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $ast = $parser->parse($code);

        if ($ast === null) {
            throw new RuntimeException('Cannot parse '.$file);
        }

        return (new NodeTraverser(new NameResolver))->traverse($ast);
    }

    private function locate(string $class): ?string
    {
        foreach ($this->prefixes() as $prefix => $directory) {
            if ($prefix !== '' && ! str_starts_with($class.'\\', $prefix.'\\') && $class !== $prefix) {
                continue;
            }

            $relative = $prefix === '' ? $class : substr($class, strlen($prefix) + 1);
            $path = $directory.'/'.str_replace('\\', '/', $relative).'.php';

            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private function prefixes(): array
    {
        if ($this->prefixes !== null) {
            return $this->prefixes;
        }

        $prefixes = [];

        foreach ($this->sources as $source) {
            $composer = dirname($source).'/composer.json';

            if (is_file($composer)) {
                $this->readPrefixes($composer, $prefixes);
            }
        }

        if ($prefixes === []) {
            $prefixes[''] = rtrim($this->sources[0] ?? $this->root, '/');
        }

        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $this->prefixes = $prefixes;
    }

    /** @param array<string, string> $prefixes */
    private function readPrefixes(string $composer, array &$prefixes): void
    {
        $decoded = json_decode((string) file_get_contents($composer), true);
        $root = dirname($composer);

        foreach (is_array($decoded) ? ($decoded['autoload']['psr-4'] ?? []) : [] as $prefix => $path) {
            if (is_string($prefix) && is_string($path)) {
                $prefixes[rtrim($prefix, '\\')] = $root.'/'.trim($path, '/');
            }
        }
    }

    private function stripClassStrings(string $type): string
    {
        $previous = null;

        while ($previous !== $type) {
            $previous = $type;
            $type = preg_replace('/class-string\s*<[^<>]*>/', 'string', $type) ?? $type;
        }

        return preg_replace('/class-string\b/', 'string', $type) ?? $type;
    }

    private function relative(string $path): string
    {
        $root = rtrim($this->root, '/').'/';

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    private function hit(string $code, string $subject, string $reason): void
    {
        $this->violations[] = ['code' => $code, 'subject' => $subject, 'reason' => $reason];
    }
}
