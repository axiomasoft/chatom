<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Enums\ProjectionCode;

/**
 * PRJ-THREAD-ROOT: messages.thread_root_id of a reply, derived from its parent chain (the top-level ancestor, through
 * soft-deleted ones). Replies stored before roots were written carry none. Only rows with a parent are part of the
 * projection: a top-level row is never written. A chain that cannot be derived (purged or foreign-channel ancestor,
 * cycle, past the walk budget without a stored root to continue from) is listed under `unresolved` by the dry run and
 * refused by apply; see MessageRepository::threadRootOf().
 */
final readonly class ThreadRootRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private SpaceTransactions $transactions,
        private MessageRepository $messages,
    ) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::ThreadRoot;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $drifted = 0;
        $unresolved = [];

        foreach ($ids as $id) {
            $reply = $this->messages->findWithTrashed(id: $id, space: $space->getId());

            if (! $reply instanceof Message || $reply->parent_id === null) {
                continue;
            }

            $expected = $this->messages->threadRootOf(reply: $reply, space: $space->getId());

            if ($expected === null) {
                $unresolved[] = $id;
            } elseif ($this->stored($reply->thread_root_id) !== $expected) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::ThreadRoot,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
            reason: $unresolved === [] ? null : 'thread_unresolved',
            extra: $unresolved === [] ? [] : ['unresolved' => $unresolved],
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        $reply = $this->messages->findWithTrashed(id: $id, space: $space->getId());

        if (! $reply instanceof Message) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $connection = $this->transactions->connection($space->spaceId());
        $messages = $space->table('messages');
        $locked = $connection->table($messages)->where('id', $id)->lockForUpdate()->first(['parent_id', 'thread_root_id']);

        if ($locked === null) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        if ($locked->parent_id === null) {
            return;
        }

        $root = $this->messages->threadRootOf(reply: $reply, space: $space->getId())
            ?? throw RepairRefusedException::forMessage('thread_unresolved');

        if ($this->stored($locked->thread_root_id) !== $root) {
            $connection->table($messages)->where('id', $id)->update(['thread_root_id' => $root]);
        }
    }

    private function stored(mixed $root): ?string
    {
        return $root === null ? null : Values::string($root);
    }
}
