<?php

declare(strict_types=1);

namespace Chatom\Services\Extensions;

use Chatom\Content\ChatomDocument;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Extensions\ExtensionHandler;
use Chatom\Events\Extensions\ExtensionUpdated;
use Chatom\Exceptions\Extensions\ExtensionInstanceNotFoundException;
use Chatom\Exceptions\Extensions\ExtensionNotInteractiveException;
use Chatom\Models\Messages\Message;
use Chatom\Support\ExtensionRegistry;
use Chatom\Support\ExtensionTypeDefinition;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The server-authoritative action round-trip for an INTERACTIVE extension instance
 * (Part A5, Slice 6a) — the ReactionService discipline applied to extension nodes:
 * resolve the instance, hand the transition to the kind's handler inside a
 * transaction, and broadcast the new state ONLY on a real change.
 *
 * The division of labour is deliberate (the Telegram + Matrix lessons):
 *   - THIS service is transport-adjacent plumbing: it finds the node, resolves the
 *     definition, loads the child row, opens the transaction, and gates the event.
 *   - The HANDLER owns the business: AUTHORIZATION (membership + grant) and the
 *     idempotent state transition on its OWN child row. handle() returns the actor's
 *     projected state so the REST response is the source of truth for the actor's
 *     own view (e.g. their `voted` bit).
 *
 * Event gating mirrors ReactionService's wasChanged: the handler signals whether the
 * row actually advanced. We treat the child row's wasChanged() as the real-transition
 * signal — a no-op re-action (same vote again) leaves the row untouched, so no
 * ExtensionUpdated fires and no broadcast goes out. The REST response still returns
 * the current projected state so an idempotent re-action is never an error.
 *
 * Idempotency (Part A5 / Cross-cutting infra): a processed
 * (panel, instance_id, user, idempotency_key) tuple is remembered in the cache for a
 * short TTL, so a RETRIED POST does NOT double-apply — it short-circuits to the
 * current aggregate state (the child row's `data`, the same shape the broadcast
 * carries) without re-running the handler and without re-firing ExtensionUpdated. The
 * guard is panel-aware (the panel is part of the key) and needs no migration — the
 * canon-simplest reliable seam, mirroring the RateLimiter idempotency precedence the
 * send path uses.
 */
