<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Actions;

use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Messages\Enums\PositionSource;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;

/**
 * Assigns deterministic positions to legacy rows under the channel lock (D20).
 */
final readonly class BackfillMessagePositions
{
    public function __construct(
        private ChannelRepository $channels,
    ) {}

    public function execute(Panel $panel): void
    {
        PanelTransaction::run($panel, function () use ($panel): void {
            $connection = PanelTransaction::connection($panel);
            $channelsTable = $panel->table('channels');
            $messagesTable = $panel->table('messages');

            $channelIds = $connection->table($channelsTable)->orderBy('id')->pluck('id');

            foreach ($channelIds as $channelId) {
                $channel = $this->channels->lockChannelForSend(
                    channelId: (string) $channelId,
                    panel: $panel->getId(),
                );

                $rows = $connection->table($messagesTable)
                    ->where('channel_id', $channelId)
                    ->whereNull('position')
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get(['id']);

                if ($rows->isEmpty()) {
                    continue;
                }

                $position = (int) $channel->getAttribute('next_message_position');
                $max = $position;

                foreach ($rows as $row) {
                    $position++;
                    $connection->table($messagesTable)
                        ->where('id', $row->id)
                        ->update([
                            'position' => $position,
                            'position_source' => PositionSource::Backfill->value,
                            'updated_at' => now(),
                        ]);
                    $max = $position;
                }

                $channel->forceFill(['next_message_position' => $max])->save();
            }
        });
    }
}
