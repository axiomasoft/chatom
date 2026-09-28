<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Resources;

use Chatom\Channels\Models\Channel;
use Chatom\Http\Internal\Resources\Concerns\CollectsCursorPages;
use Chatom\Http\Internal\Resources\Concerns\SendsRevisionTag;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a channel. Read-only transformation of an already-loaded
 * Channel — no queries, no authorization here (the controller authorizes).
 *
 * @mixin Channel
 */
final class ChannelResource extends JsonResource
{
    use CollectsCursorPages;
    use FormatsTimestamps;
    use SendsRevisionTag;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'type' => $this->type,
            'name' => $this->name,
            'title' => $this->title,
            'frozen' => (bool) $this->frozen,
            'revision' => (int) $this->revision,
            'member_count' => (int) $this->member_count,
            'settings' => $this->settings,
            'extra_data' => $this->getAttribute('extra_data'),
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'archived_at' => $this->archived_at?->toIso8601String(),
            'locked_at' => $this->locked_at?->toIso8601String(),
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
        ];
    }
}
