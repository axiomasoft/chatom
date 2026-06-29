<?php

declare(strict_types=1);

namespace Chatom\Support;

/**
 * Typed accessors over the chatom config tree. Models and (later) services read
 * config through these helpers instead of scattering raw config() string keys —
 * one place owns the key names, return types are explicit, and swapping a model
 * or table name stays a config concern (D3/D12). Extended in later units.
 */
final class Config
{
    /**
     * Resolve a default-panel table name by its config key.
     */
    public static function table(string $key): string
    {
        return config("chatom.table_names.{$key}");
    }

    /**
     * Resolve the model FQCN bound to a config key (swappable per D3).
     *
     * @return class-string
     */
    public static function model(string $key): string
    {
        return config("chatom.models.{$key}");
    }

    /**
     * The configured default primary-key strategy key (uuid7|ulid|bigint).
     */
    public static function idStrategy(): string
    {
        return config('chatom.ids.default');
    }

    /**
     * Whether the extra_data jsonb escape hatch is enabled.
     */
    public static function extraDataEnabled(): bool
    {
        return config('chatom.extra_data.enabled');
    }
}
