<?php

declare(strict_types=1);

namespace Chatom\Repositories\Recovery;

use Chatom\Contracts\Recovery\RecoveryReader;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Pins\Pin;
use Chatom\Models\Reactions\Reaction;
use Chatom\Support\Config;

/**
 * Authoritative current projection for one channel. Soft-deleted messages stay
 * as tombstones without body. Hidden moderation rows omit content. The history
 * continuation is the oldest included position, not a read mark or checkpoint.
 */
final class EloquentRecoveryReader implements RecoveryReader
{
    public function read(string $panelId, string $channelId, string $actorId, int $messageLimit): array
    {
        $empty = $this->emptyRead($panelId);

        if ($panelId !== 'default') {
            return $empty;
        }

        /** @var Channel|null $channel */
        $channel = Channel::query()->withTrashed()->find($channelId);

        if ($channel === null || $channel->trashed()) {
            return $empty;
        }

        $members = ChannelMember::query()->where('channel_id', $channelId)->get();
        $actor = $members->first(
            fn (ChannelMember $member): bool => (string) $member->getAttribute('user_id') === $actorId && $member->left_at === null,
        );

        $limit = max(1, min($messageLimit, (int) Config::paginationMax()));
        $messages = Message::query()
            ->withTrashed()
            ->where('channel_id', $channelId)
            ->orderByDesc('position')
            ->limit($limit + 1)
            ->get();

        $continuation = null;

        if ($messages->count() > $limit) {
            $oldest = $messages->pop();
            $continuation = $oldest !== null ? (string) $oldest->position : null;
        }

        $visibleIds = [];
        $projectedMessages = [];
        $high = 0;

        foreach ($messages as $message) {
            $high = max($high, (int) $message->position);
            $row = $this->messageRow($message);
            $projectedMessages[] = $row;

            if ($row['visible'] === true) {
                $visibleIds[] = (string) $message->getKey();
            }
        }

        $reactions = $visibleIds === []
            ? []
            : Reaction::query()->whereIn('message_id', $visibleIds)->get()->map(
                fn (Reaction $reaction): array => [
                    'id' => (string) $reaction->getKey(),
                    'message_id' => (string) $reaction->getAttribute('message_id'),
                    'user_id' => (string) $reaction->getAttribute('user_id'),
                    'emoji' => (string) $reaction->emoji,
                ],
            )->values()->all();

        $pins = Pin::query()->where('channel_id', $channelId)->get()->map(
            fn (Pin $pin): array => [
                'id' => (string) $pin->getKey(),
                'message_id' => (string) $pin->getAttribute('message_id'),
            ],
        )->values()->all();

        $extensions = [];

        foreach ($projectedMessages as $row) {
            if ($row['visible'] !== true || ! is_array($row['content'])) {
                continue;
            }

            $extensions[] = [
                'message_id' => $row['id'],
                'revision' => $row['revision'],
                'content' => $row['content'],
            ];
        }

        $active = [];
        $removed = [];

        foreach ($members as $member) {
            if ($member->left_at !== null) {
                $removed[] = (string) $member->getAttribute('user_id');

                continue;
            }

            $role = $member->getAttribute('channel_role');

            $active[] = [
                'user_id' => (string) $member->getAttribute('user_id'),
                'role' => $role instanceof MemberRole ? $role->value : (string) $role,
                'revision' => (int) $member->revision,
            ];
        }

        return [
            'found' => true,
            'panel_id' => 'default',
            'active_member' => $actor !== null,
            'channel' => [
                'id' => (string) $channel->getKey(),
                'type' => (string) $channel->type,
                'name' => $channel->name,
                'revision' => (int) $channel->revision,
                'archived_at' => $channel->archived_at?->toIso8601String(),
            ],
            'members' => $active,
            'removed_member_ids' => $removed,
            'messages' => $projectedMessages,
            'history_continuation' => $continuation,
            'reactions' => $reactions,
            'pins' => $pins,
            'extensions' => $extensions,
            'viewer_read_position' => $actor !== null ? ($actor->last_read_position !== null ? (int) $actor->last_read_position : null) : null,
            'high_position' => $high,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function messageRow(Message $message): array
    {
        $deleted = $message->trashed();
        $rawStatus = $message->getAttribute('status');
        $status = $rawStatus instanceof MessageStatus ? $rawStatus : MessageStatus::tryFrom((string) $rawStatus);
        $hidden = $status instanceof MessageStatus && $status->isHiddenFromStream();
        $visible = ! $deleted && ! $hidden;

        return [
            'id' => (string) $message->getKey(),
            'position' => (int) $message->position,
            'revision' => (int) $message->revision,
            'visible' => $visible,
            'deleted' => $deleted,
            'body' => $visible ? $message->body : null,
            'content' => $visible ? $message->content : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyRead(string $panelId): array
    {
        return [
            'found' => false,
            'panel_id' => $panelId,
            'active_member' => false,
            'channel' => null,
            'members' => [],
            'removed_member_ids' => [],
            'messages' => [],
            'history_continuation' => null,
            'reactions' => [],
            'pins' => [],
            'extensions' => [],
            'viewer_read_position' => null,
            'high_position' => 0,
        ];
    }
}
