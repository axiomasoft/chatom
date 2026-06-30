<?php

declare(strict_types=1);

namespace Chatom\Http\Resources;

use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Chatom\Models\Messages\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a message. Read-only transformation of an already-loaded
 * Message. A panel may enrich the representation via its presentMessage() hook;
 * those extra attributes are merged under `extra` when the controller supplies
 * them through withPanelExtras(), so the package core stays panel-agnostic.
 *
 * @mixin Message
 */
final class MessageResource extends JsonResource
{
    use FormatsTimestamps;

    /**
     * Panel-hook extras (ChatPanelProvider::presentMessage), merged into the
     * payload when present.
     *
     * @var array<string, mixed>
     */
    private array $panelExtras = [];

    /**
     * Attach the panel's presentMessage() output to the representation.
     *
     * @param  array<string, mixed>  $extras
     */
    public function withPanelExtras(array $extras): self
    {
        $this->panelExtras = $extras;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            'channel_id' => (string) $this->getAttribute('channel_id'),
            'sender_id' => (string) $this->getAttribute('sender_id'),
            'type' => $this->type->value,
            'status' => $this->status->value,
            'content' => $this->content,
            'body' => $this->body,
            'silent' => (bool) $this->silent,
            'reply_to_id' => $this->getAttribute('reply_to_id'),
            'parent_id' => $this->getAttribute('parent_id'),
            'reply_count' => (int) $this->reply_count,
            'reaction_summary' => $this->reaction_summary,
            'client_message_id' => $this->client_message_id,
            'extra_data' => $this->getAttribute('extra_data'),
            'edited_at' => $this->edited_at?->toIso8601String(),
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
            'extra' => $this->panelExtras === [] ? null : $this->panelExtras,
        ];
    }
}
