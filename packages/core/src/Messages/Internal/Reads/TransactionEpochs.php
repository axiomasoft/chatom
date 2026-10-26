<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use LogicException;
use PDO;
use WeakMap;

/**
 * Connection object + outer generation + monotonic savepoint frame, never transaction depth alone.
 *
 * @phpstan-type Epoch array{generation: int, frames: array<int, int>}
 * @phpstan-type Authority array{connection: Connection, pdo: PDO, space: SpaceId, generation: int, level: positive-int, frame: int, snapshots: list<ChannelSnapshot>}
 */
final class TransactionEpochs
{
    /** @var WeakMap<Connection, Epoch> */
    private WeakMap $connections;

    /** @var WeakMap<MessageReadLockScope, Authority> */
    private WeakMap $scopes;

    private int $sequence = 0;

    public function __construct(Dispatcher $events)
    {
        $this->connections = new WeakMap;
        $this->scopes = new WeakMap;
        $events->listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            $connection = $event->connection;
            $state = $this->state($connection);
            $level = $connection->transactionLevel();

            if ($level === 1) {
                $state['generation'] = ++$this->sequence;
                $state['frames'] = [];
            }
            $state['frames'][$level] = ++$this->sequence;
            $this->connections[$connection] = $state;
        });
        foreach ([TransactionCommitted::class, TransactionRolledBack::class] as $eventClass) {
            $events->listen($eventClass, function (TransactionCommitted|TransactionRolledBack $event): void {
                $connection = $event->connection;
                $state = $this->state($connection);
                $level = $connection->transactionLevel();
                $state['frames'] = array_filter($state['frames'], static fn (int $depth): bool => $depth <= $level, ARRAY_FILTER_USE_KEY);

                if ($level === 0) {
                    $state['generation'] = ++$this->sequence;
                }
                $this->connections[$connection] = $state;
            });
        }
    }

    /** @return Epoch */
    private function state(Connection $connection): array
    {
        if (! isset($this->connections[$connection])) {
            $frames = [];
            for ($level = 1; $level <= $connection->transactionLevel(); $level++) {
                $frames[$level] = ++$this->sequence;
            }
            $this->connections[$connection] = ['generation' => ++$this->sequence, 'frames' => $frames];
        }

        return $this->connections[$connection];
    }

    /** @param list<ChannelSnapshot> $snapshots */
    public function issue(Connection $connection, SpaceId $space, array $snapshots): MessageReadLockScope
    {
        $level = $connection->transactionLevel();

        if ($level < 1 || ! $connection->getPdo()->inTransaction()) {
            throw new LogicException('A read scope requires an existing transaction.');
        }
        $state = $this->state($connection);
        $frame = $state['frames'][$level] ?? throw new LogicException('Missing active transaction frame.');
        $create = Closure::bind(static fn (): MessageReadLockScope => new MessageReadLockScope, null, MessageReadLockScope::class);
        $scope = $create();
        $this->scopes[$scope] = [
            'connection' => $connection, 'pdo' => $connection->getPdo(), 'space' => $space,
            'generation' => $state['generation'], 'level' => $level, 'frame' => $frame,
            'snapshots' => $snapshots,
        ];

        return $scope;
    }

    /** @return Authority */
    public function validate(MessageReadLockScope $scope): array
    {
        $authority = $this->scopes[$scope] ?? throw new LogicException('Unknown read lock scope.');
        $connection = $authority['connection'];
        $state = $this->state($connection);

        if (! $connection->getPdo()->inTransaction() || $connection->transactionLevel() < $authority['level']
            || $state['generation'] !== $authority['generation']
            || ($state['frames'][$authority['level']] ?? null) !== $authority['frame']
            || $connection->getPdo() !== $authority['pdo']) {
            unset($this->scopes[$scope]);

            throw new LogicException('Stale read lock scope: its transaction/frame has ended.');
        }

        return $authority;
    }
}
