<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProjectsActionState;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Exceptions\ExtensionNotInteractiveException;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;

/** Resolves a registered node's stored state and its handler projections. */
final readonly class NodeActions
{
    public function __construct(private NodeRegistry $nodes, private Container $container, private MessageRepository $messages) {}

    public function resolve(string $messageId, string $instanceId, string $space, bool $locked = false): ResolvedNode
    {
        $message = $this->messages->findWithTrashed(id: $messageId, space: $space);

        // After the channel lock (which a hide also takes) the row is read again FOR UPDATE: a plain read would answer
        // from the transaction's snapshot (MySQL repeatable read) and miss a hide committed since.
        if ($locked && $message instanceof Message) {
            $message = $message->newQuery()->withTrashed()->whereKey($message->getKey())->lockForUpdate()->first();
        }

        // A message the stream does not show (deleted, pending, hidden) offers no node to act on, so the action cannot
        // land on a message hidden since the route.
        if (! $message instanceof Message || ! MessageVisibility::stream()->shows($message)) {
            throw ExtensionInstanceNotFoundException::forMessage('Extension instance is not available.');
        }
        $node = $this->node(message: $message, instanceId: $instanceId);
        $definition = $this->interactiveDefinition($node);

        return new ResolvedNode(
            message: $message,
            definition: $definition,
            instance: $this->childRow(definition: $definition, messageId: $messageId, instanceId: $instanceId, space: $space),
            handler: $this->handler($definition),
            version: $this->version($node, $definition),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function replayProjection(ExtensionHandler $handler, Message $message, Model $instance, Actor $actor): array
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
    public function node(Message $message, string $instanceId): array
    {
        $content = $message->getAttribute('content');

        if (is_array($content)) {
            foreach (MessageDocument::fromArray(Values::record($content))->extensionNodes() as $attrs) {
                if (($attrs['instanceId'] ?? null) === $instanceId) {
                    return $attrs;
                }
            }
        }

        throw ExtensionInstanceNotFoundException::forMessage(
            'Message ['.Values::string($message->getKey())."] carries no extension instance [{$instanceId}].",
        );
    }

    /**
     * The interactive definition for a node, or a 422 when the kind is render-only
     * (no handler). An unregistered/unknown slug is also a 422 here — a node that the
     * registry no longer knows cannot be acted on.
     *
     * @param  array<string, mixed>  $node
     */
    public function interactiveDefinition(array $node): NodeDefinition
    {
        $slug = $node['ext'] ?? null;

        if (! is_string($slug) || ! $this->nodes->has($slug)) {
            throw ExtensionNotInteractiveException::forMessage('The targeted extension is not registered for interaction.');
        }

        $standing = new NodeVersioning($this->nodes)->standing($node);

        if (! $standing->known()) {
            throw ExtensionNotInteractiveException::forMessage("Extension [{$slug}] is opaque ({$standing->reason}) and accepts no actions.");
        }
        $definition = $this->nodes->get($slug);

        if (! $definition->isInteractive()) {
            throw ExtensionNotInteractiveException::forMessage("Extension [{$slug}] is not interactive and accepts no actions.");
        }

        return $definition;
    }

    /**
     * Load the child row a stateful interactive kind keyed by
     * (message_id, instance_id). A send/edit always created this row, so its
     * absence is an error state (404) — the service never silently creates it here.
     */
    public function childRow(NodeDefinition $definition, string $messageId, string $instanceId, string $space): Model
    {
        /** @var class-string<Model> $class */
        $class = $definition->stateModel;

        $model = Values::model(method_exists($class, 'forSpace') ? $class::forSpace(resolve(CompiledSchema::class)->space(resolve(SpaceRegistry::class)->get($space)->aliasOfId() ?? $space)) : new $class);
        $query = $model->newQuery();
        $query->getQuery()->where('message_id', $messageId)->where('instance_id', $instanceId);
        $instance = $query->first();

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
    public function handler(NodeDefinition $definition): ExtensionHandler
    {
        /** @var class-string<ExtensionHandler> $class */
        $class = $definition->handler;

        return Values::makeAs($this->container, $class, ExtensionHandler::class);
    }

    /**
     * The actor's own projected viewer state to thread onto ExtensionUpdated,
     * IFF the kind's handler implements ProvidesViewerProjection — otherwise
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
    public function viewerState(ExtensionHandler $handler, string $messageId, string $instanceId, ActorRef $actorId, string $space): ?array
    {
        if (! $handler instanceof ProvidesViewerProjection) {
            return null;
        }

        $projection = $handler->projectForViewer($actorId->id, [[
            'actorType' => $actorId->type,
            'space' => $space,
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
    public function resolvedData(Model $instance): array
    {
        $data = $instance->getAttribute('data');

        return is_array($data) ? Values::record($data) : [];
    }

    /**
     * The node's declared schema version, falling back to the definition's.
     *
     * @param  array<string, mixed>  $node
     */
    public function version(array $node, NodeDefinition $definition): int
    {
        return is_int($node['version'] ?? null) ? $node['version'] : $definition->version;
    }
}
