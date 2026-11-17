<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Chatom\Actors\Contracts\Actor;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The server-authoritative interaction contract for an INTERACTIVE extension
 * (poll vote, button press, …). The registry resolves the handler for each kind.
 *
 * Two deliberate separations (the Telegram + Matrix lessons):
 *   - The action contract is SEPARATE from the payload shape (MessageNodePayload):
 *     a payload describes content, a handler describes a state transition routed
 *     by a stable `actionId` (never a positional index).
 *   - AUTHORIZATION lives in the handler, not in the transport. handle() is
 *     responsible for deciding whether $actor may perform $actionId on $instance
 *     before mutating any state — the endpoint only carries the request.
 *
 * A handler mutates its OWN child row inside a transaction and
 * returns the actor's projected state (e.g. {voted, tally}) so the caller can
 * reconcile an optimistic UI against the server truth.
 *
 * @deprecated External-host legacy stateModel compatibility. New owners implement ExtensionHandlerV2.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ExtensionHandler
{
    /**
     * Perform $actionId with $value against the extension $instance on behalf of
     * $actor, authorizing inside the handler, and return the actor's projected
     * state after the transition.
     *
     * @param  scalar|array<array-key, mixed>|null  $value  Decoded JSON; the handler validates its action-specific shape.
     * @return array<string, mixed> the actor's projected state after the action
     */
    public function handle(string $actionId, mixed $value, Model $instance, Actor $actor): array;
}