final readonly class ExtensionActionService
{
    /**
     * How long a processed idempotency key is remembered. A retry inside this window
     * short-circuits to the current state; the window matches the optimistic-UI
     * reconcile horizon (the actor only needs dedup until its own broadcast echo
     * lands).
     */
    private const IDEMPOTENCY_TTL_SECONDS = 600;

    public function __construct(
        private ExtensionRegistry $extensions,
        private Dispatcher $events,
        private Container $container,
        private Cache $cache,
    ) {}

    /**
     * Perform $actionId (with optional $value) on the extension instance $instanceId
     * within $message, on behalf of $actor. Returns the actor's projected state (the
     * handler's return), the REST response body.
     *
     * @return array<string, mixed> the actor's projected state after the action
     *
     * @throws ExtensionInstanceNotFoundException when the node/child row is absent (404)
     * @throws ExtensionNotInteractiveException when the kind declares no handler (422)
     */
    public function act(
        Message $message,
        string $instanceId,
        string $actionId,
        mixed $value,
        Chatable $actor,
        ?string $idempotencyKey = null,
        ?string $panel = null,
    ): array {
        $node = $this->node(message: $message, instanceId: $instanceId);

        $definition = $this->interactiveDefinition(node: $node);

        $panel = $this->panelOf(message: $message, panel: $panel);

        $instance = $this->childRow(definition: $definition, messageId: (string) $message->getKey(), instanceId: $instanceId, panel: $panel);

        // A retried POST (same actor + idempotency_key on the same instance) must not
        // double-apply: short-circuit to the current projected state without re-running
        // the handler or re-firing the event — the at-most-once-per-window guarantee.
        if ($this->alreadyProcessed(panel: $panel, instanceId: $instanceId, actor: $actor, idempotencyKey: $idempotencyKey)) {
            return $this->projectedState(instance: $instance);
        }

        $handler = $this->handler(definition: $definition);

        [$state, $changed] = DB::transaction(function () use ($handler, $actionId, $value, $instance, $actor): array {
            $state = $handler->handle(actionId: $actionId, value: $value, instance: $instance, actor: $actor);

            return [$state, $instance->wasChanged()];
        });

        $this->markProcessed(panel: $panel, instanceId: $instanceId, actor: $actor, idempotencyKey: $idempotencyKey);

        if ($changed) {
            $this->events->dispatch(new ExtensionUpdated(
                message: $message,
                instanceId: $instanceId,
                type: $definition->slug,
                version: $this->version(node: $node, definition: $definition),
                data: $this->resolvedData(instance: $instance),
                actorId: (string) $actor->getChatomId(),
                idempotencyKey: $idempotencyKey,
            ));
        }

        return $state;
    }

    /**
     * The `extension` node attrs for the given instanceId in the message document, or
     * a 404 when no node carries it. Reuses ChatomDocument::extensionNodes() so the
     * walk is identical to the read/write paths.
     *
     * @return array<string, mixed>
     */
    private function node(Message $message, string $instanceId): array
    {
        $content = $message->getAttribute('content');

        if (is_array($content)) {
            foreach (ChatomDocument::fromArray($content)->extensionNodes() as $attrs) {
                if (($attrs['instanceId'] ?? null) === $instanceId) {
                    return $attrs;
                }
            }
        }

        throw new ExtensionInstanceNotFoundException(
            "Message [{$message->getKey()}] carries no extension instance [{$instanceId}].",
        );
    }

    /**
     * The interactive definition for a node, or a 422 when the kind is render-only
     * (no handler). An unregistered/unknown slug is also a 422 here — a node that the
     * registry no longer knows cannot be acted on.
     *
     * @param  array<string, mixed>  $node
     */
    private function interactiveDefinition(array $node): ExtensionTypeDefinition
    {
        $slug = $node['ext'] ?? null;

        if (! is_string($slug) || ! $this->extensions->has($slug)) {
            throw new ExtensionNotInteractiveException('The targeted extension is not registered for interaction.');
        }

        $definition = $this->extensions->get($slug);

        if (! $definition->interactive || $definition->handler === null) {
            throw new ExtensionNotInteractiveException("Extension [{$slug}] is not interactive and accepts no actions.");
        }

        return $definition;
    }

    /**
     * Load the child row a stateful interactive kind keyed by
     * (panel, message_id, instance_id). A send/edit always created this row, so its
     * absence is an error state (404) — the service never silently creates it here.
     */
    private function childRow(ExtensionTypeDefinition $definition, string $messageId, string $instanceId, string $panel): Model
    {
        /** @var class-string<Model> $class */
        $class = $definition->model;

        $instance = (new $class)->newQuery()
            ->where('panel', $panel)
            ->where('message_id', $messageId)
            ->where('instance_id', $instanceId)
            ->first();

        if (! $instance instanceof Model) {
            throw new ExtensionInstanceNotFoundException(
                "Interactive extension instance [{$instanceId}] on message [{$messageId}] has no stored row.",
            );
        }

        return $instance;
    }

    /**
     * Resolve the kind's handler from the container so it may declare its own
     * collaborators (e.g. SenderAuthorization for the membership + grant check) via
     * constructor injection — authorization lives in the handler, not here.
     */
    private function handler(ExtensionTypeDefinition $definition): ExtensionHandler
    {
        /** @var class-string<ExtensionHandler> $class */
        $class = $definition->handler;

        return $this->container->make($class);
    }

    /**
     * The extension's resolved post-transition state for the broadcast payload: the
     * child row's mutated `data`. (The actor-specific projection lives in the REST
     * response; the broadcast carries the shared instance state, never a baked
     * per-viewer bit.)
     *
     * @return array<string, mixed>
     */
    private function resolvedData(Model $instance): array
    {
        $data = $instance->getAttribute('data');

        return is_array($data) ? $data : [];
    }

    /**
     * The node's declared schema version, falling back to the definition's.
     *
     * @param  array<string, mixed>  $node
     */
    private function version(array $node, ExtensionTypeDefinition $definition): int
    {
        return is_int($node['version'] ?? null) ? $node['version'] : $definition->version;
    }

    /**
     * The concrete panel name for the child-row lookup: the request selector, then
     * the message discriminator, then the default panel.
     */
    private function panelOf(Message $message, ?string $panel): string
    {
        if (is_string($panel) && $panel !== '') {
            return $panel;
        }

        $discriminator = $message->getAttribute('panel');

        return is_string($discriminator) && $discriminator !== '' ? $discriminator : 'default';
    }

    /**
     * The state returned on an idempotent short-circuit (a retried action): the
     * current child-row `data` — the same aggregate shape the broadcast carries, so a
     * retry sees the already-applied result without re-running the handler.
     *
     * @return array<string, mixed>
     */
    private function projectedState(Model $instance): array
    {
        return $this->resolvedData(instance: $instance->fresh() ?? $instance);
    }

    /**
     * Whether this (panel, instance_id, user, idempotency_key) action was already
     * processed within the TTL window. A null/empty key disables the guard (no
     * dedup is possible without a key) — the caller's FormRequest requires it on the
     * HTTP path, so this only relaxes a direct service call.
     */
    private function alreadyProcessed(string $panel, string $instanceId, Chatable $actor, ?string $idempotencyKey): bool
    {
        if ($idempotencyKey === null || $idempotencyKey === '') {
            return false;
        }

        return $this->cache->has($this->idempotencyKey(
            panel: $panel,
            instanceId: $instanceId,
            actor: $actor,
            idempotencyKey: $idempotencyKey,
        ));
    }

    /**
     * Remember this action's idempotency key so a retry inside the window short-
     * circuits. A null/empty key is a no-op (the guard is disabled for it).
     */
    private function markProcessed(string $panel, string $instanceId, Chatable $actor, ?string $idempotencyKey): void
    {
        if ($idempotencyKey === null || $idempotencyKey === '') {
            return;
        }

        $this->cache->put(
            key: $this->idempotencyKey(
                panel: $panel,
                instanceId: $instanceId,
                actor: $actor,
                idempotencyKey: $idempotencyKey,
            ),
            value: true,
            ttl: self::IDEMPOTENCY_TTL_SECONDS,
        );
    }

    private function idempotencyKey(string $panel, string $instanceId, Chatable $actor, string $idempotencyKey): string
    {
        return implode(':', [
            'chatom',
            'ext-action',
            $panel,
            $instanceId,
            (string) $actor->getChatomId(),
            $idempotencyKey,
        ]);
    }
}
