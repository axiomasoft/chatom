<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use UnitEnum;

/**
 * Deterministic reflection-type strings for the public API snapshot (P02.4).
 * Built from structural reflection fields — never from Reflection*::__toString().
 */
final class ReflectionTypeCanonicalizer
{
    public static function type(?ReflectionType $type): string
    {
        if ($type === null) {
            return '';
        }

        if ($type instanceof ReflectionUnionType) {
            $parts = array_map(self::type(...), $type->getTypes());
            usort($parts, self::sortUnionParts(...));

            return implode('|', $parts);
        }

        if ($type instanceof ReflectionIntersectionType) {
            $parts = array_map(self::type(...), $type->getTypes());
            sort($parts);

            return implode('&', $parts);
        }

        /** @var ReflectionNamedType $type */
        $name = $type->getName();
        $lower = strtolower($name);

        if ($lower === 'null') {
            return 'null';
        }

        $prefix = ($type->allowsNull() && $lower !== 'mixed') ? '?' : '';
        $printed = ($type->isBuiltin() ? '' : '\\').$name;

        if ($prefix === '?' && str_contains($printed, '|')) {
            return rtrim($printed, '|').'|null';
        }

        return $prefix.$printed;
    }

    /**
     * @param  list<string>  $parts
     */
    private static function sortUnionParts(string $a, string $b): int
    {
        if ($a === 'null') {
            return 1;
        }

        if ($b === 'null') {
            return -1;
        }

        return strcmp($a, $b);
    }

    public static function defaultValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_string($value)) {
            return "'".$value."'";
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }

            $isList = array_is_list($value);

            if ($isList) {
                return '['.implode(', ', array_map(self::defaultValue(...), $value)).']';
            }

            $pairs = [];
            ksort($value);
            foreach ($value as $key => $item) {
                $pairs[] = self::defaultValue($key).' => '.self::defaultValue($item);
            }

            return '['.implode(', ', $pairs).']';
        }

        if (is_object($value) && enum_exists($value::class)) {
            /** @var UnitEnum $value */
            return '\\'.$value::class.'::'.$value->name;
        }

        throw new RuntimeException('Non-literal default in public API snapshot: '.get_debug_type($value));
    }
}
