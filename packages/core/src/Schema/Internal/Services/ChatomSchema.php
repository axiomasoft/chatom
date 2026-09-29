<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Configuration\Internal\Settings\ExtraDataSettings;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;

/**
 * Static migration helper over IdStrategyResolver. Migrations call these helpers
 * instead of hardcoding column types, so "uuid7 vs ulid vs bigint" stays driven
 * by config('chatom.ids.default') (or a per-space override later). Mirrors the
 * DocVaultSchema pattern: conditional column shape without regeneration.
 */
final class ChatomSchema
{
    /**
     * Define the primary-key column using the configured id strategy.
     */
    public static function key(Blueprint $table, string $column = 'id'): void
    {
        self::strategy()->key(table: $table, column: $column);
    }

    /**
     * Define a foreign reference to another chatom entity (same key type).
     * Add the explicit cross-table FK afterwards in the migration.
     */
    public static function reference(Blueprint $table, string $column, bool $nullable = false): void
    {
        self::strategy()->reference(table: $table, column: $column, nullable: $nullable);
    }

    /**
     * Define an actor/member reference (Actor key) — no DB-level FK,
     * because the consuming application owns the users table.
     */
    public static function actor(Blueprint $table, string $column, bool $nullable = false): void
    {
        self::strategy()->actor(table: $table, column: $column, nullable: $nullable);
    }

    /**
     * Add the default-space discriminator column.
     */
    public static function space(Blueprint $table): void
    {
        $table->string(column: 'space')->default(value: 'default')->index();
    }

    /**
     * Add the optional extra_data jsonb escape-hatch when enabled in config.
     */
    public static function extraData(Blueprint $table): void
    {
        if (! Container::getInstance()->make(ExtraDataSettings::class)->enabled) {
            return;
        }

        $table->json(column: 'extra_data')->nullable();
    }

    private static function strategy(): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve();
    }
}
