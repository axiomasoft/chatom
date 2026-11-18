<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use Packman\Attributes\Api;
use Packman\Attributes\Internal as InternalAttribute;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use ReflectionClass;
use ReflectionException;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

/**
 * Classification gate for the PHP public surface: every type outside `\Internal\` carries exactly one of
 * #[Api] / #[Spi]; marked types reference only types their layer may expose; a package references another
 * package's types only through Api/Spi. The same scan feeds the php-api.json manifests.
 */
final class ApiSurface
{
    public const INTERNAL_SEGMENT = '\\Internal\\';

    /** External roots an #[Api] signature may name (besides PHP built-ins). */
    public const API_EXTERNAL = ['Psr\\', 'Carbon\\CarbonInterface', 'Carbon\\CarbonImmutable', 'Illuminate\\Contracts\\'];

    /** Extra external roots an #[Spi] signature may name: the framework it extends. */
    public const SPI_EXTERNAL = ['Illuminate\\', 'Symfony\\Component\\HttpFoundation\\'];

    /** The development-only testkit extends the test framework. */
    public const TESTKIT_PACKAGE = 'testkit';

    public const TESTKIT_EXTERNAL = ['Orchestra\\', 'PHPUnit\\'];

    private const PSEUDO_TYPES = ['int', 'integer', 'string', 'float', 'double', 'bool', 'boolean', 'true', 'false', 'null',
        'void', 'never', 'never-return', 'mixed', 'object', 'array', 'iterable', 'callable', 'resource', 'scalar', 'numeric',
        'self', 'static', '$this', 'parent', 'list', 'non-empty-list', 'non-empty-array', 'array-key', 'class-string',
        'interface-string', 'enum-string', 'trait-string', 'callable-string', 'literal-string', 'non-empty-string',
        'non-falsy-string', 'numeric-string', 'lowercase-string', 'truthy-string', 'positive-int', 'negative-int',
        'non-positive-int', 'non-negative-int', 'non-zero-int', 'key-of', 'value-of', 'int-mask', 'int-mask-of',
        'closed-resource', 'open-resource', 'empty', 'pure-callable', 'callable-array', 'callable-object', 'noreturn'];

    /** @var array<string, array{package: string, file: string}>|null */
    private ?array $types = null;

    /** @var array<string, array{namespace: string, uses: array<string, string>}> */
    private array $fileContext = [];

    private PhpDocParser $docParser;

    private Lexer $lexer;

    /**
     * @param  array<string, string>  $packageSrc  package => absolute src directory
     * @param  string  $namespaceRoot  product namespace; fixtures pass their own root
     * @param  array<string, array{signature: string, internal_types: list<string>, compatibility: string}>  $retainedConstructors
     */
    public function __construct(
        private readonly string $root,
        private readonly array $packageSrc,
        private readonly string $namespaceRoot = 'Chatom\\',
        private readonly array $retainedConstructors = [],
    ) {
        $config = new ParserConfig(usedAttributes: []);
        $this->lexer = new Lexer($config);
        $constExpr = new ConstExprParser($config);
        $this->docParser = new PhpDocParser($config, new TypeParser($config, $constExpr), $constExpr);
    }

    /** The src roots the ownership catalogue declares, by unit (the per-unit php-api.json keeps that name). */
    public static function fromRoot(string $root): self
    {
        /** @var array{constructors: array<string, array{signature: string, internal_types: list<string>, compatibility: string}>} $ledger */
        $ledger = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/Api/retained-spi-constructors.json'), true, flags: JSON_THROW_ON_ERROR);

        return new self($root, OwnersCatalogue::fromRoot($root)->sourceRoots(), retainedConstructors: $ledger['constructors']);
    }

