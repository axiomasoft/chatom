<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Http\Resources;

use Chatom\Http\Internal\Resources\Concerns\CollectsCursorPages;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Http\Resources\MessageResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a single mention row (mentions-inbox). Read-only transformation
 * of an already-loaded Mention. The mentioning message is included as a nested
 * MessageResource only when it has been eager-loaded (the inbox list does so), so
 * the consumer gets the context without an extra round-trip. Internal columns
 * beyond id/message_id/created_at are not leaked.
 *
 * @mixin Mention
 */
final class MentionResource extends JsonResource
{
    use CollectsCursorPages;
    use FormatsTimestamps;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'message_id' => (string) $this->getAttribute('message_id'),
            'message' => MessageResource::make($this->whenLoaded('message')),
            'created_at' => $this->isoAttribute('created_at'),
        ];
    }
}
