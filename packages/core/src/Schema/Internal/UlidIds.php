<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal;

use Chatom\Schema\Contracts\IdStrategy;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Schema\Blueprint;

/**
 * Lexicographically sortable ULID keys (26-char Crockford base32).
 */
final class UlidIds implements IdStrategy
{
    public function key(Blueprint $table, string $column = 'id'): void
    {
        $table->ulid(column: $column)->primary();
    }

    public function reference(Blueprint $table, string $column, bool $nullable = false): void
    {
        $table->ulid(column: $column)->nullable(value: $nullable)->index();
    }

    public function actor(Blueprint $table, string $column, bool $nullable = false): void
    {
        $table->ulid(column: $column)->nullable(value: $nullable);
    }

    public function cast(): string
    {
        return 'string';
    }

    /**
     * @return class-string
     */
    public function modelConcern(): string
    {
        return HasUlids::class;
    }
}
