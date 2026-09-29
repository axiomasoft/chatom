<?php

declare(strict_types=1);

namespace Chatom\Schema\Contracts;

use Chatom\Attributes\Spi;
use Illuminate\Database\Schema\Blueprint;

/**
 * Per-space primary-key strategy. Drives column types in generated migrations
 * and the matching model concern, so "uuid7 vs ulid vs bigint" is decided per
 * space at generation time rather than globally. Implementations land in the
 * Schema namespace in a later unit.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface IdStrategy
{
    /**
     * Define the primary-key column on the table.
     */
    public function key(Blueprint $table, string $column = 'id'): void;

    /**
     * Define a foreign reference to another chatom entity (same key type).
     */
    public function reference(Blueprint $table, string $column, bool $nullable = false): void;

    /**
     * Define a reference to an actor/member (Actor key).
     */
    public function actor(Blueprint $table, string $column, bool $nullable = false): void;

    /**
     * Eloquent cast for the key type.
     */
    public function cast(): string;

    /**
     * Model concern (trait FQCN) applying this key type, or null for bigint.
     *
     * @return class-string|null
     */
    public function modelConcern(): ?string;
}
