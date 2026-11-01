<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

use Chatom\Documents\Exceptions\NodePayloadException;

final class Shape
{
    /**
     * @param array<string, mixed> $data
     * @param list<string> $keys */
    public static function keys(array $data, array $keys): void
    {
        $actual = array_keys($data);
        sort($actual);
        sort($keys);

        if ($actual !== $keys) {
            throw new NodePayloadException('closed_shape');
        }
    }

    /** @return array<string, mixed> */
    public static function record(mixed $value): array
    {
        if (! is_array($value)) {
            throw new NodePayloadException('closed_shape');
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new NodePayloadException('closed_shape');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /** @param array<string, mixed> $attrs
     * @return array{ext: string, instanceId: string, version: int, fallbackText: string, data: array<string, mixed>, disclosure: string}
     */
    public static function atom(array $attrs): array
    {
        self::keys($attrs, ['ext', 'version', 'instanceId', 'data', 'fallbackText', 'disclosure']);

        if (! is_int($attrs['version']) || ! is_string($attrs['fallbackText']) || ! is_string($attrs['disclosure'])) {
            throw new NodePayloadException('invalid_node');
        }

        return ['ext' => self::id($attrs['ext']), 'instanceId' => self::id($attrs['instanceId']), 'version' => $attrs['version'],
            'fallbackText' => $attrs['fallbackText'], 'data' => self::record($attrs['data']), 'disclosure' => $attrs['disclosure']];
    }

    /** @param array<string, mixed> $attrs
     * @return array{ext: string, instanceId: string, version: int, fallbackText: string, data: array<string, mixed>}
     */
    public static function publicAtom(array $attrs, string $fallback, bool $upgrade = false): array
    {
        $version = is_int($attrs['version'] ?? null) ? $attrs['version'] : 1;

        return ['ext' => self::id($attrs['ext'] ?? null), 'instanceId' => self::id($attrs['instanceId'] ?? null),
            'version' => $upgrade && $version === 1 ? 2 : $version, 'fallbackText' => $fallback, 'data' => []];
    }

    public static function id(mixed $id): string
    {
        if (! is_string($id) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $id) !== 1) {
            throw new NodePayloadException('invalid_reference');
        }

        return $id;
    }
}
