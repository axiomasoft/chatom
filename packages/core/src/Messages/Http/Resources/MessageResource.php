<?php

declare(strict_types=1);

namespace Chatom\Messages\Http\Resources;

use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\Internal\Http\Resources\ExtensionResource;
use Chatom\Http\Internal\Resources\Concerns\CollectsCursorPages;
use Chatom\Http\Internal\Resources\Concerns\SendsRevisionTag;
use Chatom\Http\Resources\Concerns\FormatsTimestamps;
use Chatom\Messages\MessageExtensionResolver;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\LegacyRegistration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a message. Read-only transformation of an already-loaded
 * Message. A panel may enrich the representation via its presentMessage() hook;
 * those extra attributes are merged under `extra` when the controller supplies
 * them through withPanelExtras(), so the package core stays panel-agnostic.
 *
 * The unified extensions[] companion (Part A4) carries one resolved entry per
 * `extension` node in `content`, the child-row state merged onto each stateful
 * node's instanceId. A list endpoint pre-resolves the batch (one query per
 * stateful kind, no N+1) and stashes it via withResolvedExtensions(); a single
 * resource left unstashed falls back to a per-message resolve through the
 * container-bound resolver.
 *
 * @mixin Message
 */
final class MessageResource extends JsonResource
{
    use CollectsCursorPages;
    use FormatsTimestamps;
    use SendsRevisionTag;

    /**
     * Panel-hook extras (ChatPanelProvider::presentMessage), merged into the
     * payload when present.
     *
     * @var array<string, mixed>
     */
    private array $panelExtras = [];

    /**
     * Pre-resolved extensions[] for this message, supplied by a list endpoint that
     * batch-loaded the visible page. Null means "not stashed" — toArray then
     * resolves this single message on demand.
     *
     * @var array<int, ResolvedExtension>|null
     */
    private ?array $resolvedExtensions = null;

    /**
     * The acting viewer's per-viewer projection for this message (Part A, OQ#4),
     * supplied by a list endpoint that batch-computed the page through
     * ViewerProjection: own_reactions plus per-extension viewer state (a poll's
     * voted/option_ids). READ-time only, viewer-scoped, never canonical storage.
     * Empty/null means "no viewer state" — the block is omitted from the payload.
     *
     * @var array<string, mixed>|null
     */
    private ?array $viewerState = null;

    /**
     * Attach the acting viewer's projected `viewer_state` for this message (batch
     * path), the per-viewer overlay merged in by ViewerProjection.
     *
     * @param  array<string, mixed>  $viewerState
     */
    public function withViewerState(array $viewerState): self
    {
        $this->viewerState = $viewerState;

        return $this;
    }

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
     * Attach the pre-resolved extensions[] for this message (batch path), avoiding
     * a per-message resolve across a list.
     *
     * @param  array<int, ResolvedExtension>  $extensions
     */
    public function withResolvedExtensions(array $extensions): self
    {
        $this->resolvedExtensions = $extensions;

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
            ...$this->contributedFields($request),
            'extensions' => ExtensionResource::collection($this->resolvedExtensionsFor()),
            'body' => $this->body,
            'silent' => (bool) $this->silent,
            'reply_to_id' => $this->stringId('reply_to_id'),
            'parent_id' => $this->stringId('parent_id'),
            'reply_count' => (int) $this->reply_count,
            'reaction_summary' => $this->reaction_summary,
            'client_message_id' => $this->client_message_id,
            'position' => (int) $this->getAttribute('position'),
            'revision' => (int) $this->getAttribute('revision'),
            'extra_data' => $this->getAttribute('extra_data'),
            'edited_at' => $this->edited_at?->toIso8601String(),
            'created_at' => $this->isoAttribute('created_at'),
            'updated_at' => $this->isoAttribute('updated_at'),
            'viewer_state' => $this->viewerState === null || $this->viewerState === [] ? null : $this->viewerState,
            'extra' => $this->panelExtras === [] ? null : $this->panelExtras,
        ];
    }

    /** @return array<string,mixed> */
    private function contributedFields(Request $request): array
    {
        $fields = [];
        foreach (LegacyRegistration::messageContributions(app()) as $contribution) {
            $fields = array_merge($fields, $contribution->resourceFields($this->resource, $request));
        }

        return $fields;
    }

    /**
     * The resolved extensions[] for this message: the batch-stashed entries when a
     * list endpoint pre-resolved them, else a single-message resolve through the
     * container-bound resolver (the graceful fallback for a standalone or nested
     * resource). The fallback derives the panel from the message itself so the
     * resolve is ALWAYS panel-scoped (FIX 3) — under a non-canonical shared-model
     * layout a null panel would let the resolver match a cross-panel child row by
     * message_id alone.
     *
     * @return array<int, ResolvedExtension>
     */
    private function resolvedExtensionsFor(): array
    {
        if ($this->resolvedExtensions !== null) {
            return $this->resolvedExtensions;
        }

        /** @var Message $message */
        $message = $this->resource;

        /** @var string|null $panel */
        $panel = $message->getAttribute('panel');

        return app(MessageExtensionResolver::class)->resolve(
            message: $message,
            panel: $panel,
        );
    }
}
