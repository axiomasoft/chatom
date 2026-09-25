<?php

declare(strict_types=1);

namespace Chatom\Http\Resources;

use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Chatom\Models\Pins\Pin;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a single pin row. Read-only transformation of an already-loaded
 * Pin. The pinned message is included as a nested MessageResource only when it has
 * been eager-loaded (list reads), so a bare pin write response stays cheap.
 *
 * @mixin Pin
 */
final class PinResource extends JsonResource
{
    use CollectsCursorPages;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'channel_id' => (string) $this->getAttribute('channel_id'),
            'message_id' => (string) $this->getAttribute('message_id'),
            'message' => MessageResource::make($this->whenLoaded('message')),
            'pinned_by' => (string) $this->getAttribute('pinned_by'),
            'pinned_at' => $this->pinned_at->toIso8601String(),
        ];
    }
}
