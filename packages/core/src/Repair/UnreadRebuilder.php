<?php

declare(strict_types=1);

namespace Chatom\Repair;

use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Contracts\Repair\ProjectionRebuilder;
use Chatom\Data\Repair\RepairManifest;
use Chatom\Data\Repair\RepairScope;
use Chatom\Enums\Repair\RepairOutcome;
use Chatom\Enums\Telemetry\ProjectionCode;
use Chatom\Exceptions\RepairRefusedException;
use Chatom\Panels\Panel;
use Chatom\Support\PanelTransaction;

/**
 * PRJ-UNREAD: recompute unread_count from positions + mark. Never moves the mark.
 */
final readonly class UnreadRebuilder implements ProjectionRebuilder
{
    public function __construct(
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

    public function inspect(Panel $panel, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $connection = PanelTransaction::connection($panel);
        $members = $panel->table('members');
        $drifted = 0;

        foreach ($ids as $channelId) {
            $rows = $connection->table($members)
                ->where('channel_id', $channelId)
                ->whereNull('left_at')
                ->get(['id', 'user_id', 'unread_count', 'last_read_position']);

            foreach ($rows as $row) {
                $expected = $this->messages->countUnread(
                    channelId: $channelId,
                    readerId: (string) $row->user_id,
                    afterPosition: $row->last_read_position === null ? null : (int) $row->last_read_position,
                    panel: $panel->getId(),
                );

                if ((int) $row->unread_count !== $expected) {
                    $drifted++;
                }
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::Unread,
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
        $members = $panel->table('members');
        $exists = $connection->table($panel->table('channels'))->where('id', $id)->exists();

        if (! $exists) {
            throw new RepairRefusedException('unknown_id');
        }

        $rows = $connection->table($members)
            ->where('channel_id', $id)
            ->whereNull('left_at')
            ->lockForUpdate()
            ->get(['id', 'user_id', 'last_read_position']);

        foreach ($rows as $row) {
            $mark = $row->last_read_position;
            $expected = $this->messages->countUnread(
                channelId: $id,
                readerId: (string) $row->user_id,
                afterPosition: $mark === null ? null : (int) $mark,
                panel: $panel->getId(),
            );

            $connection->table($members)->where('id', $row->id)->update([
                'unread_count' => $expected,
            ]);
        }
    }
}
