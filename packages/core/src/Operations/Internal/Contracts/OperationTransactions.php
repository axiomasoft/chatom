<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Contracts;

use Closure;

/**
 * Connection-scoped transaction port. The argument is already a resolved connection name.
 */
interface OperationTransactions
{
    /**
     * @template R
     *
     * @param  Closure(): R  $work
     * @return R
     */
    public function transaction(string $connection, Closure $work): mixed;

    public function afterCommitOnConnection(string $connection, Closure $callback): void;

    public function level(string $connection): int;

    /** Roll back leaked levels without touching the caller's existing transaction. */
    public function rollBackTo(string $connection, int $level): void;
}
