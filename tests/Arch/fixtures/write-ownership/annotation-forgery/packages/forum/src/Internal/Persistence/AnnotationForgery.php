<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Database\ConnectionInterface;

/** Source probe: an annotation is never an authorization by itself. Never executed. */
final class AnnotationForgery
{
    public function __construct(private readonly ConnectionInterface $connection) {}

    /** @chatom-write-owner forum */
    public function unregistered(string $table): void
    {
        $this->connection->table($table)->insert(['id' => 1]);
    }

    /** @chatom-write-owner forum */
    public function annotatedButForeign(): void
    {
        $this->connection->table('chatom_messages')->insert(['id' => 1]);
    }
}
