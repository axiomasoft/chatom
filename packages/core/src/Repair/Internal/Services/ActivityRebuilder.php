<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Enums\PositionSource;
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
 * PRJ-ACTIVITY: last_message_id/at from the greatest remaining commit position.
 */
final readonly class ActivityRebuilder implements ProjectionRebuilder
{
    public function __construct(private SpaceTransactions $transactions) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::Activity;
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
        $channels = $space->table('channels');
        $drifted = 0;

        foreach ($ids as $id) {
            $row = $connection->table($channels)->where('id', $id)->first();
            $latest = $this->latest($space, $id);
            $expectedId = ($latest === null ? null : (get_object_vars($latest)['id'] ?? null));
            $stored = $row === null ? null : $row->last_message_id;

            if (Values::string($stored) !== Values::string($expectedId)) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::Activity,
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
        $channels = $space->table('channels');
        $locked = $connection->table($channels)->where('id', $id)->lockForUpdate()->first();

        if ($locked === null) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $latest = $this->latest($space, $id);

        $connection->table($channels)->where('id', $id)->update([
            'last_message_id' => ($latest === null ? null : (get_object_vars($latest)['id'] ?? null)),
            'last_message_at' => ($latest === null ? null : (get_object_vars($latest)['created_at'] ?? null)),
        ]);
    }

    private function latest(Space $space, string $channelId): ?object
    {
        $messages = $space->table('messages');
        $query = $this->transactions->connection($space->spaceId())
            ->table($messages)
            ->where('channel_id', $channelId)
            ->where('position_source', PositionSource::Commit->value)
            ->whereNotIn('status', [MessageStatus::Pending->value, MessageStatus::Hidden->value])
            ->orderByDesc('position')
            ->orderByDesc('id');

        $schema = $this->transactions->schema($space->spaceId());

        if ($schema->hasColumn($messages, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->first(['id', 'created_at']);
    }
}
