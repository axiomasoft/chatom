<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Closure;

/**
 * The runner's view of the space transaction (implemented by the SpaceTransactions service).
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

    /** Runs after the outermost commit on the connection (at once when no transaction is open). */
    public function afterCommitOnConnection(string $connection, Closure $callback): void;

    public function level(string $connection): int;
}
