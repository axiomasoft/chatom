<?php

declare(strict_types=1);

namespace Chatom\Documents\Events;

use Chatom\Messages\Models\Message;

/**
 * The fact that an interactive extension instance advanced to a NEW state via the
 * action round-trip (Slice 6a) — a poll vote tallied, a counter bumped. Dispatched
 * by ExtensionActionService ONLY on a real state transition (the handler signalled
 * `changed`), never on an idempotent no-op, exactly the ReactionAdded discipline.
 *
 * Carries the message (whose channel/space route the broadcast), the node's
 * identity (instanceId/type/version), the extension's resolved post-transition
 * `data`, the acting actor identifier and the action's idempotency_key so the broadcast can
 * be ACTOR-TAGGED: the optimistic actor recognises its own echo (by actor identifier +
 * idempotency key) and reconciles instead of double-applying.
 *
 * Optionally carries the ACTOR's own per-viewer projection ($viewerState, Slice
 * p3s5b) — built by ExtensionActionService through the handler's projectForViewer(),
 * the SAME read-path contract MessageResource.viewer_state uses, so a subscribing
 * session reconciles this event exactly as it would a fresh read (NOT handle()'s
 * divergent REST-response shape). Null when the kind's handler does not implement
 * ProvidesViewerProjection (an honest "no viewer-scoped state to carry" — the
 * subscriber then skips the viewer-scoped fan-out entirely rather than fabricating
 * one), and also null when the actor's overlay for this instance is now empty (e.g.
 * a vote toggled OFF) — signalling the client to CLEAR its overlay.
 */
final readonly class ExtensionUpdated
{
    /**
     * @param  array<string, mixed>  $data  the extension's resolved state after the transition
     * @param  array<string, mixed>|null  $viewerState  the actor's own projected viewer state, when the kind supports it
     */
    public function __construct(
        public Message $message,
        public string $instanceId,
        public string $type,
        public int $version,
        public array $data,
        public string $actorId,
        public ?string $idempotencyKey = null,
        public ?array $viewerState = null,
    ) {}
}
