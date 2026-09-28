<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Http\Resources;

use Chatom\Reactions\Models\Reaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a single reaction row. Read-only transformation of an
 * already-loaded Reaction.
 *
 * @mixin Reaction
 */
class ReactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'message_id' => (string) $this->getAttribute('message_id'),
            'user_id' => (string) $this->getAttribute('user_id'),
            'emoji' => $this->emoji,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
