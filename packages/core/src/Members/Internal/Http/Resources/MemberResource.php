<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Http\Resources;

use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Chatom\Members\Models\ChannelMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a channel membership: role, read cursor and the denormalised
 * unread counter. Read-only transformation of an already-loaded ChannelMember.
 *
 * @mixin ChannelMember
 */
final class MemberResource extends JsonResource
{
    use FormatsTimestamps;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'channel_id' => (string) $this->getAttribute('channel_id'),
            'user_id' => (string) $this->getAttribute('user_id'),
            'role' => $this->channel_role->value,
            'unread_count' => (int) $this->unread_count,
            'notifications' => (bool) $this->notifications,
            'joined_at' => $this->joined_at->toIso8601String(),
            'left_at' => $this->left_at?->toIso8601String(),
            'muted_until' => $this->muted_until?->toIso8601String(),
            'last_read_at' => $this->last_read_at?->toIso8601String(),
            'last_read_message_id' => $this->stringId('last_read_message_id'),
        ];
    }
}
