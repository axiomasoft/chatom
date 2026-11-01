<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

final class BridgeKeys
{
    /** @param array<array-key, mixed> $value */
    public static function hash(array $value): string
    {
        return hash('sha256', self::encode($value));
    }

    /** @param array<array-key, mixed> $value */
    public static function encode(array $value): string
    {
        return json_encode(self::canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{kind: string, id?: string} */
    public static function tenant(?string $tenant): array
    {
        return $tenant === null ? ['kind' => 'central'] : ['kind' => 'tenant', 'id' => $tenant];
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
