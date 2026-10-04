<?php

declare(strict_types=1);

namespace Chatom\Tests\Golden\Support;

use Chatom\Tests\Fixtures\Contracts\WireNormalizer;

final class GoldenNormalizer
{
    public static function normalize(mixed $payload, array $renameMap = [], array $unorderedPaths = []): mixed
    {
        $ids = [];

        // Wire fixture rules apply to wire envelopes; REST null fields remain observable.
        if (is_array($payload) && isset($payload['specversion'], $payload['type'], $payload['id'])) {
            $payload = WireNormalizer::normalize($payload);
        }
        $visit = function (mixed $value, string $key = '', string $path = '') use (&$visit, &$ids, $unorderedPaths): mixed {
            $id = function (string $value) use (&$ids): string {
                return $ids[$value] ??= '<id:'.(count($ids) + 1).'>';
            };

            if (is_array($value)) {
                foreach ($unorderedPaths as $rule) {
                    if ($path === $rule['path'] && array_is_list($value)) {
                        usort($value, fn (array $left, array $right): int => strcmp(json_encode(data_get($left, $rule['key']), JSON_THROW_ON_ERROR), json_encode(data_get($right, $rule['key']), JSON_THROW_ON_ERROR)));
                    }
                }

                if (! array_is_list($value)) {
                    ksort($value);
                }
                foreach ($value as $name => $child) {
                    $value[$name] = $visit($child, (string) $name, $path === '' ? (string) $name : $path.'.'.$name);
                }

                return $value;
            }

            if (is_int($value) && $value >= 1_000_000_000_000 && preg_match('/(?:_at|At|time|ts)$/', $key)) {
                return '<ts>';
            }

            if ((is_string($value) || is_int($value)) && preg_match('/^(?:id|.*_id|.*Id)$/', $key) && preg_match('/^\d+$/', (string) $value)) {
                return $id((string) $value);
            }

            if (! is_string($value)) {
                return $value;
            }

            if (preg_match('/^(?:signature|token|secret|etag|cursor|next_cursor|prev_cursor)$/i', $key) || preg_match('/^[a-f0-9]{40,}$/i', $value)) {
                return '<secret>';
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $value)) {
                return '<ts>';
            }

            return preg_replace_callback('/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}|\b[0-9A-HJKMNP-TV-Z]{26}\b/i', fn ($match) => $id($match[0]), $value);
        };

        return $visit($payload);
    }

    public static function json(mixed $payload, array $unorderedPaths = []): string
    {
        return json_encode(self::normalize($payload, unorderedPaths: $unorderedPaths), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }
}
