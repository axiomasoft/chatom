<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal;

use Chatom\Schema\Contracts\IdStrategy;
use Illuminate\Database\Schema\Blueprint;

/**
 * Classic auto-incrementing bigint keys. foreignId() carries the matching
 * unsigned-bigint type for references and actors; no model concern is needed.
 */
final class AutoIncrementIds implements IdStrategy
{
    public function key(Blueprint $table, string $column = 'id'): void
    {
        $table->id(column: $column);
    }

    public function reference(Blueprint $table, string $column, bool $nullable = false): void
    {
        $table->foreignId(column: $column)->nullable(value: $nullable);
    }

    public function actor(Blueprint $table, string $column, bool $nullable = false): void
    {
        $table->foreignId(column: $column)->nullable(value: $nullable);
    }

    public function cast(): string
    {
        return 'integer';
    }

    public function modelConcern(): ?string
    {
        return null;
    }
}
