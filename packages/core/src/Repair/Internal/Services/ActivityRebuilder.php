<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\PositionSource;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;
use Chatom\Telemetry\Enums\ProjectionCode;

/**
 * PRJ-ACTIVITY: last_message_id/at from the greatest remaining commit position.
 */
final readonly class ActivityRebuilder implements ProjectionRebuilder
{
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

    public function inspect(Panel $panel, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $connection = PanelTransaction::connection($panel);
        $channels = $panel->table('channels');
        $drifted = 0;

        foreach ($ids as $id) {
            $row = $connection->table($channels)->where('id', $id)->first();
            $latest = $this->latest($panel, $id);
            $expectedId = $latest?->id;
            $stored = $row === null ? null : $row->last_message_id;

            if ((string) $stored !== (string) $expectedId) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::Activity,
            panelId: $panel->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Panel $panel, string $id): void
    {
        $connection = PanelTransaction::connection($panel);
        $channels = $panel->table('channels');
        $locked = $connection->table($channels)->where('id', $id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new RepairRefusedException('unknown_id');
        }

        $latest = $this->latest($panel, $id);

        $connection->table($channels)->where('id', $id)->update([
            'last_message_id' => $latest?->id,
            'last_message_at' => $latest?->created_at,
        ]);
    }

    private function latest(Panel $panel, string $channelId): ?object
    {
        $messages = $panel->table('messages');
        $query = PanelTransaction::connection($panel)
            ->table($messages)
            ->where('channel_id', $channelId)
            ->where('position_source', PositionSource::Commit->value)
            ->whereNotIn('status', [MessageStatus::Pending->value, MessageStatus::Hidden->value])
            ->orderByDesc('position')
            ->orderByDesc('id');

        $schema = PanelTransaction::schema($panel);

        if ($schema->hasColumn($messages, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->first(['id', 'created_at']);
    }
}
