<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use ReflectionClass;
use ReflectionEnum;
use ReflectionEnumBackedCase;
use ReflectionMethod;
use stdClass;

/**
 * Deterministic per-package manifest of the classified PHP surface (packages/<pkg>/resources/contracts/php-api.json).
 * It is the SemVer snapshot: CI fails when a manifest is stale; it changes only through generate-api-manifest.php.
 */
final class ApiManifest
{
    public const SCHEMA = 'chatom.php-api/1';

    public function __construct(private readonly ApiSurface $surface) {}

    /**
     * @param  array<string, array<string, mixed>>  $platform  package => platform section (routes, commands, …)
     * @return array<string, array<string, mixed>> package => manifest
     */
    public function build(array $platform = []): array
    {
        $out = [];
        foreach ($this->surface->types() as $fqcn => $owner) {
            if (ApiSurface::isInternal($fqcn)) {
                continue;
            }
            $out[$owner['package']]['types'][$fqcn] = $this->typeEntry($fqcn);
        }
        foreach (array_keys($platform) as $package) {
            $out[$package] ??= ['types' => []];
        }
        ksort($out);
        foreach ($out as $package => $body) {
            $types = $body['types'] ?? [];
            ksort($types);
            $out[$package] = [
                'schema' => self::SCHEMA,
                'package' => $package,
                'types' => $types === [] ? new stdClass : $types,
                'platform' => $platform[$package] ?? new stdClass,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function typeEntry(string $fqcn): array
    {
        $ref = new ReflectionClass($fqcn);
        $c = $this->surface->classify($fqcn);
        $entry = [
            'kind' => match (true) {
                $ref->isEnum() => 'enum',
                $ref->isInterface() => 'interface',
                $ref->isTrait() => 'trait',
                default => 'class',
            },
            'layer' => $c['layer'] === 'none' ? 'unclassified' : $c['layer'],
        ];

        if ($c['layer'] === 'spi') {
            $entry['spiKind'] = $c['kind'];
        }

        if ($c['since'] !== null) {
            $entry['since'] = $c['since'];
        }
        $modifiers = array_values(array_filter([
            $ref->isFinal() && ! $ref->isEnum() ? 'final' : null,
            $ref->isAbstract() && ! $ref->isInterface() ? 'abstract' : null,
            ! $ref->isEnum() && $ref->isReadOnly() ? 'readonly' : null,
        ]));

        if ($modifiers !== []) {
            $entry['modifiers'] = $modifiers;
        }

        if (($parent = $ref->getParentClass()) !== false) {
            $entry['extends'] = $parent->getName();
        }
        $interfaces = array_values(array_filter($ref->getInterfaceNames(), static fn (string $i): bool => ! in_array($i, ['UnitEnum', 'BackedEnum'], true)));
        sort($interfaces);

        if ($interfaces !== []) {
            $entry['implements'] = $interfaces;
        }

        if ($ref->isEnum()) {
            $cases = [];
            foreach ((new ReflectionEnum($fqcn))->getCases() as $case) {
                $cases[$case->getName()] = $case instanceof ReflectionEnumBackedCase ? $case->getBackingValue() : null;
            }
            $entry['cases'] = $cases;
        }
        $extensible = ! $ref->isFinal() && ! $ref->isEnum();
        $constants = [];
        foreach ($ref->getReflectionConstants() as $const) {
            if ($const->getDeclaringClass()->getName() === $fqcn && ! $const->isEnumCase()
                && ($const->isPublic() || ($extensible && $const->isProtected()))) {
                $constants[$const->getName()] = ReflectionTypeCanonicalizer::defaultValue($const->getValue());
            }
        }
        ksort($constants);

        if ($constants !== []) {
            $entry['constants'] = $constants;
        }
        $properties = [];
        foreach ($ref->getProperties() as $p) {
            if ($p->getDeclaringClass()->getName() === $fqcn && ! $ref->isEnum() && ($p->isPublic() || ($extensible && $p->isProtected()))) {
                $properties[$p->getName()] = trim(($p->isProtected() ? 'protected ' : '').($p->isStatic() ? 'static ' : '')
                    .($p->isReadOnly() ? 'readonly ' : '').ReflectionTypeCanonicalizer::type($p->getType()));
            }
        }
        ksort($properties);

        if ($properties !== []) {
            $entry['properties'] = $properties;
        }
        $methods = [];
        foreach ($ref->getMethods() as $m) {
            if ($m->getDeclaringClass()->getName() === $fqcn && ($m->isPublic() || ($extensible && $m->isProtected()))
                && ! ($ref->isEnum() && in_array($m->getName(), ['cases', 'from', 'tryFrom'], true))) {
                $methods[$m->getName()] = self::signature($m);
            }
        }
        ksort($methods);

        if ($methods !== []) {
            $entry['methods'] = $methods;
        }

        return $entry;
    }

    public static function signature(ReflectionMethod $method): string
    {
        $params = [];
        $declaration = self::declaration($method);
        foreach ($method->getParameters() as $index => $param) {
            $piece = self::keepSelf($declaration?->params[$index]->type ?? null, ReflectionTypeCanonicalizer::type($param->getType()), $method).' ';
            $piece .= $param->isPassedByReference() ? '&' : '';
            $piece .= $param->isVariadic() ? '...' : '';
            $piece .= '$'.$param->getName();

            if ($param->isDefaultValueAvailable()) {
                $piece .= ' = '.($param->isDefaultValueConstant()
                    ? (string) $param->getDefaultValueConstantName()
                    : ReflectionTypeCanonicalizer::defaultValue($param->getDefaultValue()));
            }
            $params[] = trim($piece);
        }
        $return = self::returnType($method);
        $prefix = implode(' ', array_filter([
            $method->isProtected() ? 'protected' : null,
            $method->isStatic() ? 'static' : null,
            $method->isAbstract() && ! $method->getDeclaringClass()->isInterface() ? 'abstract' : null,
        ]));

        return trim($prefix.' '.$method->getName().'('.implode(', ', $params).')'.($return !== '' ? ': '.$return : ''));
    }

    private static function returnType(ReflectionMethod $method): string
    {
        $printed = ReflectionTypeCanonicalizer::type($method->getReturnType());
        $type = self::declaration($method)?->returnType;
        $nullable = $type instanceof Node\NullableType;
        $type = $nullable ? $type->type : $type;

        if ($type instanceof Node\Name && strtolower($type->toString()) === 'self') {
            return ($nullable ? '?' : '').'\\self';
        }

        return $printed;
    }

    /**
     * PHP 8.5 reflects `self` in final classes and interfaces as the class name. Recover the declaration so that `self`
     * and an explicit FQCN stay distinct, whatever the PHP version prints.
     */
    private static function keepSelf(?Node $declared, string $printed, ReflectionMethod $method): string
    {
        $declared = $declared instanceof Node\NullableType ? $declared->type : $declared;

        if ($declared instanceof Node\Name && strtolower($declared->toString()) === 'self'
            && ltrim($printed, '?') === '\\'.$method->getDeclaringClass()->getName()) {
            return (str_starts_with($printed, '?') ? '?' : '').'\\self';
        }

        return $printed;
    }

    /** The parsed declaration of a method, found by the file and the start line Reflection reports. */
    private static function declaration(ReflectionMethod $method): ?Node\Stmt\ClassMethod
    {
        $file = $method->getFileName();

        if (! is_string($file)) {
            return null;
        }

        static $methods = [];
        $methods[$file] ??= (new NodeFinder)->findInstanceOf(
            (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents($file)) ?? [],
            Node\Stmt\ClassMethod::class,
        );

        foreach ($methods[$file] as $declaration) {
            if ($declaration->getStartLine() === $method->getStartLine()) {
                return $declaration;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $manifest */
    public static function encode(array $manifest): string
    {
        return json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    /** The php-api.json of a unit, in the resource root the ownership catalogue declares for it. */
    public static function path(string $root, string $package): string
    {
        $resources = OwnersCatalogue::fromRoot($root)->directories('resources')[$package] ?? $root.'/packages/'.$package.'/resources';

        return $resources.'/contracts/php-api.json';
    }
}
