<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Internal\Contracts\MessageRepository;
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
 * PRJ-UNREAD: recompute unread_count from positions + mark. Never moves the mark.
 */
final readonly class UnreadRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private SpaceTransactions $transactions,
        private MessageRepository $messages,
    ) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::Unread;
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
        $connection = $this->transactions->connection($space->spaceId());
        $members = $space->table('members');
        $drifted = 0;

        foreach ($ids as $channelId) {
            $rows = $connection->table($members)
                ->where('channel_id', $channelId)
                ->whereNull('left_at')
                ->get(['id', 'user_type', 'user_id', 'unread_count', 'last_read_position']);

            foreach ($rows as $row) {
                $expected = $this->messages->countUnread(
                    channelId: $channelId,
                    readerId: ActorRef::of(Values::string($row->user_type), Values::string($row->user_id)),
                    afterPosition: $row->last_read_position === null ? null : Values::integer($row->last_read_position),
                    space: $space->getId(),
                );

                if (Values::integer($row->unread_count) !== $expected) {
                    $drifted++;
                }
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::Unread,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        $connection = $this->transactions->connection($space->spaceId());
        $members = $space->table('members');
        $exists = $connection->table($space->table('channels'))->where('id', $id)->exists();

        if (! $exists) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $rows = $connection->table($members)
            ->where('channel_id', $id)
            ->whereNull('left_at')
            ->lockForUpdate()
            ->get(['id', 'user_type', 'user_id', 'last_read_position']);

        foreach ($rows as $row) {
            $mark = $row->last_read_position;
            $expected = $this->messages->countUnread(
                channelId: $id,
                readerId: ActorRef::of(Values::string($row->user_type), Values::string($row->user_id)),
                afterPosition: $mark === null ? null : Values::integer($mark),
                space: $space->getId(),
            );

            $connection->table($members)->where('id', $row->id)->update([
                'unread_count' => $expected,
            ]);
        }
    }
}
