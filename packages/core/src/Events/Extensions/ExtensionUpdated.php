<?php

declare(strict_types=1);

namespace Chatom\Events\Extensions;

use Chatom\Models\Messages\Message;

/**
 * The fact that an interactive extension instance advanced to a NEW state via the
 * action round-trip (Slice 6a) — a poll vote tallied, a counter bumped. Dispatched
 * by ExtensionActionService ONLY on a real state transition (the handler signalled
 * `changed`), never on an idempotent no-op, exactly the ReactionAdded discipline.
 *
 * Carries the message (whose channel/panel route the broadcast), the node's
 * identity (instanceId/type/version), the extension's resolved post-transition
 * `data`, the acting user id and the action's idempotency_key so the broadcast can
 * be ACTOR-TAGGED: the optimistic actor recognises its own echo (by actor id +
 * idempotency key) and reconciles instead of double-applying.
 *
 * Optionally carries the ACTOR's own per-viewer projection ($viewerState, Slice
 * p3s5b) — threaded in by ExtensionActionService from the SAME handler->handle()
 * call it already made for the REST response, so the subscriber never re-queries.
 * Null when the kind's handler does not implement ProvidesViewerProjection (an
 * honest "no viewer-scoped state to carry" — the subscriber then skips the
 * viewer-scoped fan-out entirely rather than fabricating one).
 */
final class ExtensionUpdated
{
    /**
     * @param  array<string, mixed>  $data  the extension's resolved state after the transition
     * @param  array<string, mixed>|null  $viewerState  the actor's own projected viewer state, when the kind supports it
     */
    public function __construct(
        public readonly Message $message,
        public readonly string $instanceId,
        public readonly string $type,
        public readonly int $version,
        public readonly array $data,
        public readonly string $actorId,
        public readonly ?string $idempotencyKey = null,
        public readonly ?array $viewerState = null,
    ) {}
}
