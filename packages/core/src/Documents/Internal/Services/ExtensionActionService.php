<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProjectsActionState;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Events\ExtensionUpdated;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Exceptions\ExtensionNotInteractiveException;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Documents\Internal\Data\ExtensionActionResult;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Services\ReceiptActorNamespace;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Throwable;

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
 * Idempotency is a D19 receipt on the space connection. The client key is the
 * caller's idempotency key. Message, instance, extension type and schema
 * version are the receipt target. Action and value are in the fingerprint, so
 * a retry that changes either of them conflicts and writes nothing. A missing
 * key is a fresh attempt and writes no receipt. Replay reauthorizes, skips the
 * handler, and returns the actor projection. Cache does not decide completion.
 */
final readonly class ExtensionActionService
{
    public function __construct(
        private SpaceTransactions $transactions,
        private ExtensionRegistry $nodes,
        private Dispatcher $events,
        private Container $container,
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
        private SpaceRegistry $spaces,
        private ScopeResolver $scopes,
        private IdempotencyReceiptStore $receipts,
        private MessageRepository $messages,
        private Signals $signals,
        private ActorDirectory $actors,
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
        Actor $actor,
        ?string $idempotencyKey = null,
        ?string $space = null,
    ): array {
        return $this->actWithReceipt(
            message: $message,
            instanceId: $instanceId,
            actionId: $actionId,
            value: $value,
            actor: $actor,
            idempotencyKey: $idempotencyKey,
            space: $space,
        )->viewerState;
    }

    public function actWithReceipt(
        Message $message,
        string $instanceId,
        string $actionId,
        mixed $value,
        Actor $actor,
        ?string $idempotencyKey = null,
        ?string $space = null,
    ): ExtensionActionResult {
        $space = $this->spaceOf(message: $message, space: $space);

        // SAFETY NET (FIX 1): authorize against the channel BEFORE resolving the
        // instance, so a non-member / ungranted / muted actor cannot distinguish a
        // real instance from an unknown or render-only one — they get a uniform 403.
        try {
            $this->authorize(message: $message, actor: $actor, space: $space);
        } catch (ActionNotAllowedException $exception) {
            $this->signals->sendOutcome(operation: 'extension.act', outcome: 'rejected');

            throw $exception;
        }

        $node = $this->node(message: $message, instanceId: $instanceId);

        $definition = $this->interactiveDefinition(node: $node);

        $instance = $this->childRow(definition: $definition, messageId: (string) $message->getKey(), instanceId: $instanceId, space: $space);
        $spaceModel = $this->spaces->get($space);
        $this->transactions->assertSame($spaceModel->spaceId(), $instance);
        $handler = $this->handler(definition: $definition);
        $version = $this->version(node: $node, definition: $definition);

        if ($idempotencyKey === null || $idempotencyKey === '') {
            $produced = $this->transactions->run($spaceModel->spaceId(), fn (): array => $this->apply(
                handler: $handler,
                message: $message,
                instance: $instance,
                definition: $definition,
                instanceId: $instanceId,
                actionId: $actionId,
                value: $value,
                actor: $actor,
                version: $version,
                idempotencyKey: null,
            ));
            $this->signals->sendOutcome(
                operation: 'extension.act',
                outcome: $produced[1] ? 'created' : 'unchanged',
            );

            return new ExtensionActionResult(
                version: $version,
                data: $this->resolvedData($instance->fresh() ?? $instance),
                viewerState: $produced[0],
                receipt: $produced[1] ? ReceiptCode::Created : ReceiptCode::Unchanged,
            );
        }

        $produced = null;
        $result = $this->receipts->execute(
            space: $spaceModel,
            intent: $this->intent(
                spaceId: $space,
                actor: $actor,
                message: $message,
                instanceId: $instanceId,
                extension: $definition->slug,
                version: $version,
                actionId: $actionId,
                value: $value,
                clientKey: $idempotencyKey,
            ),
            work: function () use (&$produced, $handler, $message, $instance, $definition, $instanceId, $actionId, $value, $actor, $version, $idempotencyKey): ReceiptCompletion {
                [$state, $changed] = $this->apply(
                    handler: $handler,
                    message: $message,
                    instance: $instance,
                    definition: $definition,
                    instanceId: $instanceId,
                    actionId: $actionId,
                    value: $value,
                    actor: $actor,
                    version: $version,
                    idempotencyKey: $idempotencyKey,
                );
                $produced = $state;

                return new ReceiptCompletion(
                    outcome: $changed ? ReceiptCode::Created : ReceiptCode::Unchanged,
                    resourceType: 'extension_instance',
                    resourceId: $instanceId,
                    deliveryIntentId: $changed
                        ? 'extension.updated:'.$message->getKey().':'.$instanceId.':'.$idempotencyKey
                        : null,
                );
            },
        );

        if ($result->code === ReceiptCode::RolledBack) {
            $cause = $result->cause;

            if (! $cause instanceof Throwable) {
                throw ReceiptIntentException::forMessage('Rolled-back extension receipt has no cause.');
            }

            throw $cause;
        }

        if ($result->code->conflicts()) {
            $this->signals->sendOutcome(operation: 'extension.act', outcome: 'conflict');

            throw ReceiptConflictException::fromCode($result->code);
        }

        if ($result->code === ReceiptCode::InFlight) {
            throw new ReceiptContentionException(
                sqlstate: '40001',
                message: 'Extension receipt is still in flight.',
            );
        }

        if ($result->ranDomainWork()) {
            if (! is_array($produced)) {
                throw ReceiptIntentException::forMessage('Extension receipt finished without an actor result.');
            }

            $this->signals->sendOutcome(operation: 'extension.act', outcome: $result->code->value);

            return new ExtensionActionResult(
                version: $version,
                data: $this->resolvedData($instance->fresh() ?? $instance),
                viewerState: $produced,
                receipt: $result->code,
            );
        }

        $this->authorize(message: $message, actor: $actor, space: $space);

        $current = $this->messages->findWithTrashed(id: (string) $message->getKey(), space: $space);

        if (! $current instanceof Message || $current->trashed()) {
            throw ExtensionInstanceNotFoundException::forMessage('Extension instance is not available.');
        }

        $this->signals->sendOutcome(operation: 'extension.act', outcome: $result->code->value);

        $currentInstance = $instance->fresh() ?? $instance;

        return new ExtensionActionResult(
            version: $version,
            data: $this->resolvedData($currentInstance),
            viewerState: $this->replayProjection(handler: $handler, message: $current, instance: $currentInstance, actor: $actor),
            receipt: $result->code,
        );
    }

    /**
     * Enforce the interaction rule via SenderAuthorization::canInteract (membership +
     * InteractWithExtension grant + not-muted), resolving the message's channel and
     * type first. A non-member / ungranted / muted actor gets a uniform
     * ActionNotAllowedException (403) — the service-level safety net that runs BEFORE
     * any instance lookup, so it never leaks whether the instance exists (FIX 1).
     */
    private function authorize(Message $message, Actor $actor, string $space): void
    {
        $channelId = (string) $message->getAttribute('channel_id');

        $channel = $this->channels->find(id: $channelId, space: $space);

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
        }

        $member = $this->authorization->memberOf(
            channelId: $channelId,
            userId: $actor->getChatomId(),
            space: $space,
        );

        if (! $member instanceof ChannelMember) {
            throw ActionNotAllowedException::forMessage("Actor [{$actor->getChatomId()}] may not interact with nodes in channel [{$channelId}].");
        }

        if (! $this->authorization->canInteract(member: $member, channelType: (string) $channel->getAttribute('type'))) {
            throw ActionNotAllowedException::forMessage("Actor [{$actor->getChatomId()}] may not interact with nodes in channel [{$channelId}].");
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function apply(
        ExtensionHandler $handler,
        Message $message,
        Model $instance,
        ExtensionTypeDefinition $definition,
        string $instanceId,
        string $actionId,
        mixed $value,
        Actor $actor,
        int $version,
        ?string $idempotencyKey,
    ): array {
        $instance->setRelation('message', $message);
        $state = $handler->handle(actionId: $actionId, value: $value, instance: $instance, actor: $actor);
        $changed = $instance->wasChanged();

        if ($changed) {
            $spaceId = (string) ($message->getAttribute('space') ?: 'default');
            OutboundIntent::stage(
                space: $this->spaces->get($spaceId),
                event: OutboxEvent::ExtensionUpdated,
                eventId: 'extension.updated:'.$instanceId.':'.($idempotencyKey ?? $actionId.':'.$version),
                payload: [
                    'message_id' => (string) $message->getKey(),
                    'channel_id' => (string) $message->getAttribute('channel_id'),
                    'instance_id' => $instanceId,
                ],
                topic: (string) $message->getAttribute('channel_id'),
                resourceRevision: $version,
            );
            $this->events->dispatch(new ExtensionUpdated(
                space: SpaceId::from($this->scopes->spaceIdFromModel($message)),
                channel: ChannelId::from($message->getAttribute('channel_id')),
                message: MessageId::from($message->getKey()),
                instanceId: $instanceId,
                type: $definition->slug,
                version: $version,
                data: $this->resolvedData(instance: $instance),
                actor: $this->actors->refOf($actor),
                idempotencyKey: $idempotencyKey,
                viewerState: $this->viewerState(
                    handler: $handler,
                    messageId: (string) $message->getKey(),
                    instanceId: $instanceId,
                    actorId: (string) $actor->getChatomId(),
                ),
            ));
        }

        return [$state, $changed];
    }

    private function intent(
        string $spaceId,
        Actor $actor,
        Message $message,
        string $instanceId,
        string $extension,
        int $version,
        string $actionId,
        mixed $value,
        string $clientKey,
    ): ReceiptIntent {
        $identity = ReceiptActorNamespace::for($actor);

        return new ReceiptIntent(
            actorNamespace: $identity['namespace'],
            actorId: $identity['id'],
            operation: 'extension.act',
            targetKey: 'message:'.$message->getKey().':instance:'.$instanceId.':type:'.$extension.':v:'.$version,
            clientKey: $clientKey,
            fingerprint: ExtensionActionFingerprint::version1(
                spaceId: $spaceId,
                actor: $actor,
                messageId: (string) $message->getKey(),
                instanceId: $instanceId,
                extension: $extension,
                version: $version,
                actionId: $actionId,
                value: $value,
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function replayProjection(ExtensionHandler $handler, Message $message, Model $instance, Actor $actor): array
    {
        if (! $handler instanceof ProjectsActionState) {
            throw ReceiptIntentException::forMessage('Committed extension receipt has no actor projection.');
        }

        $current = $instance->fresh() ?? $instance;
        $current->setRelation('message', $message);

        return $handler->projectAction(instance: $current, actor: $actor);
    }

    /**
     * The `extension` node attrs for the given instanceId in the message document, or
     * a 404 when no node carries it. Reuses MessageDocument::extensionNodes() so the
     * walk is identical to the read/write paths.
     *
     * @return array<string, mixed>
     */
    private function node(Message $message, string $instanceId): array
    {
        $content = $message->getAttribute('content');

        if (is_array($content)) {
            foreach (MessageDocument::fromArray($content)->extensionNodes() as $attrs) {
                if (($attrs['instanceId'] ?? null) === $instanceId) {
                    return $attrs;
                }
            }
        }

        throw ExtensionInstanceNotFoundException::forMessage(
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

        if (! is_string($slug) || ! $this->nodes->has($slug)) {
            throw ExtensionNotInteractiveException::forMessage('The targeted extension is not registered for interaction.');
        }

        $definition = $this->nodes->get($slug);

        if (! $definition->interactive || $definition->handler === null) {
            throw ExtensionNotInteractiveException::forMessage("Extension [{$slug}] is not interactive and accepts no actions.");
        }

        return $definition;
    }

    /**
     * Load the child row a stateful interactive kind keyed by
     * (space, message_id, instance_id). A send/edit always created this row, so its
     * absence is an error state (404) — the service never silently creates it here.
     */
    private function childRow(ExtensionTypeDefinition $definition, string $messageId, string $instanceId, string $space): Model
    {
        /** @var class-string<Model> $class */
        $class = $definition->model;

        $instance = (new $class)->newQuery()
            ->where('space', $space)
            ->where('message_id', $messageId)
            ->where('instance_id', $instanceId)
            ->first();

        if (! $instance instanceof Model) {
            throw ExtensionInstanceNotFoundException::forMessage(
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
     * The concrete space name for the child-row lookup: the request selector, then
     * the message discriminator. Unknown names never fall back to default (P03.4).
     */
    private function spaceOf(Message $message, ?string $space): string
    {
        if (is_string($space) && $space !== '') {
            return $this->scopes->requireSpace($space);
        }

        return $this->scopes->spaceIdFromModel($message);
    }
}
