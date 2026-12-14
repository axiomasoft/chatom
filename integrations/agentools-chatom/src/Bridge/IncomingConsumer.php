<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageType;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Throwable;

final readonly class IncomingConsumer implements OutboxConsumer
{
    public const string KEY = 'agentools.chatom.input';

    public function __construct(
        private IncomingSelection $selection,
        private MessageSnapshotReader $messages,
        private DeliveryWriter $deliveries,
        private BridgeScope $scope,
        private SourceLifecycle $lifecycle,
        private AgentRouteGuard $routeGuard,
        private ActorDirectory $actors,
        private int $maxBotHops = 0,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * Derive canonical turn trigger_key strictly from `chatom_message_uuid` (never outbox_event_id).
     */
    public static function triggerKey(MessageSnapshot|string $message): string
    {
        return AgentRouteGuard::triggerKeyFromMessageUuid(
            $message instanceof MessageSnapshot ? $message->id->value : $message,
        );
    }

    /**
     * Evaluate outbox trigger admissions without mutating outbox delivery state.
     *
     * Enforces:
     * - fail-closed `AgentRouteGuard` (`route === 'outbox'`, else no-op)
     * - authoritative bot suppression via {@see ActorDirectory::kindOf()} + trusted `chatom.agent.depth`
     * - no auto-trigger on `message.edit` / `message.updated`
     * - `trigger_key` derived strictly from `chatom_message_uuid`
     *
     * @return list<array{bot_id: string, channel_id: string, trigger_key: string, route: string}>
     */
    public function resolveTriggers(Space $space, OutboxRecord $record): array
    {
        if (! in_array($record->event, ['message.created', 'message.restored'], true)) {
            return [];
        }

        $id = $record->payload['id'] ?? null;
        $channel = $record->payload['channel_id'] ?? null;
        $revision = $record->payload['__resource_revision'] ?? null;

        if (! is_string($id) || ! is_string($channel) || ! is_int($revision)) {
            return [];
        }

        $origin = $space->spaceId();
        $message = $this->messages->find($origin, MessageId::from($id));

        if (! $this->isEligibleSourceMessage($origin, $message, $channel, $revision, $record)) {
            return [];
        }

        assert($message instanceof MessageSnapshot);
        $targets = $this->admittedTargets($origin, $this->selection->targets($origin, $message), $channel);
        $triggerKey = self::triggerKey($message);
        $resolved = [];

        foreach ($targets as $target) {
            $resolved[] = [
                'bot_id' => $target->assistant,
                'channel_id' => $channel,
                'trigger_key' => $triggerKey,
                'route' => AgentRouteGuard::ROUTE_OUTBOX,
            ];
        }

        return $resolved;
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if (! in_array($record->event, ['message.created', 'message.restored', 'message.updated', 'message.edit', 'message.hidden', 'message.deleted'], true)) {
            return false;
        }
        $id = $record->payload['id'] ?? null;
        $channel = $record->payload['channel_id'] ?? null;
        $revision = $record->payload['__resource_revision'] ?? null;

        if (! is_string($id) || ! is_string($channel) || ! is_int($revision)) {
            return false;
        }
        $origin = $space->spaceId();
        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => $id, 'channel_id' => $channel]);

        if (in_array($record->event, ['message.updated', 'message.edit', 'message.hidden', 'message.deleted'], true)) {
            // Explicit cancellation policy: source edits/redaction never reopen the original Turn or auto-generate.
            $cause = $record->event === 'message.edit' ? 'message.updated' : $record->event;
            $this->lifecycle->invalidate($origin, $source, $revision, $record->eventId, $cause);

            return true;
        }
        $message = $this->messages->find($origin, MessageId::from($id));

        if (! $this->isEligibleSourceMessage($origin, $message, $channel, $revision, $record)) {
            return false;
        }
        assert($message instanceof MessageSnapshot);

        $targets = $this->admittedTargets($origin, $this->selection->targets($origin, $message), $channel);

        if ($targets === [] || ! $this->lifecycle->admit($origin, $source, $revision)) {
            return false;
        }

        // Canonical turn trigger_key is strictly chatom_message_uuid (never outbox_event_id).
        $triggerKey = self::triggerKey($message);

        $tenant = $this->scope->tenant();
        $canonical = $this->scope->canonical($origin);
        $event = DeliverySource::event($record->eventId);
        foreach ($targets as $target) {
            $input = new IncomingInput(
                tenant: $tenant,
                origin: $origin,
                space: $canonical,
                eventId: $record->eventId,
                family: $record->event,
                source: $source,
                revision: $revision,
                target: $target,
                triggerKey: $triggerKey,
                version: IncomingInput::VERSION_CURRENT,
            );
            $this->deliveries->stage($origin, $event, self::KEY, $input->transportKey(), $input->toArray());
        }

        return true;
    }

    private function isEligibleSourceMessage(SpaceId $origin, ?MessageSnapshot $message, string $channel, int $revision, OutboxRecord $record): bool
    {
        if (! $message instanceof MessageSnapshot
            || $message->channel->value !== $channel
            || $message->revision !== $revision
            || $message->status->isHiddenFromStream()
            || $message->type !== MessageType::Regular) {
            return false;
        }

        // Authoritative actor kind from ActorDirectory; unknown providers fail closed.
        try {
            $senderKind = $this->actors->kindOf($message->sender);
        } catch (Throwable) {
            return false;
        }

        if ($senderKind === ActorKind::Agent) {
            return false;
        }

        // Trusted agent depth from authoritative storage, bounded monotonically by any payload depth metadata.
        $trustedDepth = $this->routeGuard->resolveAgentDepth($origin, $message->id);
        $payloadDepth = 0;
        foreach (['chatom.agent.depth', 'bot_hops', 'chatom_agent_depth'] as $depthKey) {
            $raw = $record->payload[$depthKey] ?? null;
            if (is_int($raw) && $raw > $payloadDepth) {
                $payloadDepth = $raw;
            }
        }
        $botHops = max($trustedDepth, $payloadDepth);

        if ($this->routeGuard->shouldIgnoreBotMessage($message->sender, $senderKind, $botHops)) {
            return false;
        }

        return $botHops <= $this->maxBotHops;
    }

    /**
     * Fail closed: an unconfigured guard or an unassigned / non-outbox route admits zero targets.
     *
     * @param  list<IncomingTarget>  $targets
     * @return list<IncomingTarget>
     */
    private function admittedTargets(SpaceId $origin, array $targets, string $channel): array
    {
        if (! $this->routeGuard->isConfigured()) {
            return [];
        }

        $admitted = [];
        foreach ($targets as $target) {
            if ($this->routeGuard->allowsOutbox($target->assistant, $channel, $origin)) {
                $admitted[] = $target;
            }
        }

        return $admitted;
    }
}
