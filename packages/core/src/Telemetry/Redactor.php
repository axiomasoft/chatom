<?php

declare(strict_types=1);

namespace Chatom\Telemetry;

/**
 * Strips bodies, secrets, tokens, URLs, fingerprints, and private viewer
 * projections from nested log/trace/exception context.
 */
final class Redactor
{
    /**
     * @var list<string>
     */
    private const array DENY_KEYS = [
        'body',
        'content',
        'document',
        'token',
        'secret',
        'password',
        'authorization',
        'viewer',
        'url',
        'fingerprint',
        'client_key',
        'client_message_id',
        'signing_secret',
        'previous_signing_secret',
        'payload',
        'note',
        'exception_message',
        'message_body',
        'userinfo',
    ];

    private const string PLACEHOLDER = '[redacted]';

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function fields(array $fields): array
    {
        return self::walk($fields);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function walk(array $value): array
    {
        $out = [];

        foreach ($value as $key => $item) {
            $name = is_string($key) ? strtolower($key) : (string) $key;

            if (self::denied($name)) {
                $out[$key] = self::PLACEHOLDER;

                continue;
            }

            if (is_array($item)) {
                $out[$key] = self::walk($item);

                continue;
            }

            if (is_string($item) && self::looksSecret($item)) {
                $out[$key] = self::PLACEHOLDER;

                continue;
            }

            $out[$key] = $item;
        }

        return $out;
    }

    private static function denied(string $key): bool
    {
        if (in_array($key, self::DENY_KEYS, true)) {
            return true;
        }

        foreach (['secret', 'token', 'password', 'authorization'] as $needle) {
            if (str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function looksSecret(string $value): bool
    {
        return str_starts_with($value, 'Bearer ')
            || str_starts_with($value, 'sk_')
            || str_contains($value, '://') && str_contains($value, '@');
    }
}
