<?php

declare(strict_types=1);

namespace Chatom\Services\Extensions;

use Chatom\Content\ChatomDocument;
use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Extensions\ExtensionHandler;
use Chatom\Contracts\Extensions\ProvidesViewerProjection;
use Chatom\Events\Extensions\ExtensionUpdated;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\Extensions\ExtensionInstanceNotFoundException;
use Chatom\Exceptions\Extensions\ExtensionNotInteractiveException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Services\ChannelTypes\SenderAuthorization;
use Chatom\Support\ExtensionRegistry;
use Chatom\Support\ExtensionTypeDefinition;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The server-authoritative action round-trip for an INTERACTIVE extension instance
 * (Part A5, Slice 6a) — the ReactionService discipline applied to extension nodes:
 * AUTHORIZE FIRST, resolve the instance, hand the transition to the kind's handler
 * inside a transaction, and broadcast the new state ONLY on a real change.
 *
 * The division of labour is deliberate (the Telegram + Matrix lessons):
 *   - THIS service is the SAFETY NET: it authorizes the actor against the channel
 *     (membership + InteractWithExtension grant + not-muted) BEFORE it reveals
 *     anything about the instance, then finds the node, resolves the definition,
 *     loads the child row, opens the transaction, and gates the event.
 *   - The HANDLER owns the business and keeps its OWN authz as defense-in-depth, but
 *     the service-level gate is the guarantee a forgetful new-kind handler cannot
 *     leak. handle() returns the actor's projected state so the REST response is the
 *     source of truth for the actor's own view (e.g. their `voted` bit).
 *
 * Authorize-first (review FIX 1, mirrors ReactionService::add): resolving the node
 * (404), the definition (422) or the child row (404) BEFORE the membership check
 * would let a NON-MEMBER distinguish whether a message/instanceId exists and whether
 * it is interactive — an info leak. So a non-member / ungranted / muted actor gets a
 * UNIFORM 403 (ActionNotAllowedException) regardless of whether the instance exists
 * or is render-only.
 *
 * Event gating mirrors ReactionService's wasChanged: the handler signals whether the
 * row actually advanced. We treat the child row's wasChanged() as the real-transition
 * signal — a no-op re-action (same vote again) leaves the row untouched, so no
 * ExtensionUpdated fires and no broadcast goes out. The REST response still returns
 * the current projected state so an idempotent re-action is never an error.
 *
 * Idempotency (Part A5 / Cross-cutting infra): a processed
 * (panel, instance_id, user, idempotency_key) tuple is claimed ATOMICALLY in the
 * configured cache store via Cache::add() (review FIX 2 — a check-then-set has() then
 * put() is a race two concurrent identical POSTs both win). A RETRIED POST does NOT
 * double-apply — the add() fails, so it short-circuits to the current aggregate state
 * (the child row's `data`, the same shape the broadcast carries) without re-running
 * the handler and without re-firing ExtensionUpdated. The guard is panel-aware (the
 * panel is part of the key) and needs no migration. The store is EXPLICIT
 * (chatom.idempotency.store) — a shared driver (redis/database/memcached) is REQUIRED
 * for the cross-request guarantee in multi-worker deployments; an array/null store
 * voids it and is warned about once.
 */
final readonly class ExtensionActionService
{
    public function __construct(
        private ExtensionRegistry $extensions,
        private Dispatcher $events,
        private Container $container,
        private CacheFactory $cache,
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
    ) {}

    /**
     * Perform $actionId (with optional $value) on the extension instance $instanceId
     * within $message, on behalf of $actor. Returns the actor's projected state (the
     * handler's return), the REST response body.
     *
     * @return array<string, mixed> the actor's projected state after the action
     *
     * @throws ActionNotAllowedException when the actor may not interact (non-member,
     *                                   ungranted or muted) — a UNIFORM 403 raised
     *                                   BEFORE the instance is resolved (no info leak)
     * @throws ExtensionInstanceNotFoundException when the node/child row is absent (404, members only)
     * @throws ExtensionNotInteractiveException when the kind declares no handler (422, members only)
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
        $panel = $this->panelOf(message: $message, panel: $panel);

        // SAFETY NET (FIX 1): authorize against the channel BEFORE resolving the
        // instance, so a non-member / ungranted / muted actor cannot distinguish a
        // real instance from an unknown or render-only one — they get a uniform 403.
        $this->authorize(message: $message, actor: $actor, panel: $panel);

        $node = $this->node(message: $message, instanceId: $instanceId);

        $definition = $this->interactiveDefinition(node: $node);

        $instance = $this->childRow(definition: $definition, messageId: (string) $message->getKey(), instanceId: $instanceId, panel: $panel);

        // A retried POST (same actor + idempotency_key on the same instance) must not
        // double-apply: claim the key ATOMICALLY (Cache::add) — if it was already
        // claimed, short-circuit to the current projected state without re-running the
        // handler or re-firing the event (the at-most-once-per-window guarantee).
        if (! $this->claim(panel: $panel, instanceId: $instanceId, actor: $actor, idempotencyKey: $idempotencyKey)) {
            return $this->projectedState(instance: $instance);
        }

        $handler = $this->handler(definition: $definition);

        // Bind the PANEL-CORRECT message (resolved above through the panel-aware
        // repository) onto the instance as its `message` relation, so a handler that
        // reads the frozen node config from the message (e.g. PollHandler::config)
        // never re-resolves it through the child row's panel-blind belongsTo — which
        // would miss a per-panel message (forum_messages) and read empty config.
        $instance->setRelation('message', $message);

        [$state, $changed] = DB::transaction(function () use ($handler, $actionId, $value, $instance, $actor): array {
            $state = $handler->handle(actionId: $actionId, value: $value, instance: $instance, actor: $actor);

            return [$state, $instance->wasChanged()];
        });

        if ($changed) {
            $this->events->dispatch(new ExtensionUpdated(
                message: $message,
                instanceId: $instanceId,
                type: $definition->slug,
                version: $this->version(node: $node, definition: $definition),
                data: $this->resolvedData(instance: $instance),
                actorId: (string) $actor->getChatomId(),
                idempotencyKey: $idempotencyKey,
                viewerState: $this->viewerState(
                    handler: $handler,
                    messageId: (string) $message->getKey(),
                    instanceId: $instanceId,
                    actorId: (string) $actor->getChatomId(),
                ),
            ));
        }

        return $state;
    }

    /**
     * Enforce the interaction rule via SenderAuthorization::canInteract (membership +
     * InteractWithExtension grant + not-muted), resolving the message's channel and
     * type first. A non-member / ungranted / muted actor gets a uniform
     * ActionNotAllowedException (403) — the service-level safety net that runs BEFORE
     * any instance lookup, so it never leaks whether the instance exists (FIX 1).
     */
    private function authorize(Message $message, Chatable $actor, string $panel): void
    {
        $channelId = (string) $message->getAttribute('channel_id');

        $channel = $this->channels->find(id: $channelId, panel: $panel);

        if (! $channel instanceof Channel) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$channelId}].");
        }

        $member = $this->authorization->memberOf(
            channelId: $channelId,
            userId: $actor->getChatomId(),
            panel: $panel,
        );

        if (! $member instanceof ChannelMember) {
            throw new ActionNotAllowedException("Actor [{$actor->getChatomId()}] may not interact with extensions in channel [{$channelId}].");
        }

        if (! $this->authorization->canInteract(member: $member, channelType: (string) $channel->getAttribute('type'))) {
            throw new ActionNotAllowedException("Actor [{$actor->getChatomId()}] may not interact with extensions in channel [{$channelId}].");
        }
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
     * constructor injection — its authz is defense-in-depth behind the service gate.
     */
    private function handler(ExtensionTypeDefinition $definition): ExtensionHandler
    {
        /** @var class-string<ExtensionHandler> $class */
        $class = $definition->handler;

        return $this->container->make($class);
    }

    /**
     * The actor's own projected viewer state to thread onto ExtensionUpdated (Slice
     * p3s5b), IFF the kind's handler implements ProvidesViewerProjection — otherwise
     * null (honest skip: a kind with no viewer-projection contract carries no
     * viewer-scoped fan-out).
     *
     * Built through the handler's projectForViewer() — the SAME read-path contract
     * MessageResource.viewer_state uses — so a subscribing session reconciles this
     * realtime event EXACTLY as it would a fresh read (e.g. a poll's
     * `{ voted: bool, option_ids: [...] }`), not handle()'s divergent REST-response
     * shape (`{ instanceId, tallies, totalVotes, voted: <optionId> }`). Absence for
     * this instance — e.g. the actor toggled their vote OFF — yields null, signalling
     * the client to CLEAR its overlay. Costs one batched projection query.
     *
     * @return array<string, mixed>|null the read-path per-viewer overlay for (message, instance)
     */
    private function viewerState(ExtensionHandler $handler, string $messageId, string $instanceId, string $actorId): ?array
    {
        if (! $handler instanceof ProvidesViewerProjection) {
            return null;
        }

        $projection = $handler->projectForViewer($actorId, [[
            'messageId' => $messageId,
            'instanceId' => $instanceId,
        ]]);

        return $projection[$messageId][$instanceId] ?? null;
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
     * Atomically claim this (panel, instance_id, user, idempotency_key) action for the
     * TTL window. Returns true when THIS call won the claim (proceed with the handler);
     * false when the key was already claimed (a retry/in-flight duplicate → short-
     * circuit). Cache::add() is the atomic check-then-set the race-prone has()+put()
     * was not. A null/empty key disables the guard (no dedup is possible without a
     * key) — the FormRequest requires it on the HTTP path, so this only relaxes a
     * direct service call.
     */
    private function claim(string $panel, string $instanceId, Chatable $actor, ?string $idempotencyKey): bool
    {
        if ($idempotencyKey === null || $idempotencyKey === '') {
            return true;
        }

        return $this->store()->add(
            $this->idempotencyKey(
                panel: $panel,
                instanceId: $instanceId,
                actor: $actor,
                idempotencyKey: $idempotencyKey,
            ),
            true,
            $this->ttl(),
        );
    }

    /**
     * The EXPLICIT cache store the idempotency guard resolves (chatom.idempotency.store;
     * null = the application default). A non-shared driver (array/null) gives no cross-
     * request guarantee, so warn once per resolved store — in production a shared store
     * (redis/database/memcached) is required.
     */
    private function store(): Cache
    {
        /** @var string|null $name */
        $name = config('chatom.idempotency.store');

        $store = $this->cache->store($name);

        $this->warnIfNonShared(name: $name, store: $store);

        return $store;
    }

    /**
     * Warn ONCE per resolved store name when the configured idempotency store is a
     * per-process driver (array/null): the atomic add only spans the current process,
     * so the cross-request dedup guarantee is void in any multi-worker deployment.
     */
    private function warnIfNonShared(?string $name, Cache $store): void
    {
        /** @var array<string, true> $warned */
        static $warned = [];

        $underlying = $store->getStore();

        if (! $underlying instanceof ArrayStore && ! $underlying instanceof NullStore) {
            return;
        }

        $key = $name ?? '__default__';

        if (isset($warned[$key])) {
            return;
        }

        $warned[$key] = true;

        $driver = $underlying::class;

        Log::warning(
            'chatom: the interactive-extension idempotency guard resolved a non-shared cache store '
            ."[{$key}] ({$driver}). The at-most-once-per-window guarantee is VOID across "
            .'workers/requests — configure chatom.idempotency.store to a shared driver (redis|database|memcached).',
        );
    }

    /**
     * How long a claimed idempotency key is remembered (chatom.idempotency.ttl,
     * seconds). A retry inside this window short-circuits to the current state; the
     * window matches the optimistic-UI reconcile horizon.
     */
    private function ttl(): int
    {
        $ttl = config('chatom.idempotency.ttl', 600);

        return is_numeric($ttl) ? (int) $ttl : 600;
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
