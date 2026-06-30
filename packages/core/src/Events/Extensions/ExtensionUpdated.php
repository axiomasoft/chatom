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
 */
final class ExtensionUpdated
{
    /**
     * @param  array<string, mixed>  $data  the extension's resolved state after the transition
     */
    public function __construct(
        public readonly Message $message,
        public readonly string $instanceId,
        public readonly string $type,
        public readonly int $version,
        public readonly array $data,
        public readonly string $actorId,
        public readonly ?string $idempotencyKey = null,
    ) {}
}