    /** @return array<string, array{package: string, file: string}> FQCN => owner, sorted */
    public function types(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }
        $types = [];
        $parser = (new ParserFactory)->createForHostVersion();
        foreach ($this->packageSrc as $package => $dir) {
            foreach ($this->phpFiles($dir) as $file) {
                $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse((string) file_get_contents($file)) ?? []);
                foreach ((new NodeFinder)->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
                    if ($class->namespacedName !== null) {
                        $types[$class->namespacedName->toString()] = ['package' => $package, 'file' => $file];
                    }
                }
            }
        }
        ksort($types);

        return $this->types = $types;
    }

    /**
     * @return array{layer: 'api'|'spi'|'none', kind: ?string, since: ?string, error: ?string}
     */
    public function classify(string $fqcn): array
    {
        $ref = $this->reflect($fqcn);
        $api = $ref->getAttributes(Api::class);
        $spi = $ref->getAttributes(Spi::class);

        if ($api !== [] && $spi !== []) {
            return ['layer' => 'none', 'kind' => null, 'since' => null, 'error' => 'double-marked'];
        }

        try {
            if ($api !== []) {
                $attr = $api[0]->newInstance();
                if (preg_match('/^\d+\.\d+$/', $attr->since) !== 1) {
                    return ['layer' => 'none', 'kind' => null, 'since' => null, 'error' => "invalid-marker: Api since [{$attr->since}] must be MAJOR.MINOR."];
                }

                return ['layer' => 'api', 'kind' => null, 'since' => $attr->since, 'error' => null];
            }

            if ($spi !== []) {
                $attr = $spi[0]->newInstance();
                if (preg_match('/^\d+\.\d+$/', $attr->since) !== 1) {
                    return ['layer' => 'none', 'kind' => null, 'since' => null, 'error' => "invalid-marker: Spi since [{$attr->since}] must be MAJOR.MINOR."];
                }

                return ['layer' => 'spi', 'kind' => $attr->kind->value, 'since' => $attr->since, 'error' => null];
            }
        } catch (Throwable $e) {
            return ['layer' => 'none', 'kind' => null, 'since' => null, 'error' => 'invalid-marker: '.$e->getMessage()];
        }

        return ['layer' => 'none', 'kind' => null, 'since' => null, 'error' => null];
    }

    public static function isInternal(string $fqcn): bool
    {
        if (str_contains($fqcn, self::INTERNAL_SEGMENT)) {
            return true;
        }

        if (class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn)) {
            return new ReflectionClass($fqcn)->getAttributes(InternalAttribute::class) !== [];
        }

        return false;
    }

    /**
     * Every rule violation, one sorted line each: "<rule> <subject>[ <detail>]".
     *
     * @return list<string>
     */
    public function violations(): array
    {
        $out = [];
        $retained = $this->retainedConstructorReferences($out);
        foreach ($this->types() as $fqcn => $owner) {
            $c = $this->classify($fqcn);

            if ($c['error'] !== null) {
                $out[] = "R3 {$fqcn} {$c['error']}";

                continue;
            }

            if (self::isInternal($fqcn)) {
                if ($c['layer'] !== 'none') {
                    $out[] = "R1 {$fqcn} internal type carries #[".ucfirst($c['layer']).']';
                }

                continue;
            }

            if ($c['layer'] === 'none') {
                $out[] = "R2 {$fqcn} unclassified";

                continue;
            }
            foreach ($this->shapeViolations($fqcn, $c) as $line) {
                $out[] = $line;
            }
            foreach ($this->referencedTypes($fqcn) as [$where, $name]) {
                $problem = $this->leak($fqcn, $c['layer'], $name, $owner['package'] === self::TESTKIT_PACKAGE);

                if ($problem !== null && ! ($problem === 'internal' && $where === '__construct()'
                    && in_array($name, $retained[$fqcn] ?? [], true))) {
                    $out[] = "R5 {$fqcn} {$where} -> {$name} ({$problem})";
                }
            }
        }
        foreach ($this->crossPackageReferences() as [$file, $package, $name, $owner]) {
            $problem = $this->foreignUse($name);

            if ($problem !== null) {
                $rel = ltrim(substr($file, strlen($this->root)), '/');
                $out[] = "R6 {$rel} {$package} -> {$owner}:{$name} ({$problem})";
            }
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * Preserve only the recorded ABI edges, never a whole class, method category or internal type.
     * A changed signature or dependency set invalidates the entire entry and leaves its leaks visible.
     *
     * @param  list<string>  $violations
     * @return array<string, list<string>>
     */
    private function retainedConstructorReferences(array &$violations): array
    {
        $retained = [];
        foreach ($this->retainedConstructors as $fqcn => $entry) {
            if (! isset($this->types()[$fqcn])) {
                $violations[] = "R7 {$fqcn} retained constructor is missing";

                continue;
            }
            $ref = $this->reflect($fqcn);
            $constructor = $ref->getConstructor();
            $classification = $this->classify($fqcn);
            $internal = [];
            foreach ($this->referencedTypes($fqcn) as [$where, $name]) {
                if ($where === '__construct()' && self::isInternal($name)) {
                    $internal[] = $name;
                }
            }
            $internal = array_values(array_unique($internal));
            sort($internal);
            $expected = $entry['internal_types'];
            sort($expected);

            if ($classification['layer'] !== 'spi' || $classification['kind'] !== SpiKind::Call->value
                || $classification['since'] !== '1.0' || $classification['error'] !== null
                || ! $ref->isFinal() || ! $ref->isReadOnly() || $constructor === null
                || ! $constructor->isPublic() || $constructor->getDeclaringClass()->getName() !== $fqcn
                || ApiManifest::signature($constructor) !== $entry['signature']
                || $internal === [] || $internal !== $expected || trim($entry['compatibility']) === '') {
                $violations[] = "R7 {$fqcn} retained constructor no longer matches its compatibility record";

                continue;
            }
            $retained[$fqcn] = $internal;
        }

        return $retained;
    }

    /**
     * @param  array{layer: string, kind: ?string, since: ?string, error: ?string}  $c
     * @return list<string>
     */
    private function shapeViolations(string $fqcn, array $c): array
    {
        $ref = $this->reflect($fqcn);
        $isClass = ! $ref->isInterface() && ! $ref->isTrait() && ! $ref->isEnum();
        $out = [];

        if ($c['layer'] === 'api') {
            if ($ref->isTrait()) {
                $out[] = "R4 {$fqcn} #[Api] trait (a trait is only ever an Spi implement surface)";
            } elseif ($isClass && ! $ref->isFinal() && ! $ref->isSubclassOf(Throwable::class)) {
                // Exception hierarchies stay open for catch-by-parent; every other Api class is final.
                $out[] = "R4 {$fqcn} #[Api] class must be final (only exceptions may be extended)";
            }
        }

        if ($c['layer'] === 'spi' && $c['kind'] === SpiKind::Implement->value && ($ref->isEnum() || ($isClass && $ref->isFinal()))) {
            $out[] = "R4 {$fqcn} #[Spi(IMPLEMENT)] on a final class or enum cannot be implemented";
        }

        if ($c['layer'] === 'spi' && $c['kind'] === SpiKind::Call->value && $ref->isTrait()) {
            $out[] = "R4 {$fqcn} #[Spi(CALL)] trait (use IMPLEMENT: a trait is mixed into the plugin's class)";
        }

        return $out;
    }

    /**
     * Class-like names the declared surface of $fqcn exposes: parents, interfaces, public members (+ protected
     * when extensible), native types and phpdoc (@param/@return/@throws/@var/@extends/@implements/@method/@property).
     *
     * @return list<array{0: string, 1: string}> [where, FQCN]
     */
    public function referencedTypes(string $fqcn): array
    {
        $ref = $this->reflect($fqcn);
        $extensible = ! $ref->isFinal() && ! $ref->isEnum();
        $refs = [];

        if (($parent = $ref->getParentClass()) !== false) {
            $refs[] = ['extends', $parent->getName()];
        }
        foreach ($ref->getInterfaceNames() as $i) {
            $refs[] = ['implements', $i];
        }
        $classDoc = $this->doc($ref->getDocComment());
        $templates = $this->templates($classDoc);
        foreach ($this->docTypes($classDoc, ['@extends', '@implements', '@method', '@property', '@property-read']) as $t) {
            foreach ($this->names($t, (string) $ref->getFileName(), $templates) as $n) {
                $refs[] = ['doc', $n];
            }
        }
        foreach ($ref->getMethods() as $m) {
            if (! $this->ownsMember($m, $ref) || ! ($m->isPublic() || ($extensible && $m->isProtected()))) {
                continue;
            }
            $where = $m->getName().'()';
            foreach ($m->getParameters() as $p) {
                foreach ($this->nativeNames($p->getType()) as $n) {
                    $refs[] = [$where, $n];
                }
            }
            foreach ($this->nativeNames($m->getReturnType()) as $n) {
                $refs[] = [$where, $n];
            }
            $doc = $this->doc($m->getDocComment());
            $scope = [...$templates, ...$this->templates($doc)];
            foreach ($this->docTypes($doc, ['@param', '@return', '@throws']) as $t) {
                foreach ($this->names($t, (string) $m->getFileName(), $scope) as $n) {
                    $refs[] = [$where, $n];
                }
            }
        }
        foreach ($ref->getProperties() as $p) {
            if (! $this->ownsMember($p, $ref) || ! ($p->isPublic() || ($extensible && $p->isProtected()))) {
                continue;
            }
            $where = '$'.$p->getName();
            foreach ($this->nativeNames($p->getType()) as $n) {
                $refs[] = [$where, $n];
            }
            foreach ($this->docTypes($this->doc($p->getDocComment()), ['@var']) as $t) {
                foreach ($this->names($t, (string) $ref->getFileName(), $templates) as $n) {
                    $refs[] = [$where, $n];
                }
            }
        }

        return $refs;
    }

    /** @return ReflectionClass<object> */
    private function reflect(string $fqcn): ReflectionClass
    {
        if (! class_exists($fqcn) && ! interface_exists($fqcn) && ! trait_exists($fqcn)) {
            throw new ReflectionException("Class {$fqcn} does not exist");
        }

        return new ReflectionClass($fqcn);
    }

    /** @param ReflectionClass<object> $ref */
    private function ownsMember(ReflectionMethod|ReflectionProperty $member, ReflectionClass $ref): bool
    {
        // Declared in this type, or by one of our own traits; framework traits/parents are the framework's API.
        if ($member->getDeclaringClass()->getName() !== $ref->getName()) {
            return false;
        }
        $file = $member instanceof ReflectionMethod ? $member->getFileName() : $ref->getFileName();

        return is_string($file) && str_starts_with($file, $this->root.'/packages/');
    }

    private function leak(string $source, string $layer, string $name, bool $testkit = false): ?string
    {
        if ($source === 'Chatom\\Facades\\Chatom' && $name === 'Illuminate\\Support\\Facades\\Facade') {
            return null;
        }

        if (str_starts_with($name, $this->namespaceRoot)) {
            if (! isset($this->types()[$name])) {
                return class_exists($name) || interface_exists($name) || enum_exists($name) ? null : 'unknown type';
            }

            if (self::isInternal($name)) {
                return 'internal';
            }
            $target = $this->classify($name)['layer'];

            return $layer === 'api' && $target === 'spi' ? 'spi in api signature' : null;
        }

        if (str_starts_with($name, 'Packman\\')) {
            return self::isInternal($name) ? 'internal' : null;
        }

        if ((class_exists($name) || interface_exists($name) || enum_exists($name)) && (new ReflectionClass($name))->isInternal()) {
            return null;
        }
        foreach ($testkit ? self::TESTKIT_EXTERNAL : [] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return null;
            }
        }
        foreach ($layer === 'api' ? self::API_EXTERNAL : [...self::API_EXTERNAL, ...self::SPI_EXTERNAL] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return null;
            }
        }

        return 'external type not allowed for #['.ucfirst($layer).']';
    }

    private function foreignUse(string $name): ?string
    {
        if (self::isInternal($name)) {
            return 'internal';
        }

        return $this->classify($name)['layer'] === 'none' ? 'unclassified' : null;
    }

    /**
     * Every Chatom type referenced by package B that another package A owns.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}> [file, B, FQCN, A]
     */
    public function crossPackageReferences(): array
    {
        $types = $this->types();
        $parser = (new ParserFactory)->createForHostVersion();
        $out = [];
        foreach ($this->packageSrc as $package => $dir) {
            foreach ($this->phpFiles($dir) as $file) {
                $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse((string) file_get_contents($file)) ?? []);
                $seen = [];
                foreach ((new NodeFinder)->findInstanceOf($ast, Node\Name::class) as $name) {
                    $fq = $name->getAttribute('resolvedName') ?? ($name instanceof Node\Name\FullyQualified ? $name : null);
                    $n = $fq instanceof Node\Name ? $fq->toString() : $name->toString();

                    if (isset($types[$n]) && $types[$n]['package'] !== $package && ! isset($seen[$n])) {
                        $seen[$n] = true;
                        $out[] = [$file, $package, $n, $types[$n]['package']];
                    }
                }
                foreach ($this->docNamesInFile($file) as $n) {
                    if (isset($types[$n]) && $types[$n]['package'] !== $package && ! isset($seen[$n])) {
                        $seen[$n] = true;
                        $out[] = [$file, $package, $n, $types[$n]['package']];
                    }
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function docNamesInFile(string $file): array
    {
        $names = [];
        foreach (token_get_all((string) file_get_contents($file)) as $t) {
            if (is_array($t) && $t[0] === T_DOC_COMMENT) {
                $doc = $this->doc($t[1]);
                foreach ($this->docTypes($doc, ['@param', '@return', '@throws', '@var', '@extends', '@implements', '@method', '@property', '@property-read', '@template']) as $type) {
                    array_push($names, ...$this->names($type, $file, $this->templates($doc)));
                }
            }
        }

        return $names;
    }

    private function doc(string|false $comment): ?PhpDocNode
    {
        if ($comment === false || $comment === '') {
            return null;
        }

        return $this->docParser->parse(new TokenIterator($this->lexer->tokenize($comment)));
    }

    /** @return list<string> */
    private function templates(?PhpDocNode $doc): array
    {
        if ($doc === null) {
            return [];
        }
        $names = [];
        foreach ($doc->getTags() as $tag) {
            // @template, @template-covariant, @template-contravariant (+ @phpstan-/@psalm- prefixed)
            if (preg_match('/^@(?:phpstan-|psalm-)?template(?:-covariant|-contravariant)?$/', $tag->name) === 1
                && property_exists($tag->value, 'name') && is_string($tag->value->name)) {
                $names[] = $tag->value->name;
            }
        }

        return $names;
    }

    /**
     * @param  list<string>  $tags
     * @return list<TypeNode>
     */
    private function docTypes(?PhpDocNode $doc, array $tags): array
    {
        if ($doc === null) {
            return [];
        }
        $types = [];
        foreach ($doc->getTags() as $tag) {
            if (! in_array($tag->name, $tags, true)) {
                continue;
            }
            $v = $tag->value;

            if (property_exists($v, 'type') && $v->type instanceof TypeNode) {
                $types[] = $v->type;
            }

            if (property_exists($v, 'returnType') && $v->returnType instanceof TypeNode) {
                $types[] = $v->returnType;
            }

            if (property_exists($v, 'bound') && $v->bound instanceof TypeNode) {
                $types[] = $v->bound;
            }

            if (property_exists($v, 'parameters') && is_array($v->parameters)) {
                foreach ($v->parameters as $p) {
                    if (is_object($p) && property_exists($p, 'type') && $p->type instanceof TypeNode) {
                        $types[] = $p->type;
                    }
                }
            }
        }

        return $types;
    }

    /**
     * Resolved class-like names inside a phpdoc type (generics, unions, shapes, callables included).
     *
     * @param  list<string>  $templates
     * @return list<string>
     */
    private function names(TypeNode $type, string $file, array $templates): array
    {
        $out = [];
        $walk = function (mixed $node) use (&$walk, &$out, $file, $templates): void {
            if ($node instanceof ArrayShapeItemNode) {
                // Shape keys are field names; only their value types can leak.
                $walk($node->valueType);

                return;
            }

            if ($node instanceof IdentifierTypeNode) {
                $raw = $node->name;

                if (! in_array(strtolower($raw), self::PSEUDO_TYPES, true) && ! in_array($raw, $templates, true)
                    && preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*$/', $raw) === 1) {
                    $out[] = $this->resolve($raw, $file);
                }

                return;
            }

            if (is_array($node)) {
                $children = $node;
            } elseif ($node instanceof TypeNode || str_starts_with($node::class, 'PHPStan\\PhpDocParser\\Ast\\')) {
                $children = get_object_vars($node);
            } else {
                return;
            }
            foreach ($children as $child) {
                if (is_array($child) || is_object($child)) {
                    $walk($child);
                }
            }
        };
        $walk($type);

        return $out;
    }

    private function resolve(string $name, string $file): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $ctx = $this->fileContext[$file] ??= $this->context($file);
        $first = strtolower(explode('\\', $name)[0]);

        if (isset($ctx['uses'][$first])) {
            $rest = substr($name, strlen(explode('\\', $name)[0]));

            return $ctx['uses'][$first].$rest;
        }

        return ltrim($ctx['namespace'].'\\'.$name, '\\');
    }

    /** @return array{namespace: string, uses: array<string, string>} */
    private function context(string $file): array
    {
        $ast = (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents($file)) ?? [];
        $ns = '';
        $uses = [];
        foreach ((new NodeFinder)->find($ast, static fn (Node $n): bool => $n instanceof Node\Stmt\Namespace_ || $n instanceof Node\Stmt\Use_ || $n instanceof Node\Stmt\GroupUse) as $n) {
            if ($n instanceof Node\Stmt\Namespace_) {
                $ns = $n->name?->toString() ?? '';
            } elseif ($n instanceof Node\Stmt\Use_ && $n->type === Node\Stmt\Use_::TYPE_NORMAL) {
                foreach ($n->uses as $u) {
                    $uses[strtolower($u->getAlias()->toString())] = $u->name->toString();
                }
            } elseif ($n instanceof Node\Stmt\GroupUse) {
                foreach ($n->uses as $u) {
                    $uses[strtolower($u->getAlias()->toString())] = $n->prefix->toString().'\\'.$u->name->toString();
                }
            }
        }

        return ['namespace' => $ns, 'uses' => $uses];
    }

    /** @return list<string> */
    private function nativeNames(?ReflectionType $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof ReflectionNamedType) {
            if ($type->isBuiltin()) {
                return [];
            }
            $n = $type->getName();

            return in_array(strtolower($n), ['self', 'static', 'parent'], true) ? [] : [$n];
        }

        if (! $type instanceof ReflectionUnionType && ! $type instanceof ReflectionIntersectionType) {
            throw new ReflectionException('Unsupported reflection type: '.$type::class);
        }
        $out = [];
        foreach ($type->getTypes() as $t) {
            array_push($out, ...$this->nativeNames($t));
        }

        return $out;
    }

    /** @return list<string> a declared src root without a PHP file fails (no silently skipped source) */
    private function phpFiles(string $dir): array
    {
        return OwnersCatalogue::phpFiles($dir);
    }
}
