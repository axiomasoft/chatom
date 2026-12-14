<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Nodes\Shape;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use LogicException;
use PDO;
use Throwable;

/**
 * Structural single-trigger route guard backed by `agent_routes(bot_id, channel_id PK, route)`.
 *
 * Guarantees mutual exclusion between the `outbox` (IncomingConsumer) and `capture`
 * (CaptureAgentInvocations) paths, fails closed when unconfigured or unassigned, derives
 * trigger_key strictly from `chatom_message_uuid`, suppresses bot loops via authoritative
 * {@see ActorDirectory::kindOf()} and trusted `chatom.agent.depth`, and ignores message edits
 * unless an explicit regeneration command anchored to the message UUID is supplied.
 */
final class AgentRouteGuard implements DurableAgentHandler, TriggerPolicy
{
    public const string ROUTE_OUTBOX = 'outbox';

    public const string ROUTE_CAPTURE = 'capture';

    public const string CAPTURE_HANDLER_KEY = 'agentools.chatom.capture';

    /** @var list<string> */
    public const array ALLOWED_ROUTES = [self::ROUTE_OUTBOX, self::ROUTE_CAPTURE];

    /** @var list<string> */
    public const array BOT_ACTOR_TYPES = [AssistantProvider::TYPE, 'bot', 'agent'];

    private readonly ?PDO $pdo;

    private readonly ?SpaceTransactions $transactions;

    private readonly ?SpaceDefinitions $spaces;

    private readonly ?ActorDirectory $actors;

    private readonly ?BridgeScope $scope;

    private readonly ?IncomingInbox $inbox;

    private readonly ?IncomingSelection $selection;

    private readonly ?MessageSnapshotReader $messages;

    private readonly string $table;

    private readonly int $maxBotHops;

    /** @var list<string> */
    private readonly array $botActorTypes;

    private readonly bool $configured;

    /**
     * @param  list<string>  $botActorTypes
     */
    public function __construct(
        ?PDO $pdo = null,
        string $table = AgentRoutesSchema::ROUTES_TABLE,
        int $maxBotHops = 0,
        array $botActorTypes = self::BOT_ACTOR_TYPES,
        ?SpaceTransactions $transactions = null,
        ?SpaceDefinitions $spaces = null,
        ?ActorDirectory $actors = null,
        ?BridgeScope $scope = null,
        ?IncomingInbox $inbox = null,
        ?IncomingSelection $selection = null,
        ?MessageSnapshotReader $messages = null,
    ) {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException('Invalid agent_routes table identifier.');
        }

        if ($maxBotHops < 0) {
            throw new InvalidArgumentException('maxBotHops must be >= 0.');
        }

        $this->pdo = $pdo;
        $this->transactions = $transactions;
        $this->spaces = $spaces;
        $this->actors = $actors;
        $this->scope = $scope;
        $this->inbox = $inbox;
        $this->selection = $selection;
        $this->messages = $messages;
        $this->table = $table;
        $this->maxBotHops = $maxBotHops;
        $this->botActorTypes = array_values(array_unique($botActorTypes));
        $this->configured = $pdo instanceof PDO
            || ($transactions instanceof SpaceTransactions && $spaces instanceof SpaceDefinitions);
    }

    public static function forSpace(
        SpaceTransactions $transactions,
        SpaceDefinitions $spaces,
        ActorDirectory $actors,
        ?BridgeScope $scope = null,
        ?IncomingInbox $inbox = null,
        ?IncomingSelection $selection = null,
        ?MessageSnapshotReader $messages = null,
        int $maxBotHops = 0,
        string $table = AgentRoutesSchema::ROUTES_TABLE,
    ): self {
        return new self(
            pdo: null,
            table: $table,
            maxBotHops: $maxBotHops,
            transactions: $transactions,
            spaces: $spaces,
            actors: $actors,
            scope: $scope,
            inbox: $inbox,
            selection: $selection,
            messages: $messages,
        );
    }

    public static function fromPdo(
        PDO $pdo,
        string $table = AgentRoutesSchema::ROUTES_TABLE,
        int $maxBotHops = 0,
        ?ActorDirectory $actors = null,
        ?BridgeScope $scope = null,
        ?IncomingInbox $inbox = null,
        ?IncomingSelection $selection = null,
        ?MessageSnapshotReader $messages = null,
    ): self {
        return new self(
            pdo: $pdo,
            table: $table,
            maxBotHops: $maxBotHops,
            actors: $actors,
            scope: $scope,
            inbox: $inbox,
            selection: $selection,
            messages: $messages,
        );
    }

    public static function inMemory(
        int $maxBotHops = 0,
        ?ActorDirectory $actors = null,
        ?BridgeScope $scope = null,
        ?IncomingInbox $inbox = null,
        ?IncomingSelection $selection = null,
        ?MessageSnapshotReader $messages = null,
    ): self {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        AgentRoutesSchema::installOnPdo($pdo);

        return new self(
            pdo: $pdo,
            table: AgentRoutesSchema::ROUTES_TABLE,
            maxBotHops: $maxBotHops,
            actors: $actors,
            scope: $scope,
            inbox: $inbox,
            selection: $selection,
            messages: $messages,
        );
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function actors(): ?ActorDirectory
    {
        return $this->actors;
    }

    public function assign(string $botId, string $channelId, string $route, ?SpaceId $space = null): void
    {
        if (! $this->configured) {
            throw new LogicException('AgentRouteGuard is not configured with durable storage.');
        }

        if (trim($botId) === '' || trim($channelId) === '') {
            throw new InvalidArgumentException('bot_id and channel_id must be non-empty.');
        }

        if (! in_array($route, self::ALLOWED_ROUTES, true)) {
            throw new InvalidArgumentException("Unsupported route [{$route}]; expected 'outbox' or 'capture'.");
        }

        if ($this->transactions instanceof SpaceTransactions && $this->spaces instanceof SpaceDefinitions) {
            if (! $space instanceof SpaceId) {
                throw new InvalidArgumentException('SpaceId is required when assigning routes on a space-backed AgentRouteGuard.');
            }

            $resolvedSpace = $this->scope instanceof BridgeScope ? $this->scope->canonical($space) : $space;
            $connection = $this->transactions->connection($space);
            $table = $this->spaces->get($resolvedSpace)->table($this->table);

            $connection->table($table)->upsert(
                [['bot_id' => $botId, 'channel_id' => $channelId, 'route' => $route]],
                ['bot_id', 'channel_id'],
                ['route'],
            );

            return;
        }

        assert($this->pdo instanceof PDO);

        $sql = sprintf(
            'INSERT INTO %s (bot_id, channel_id, route) VALUES (:bot_id, :channel_id, :route)'
            .' ON CONFLICT (bot_id, channel_id) DO UPDATE SET route = EXCLUDED.route',
            $this->table,
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':bot_id' => $botId,
            ':channel_id' => $channelId,
            ':route' => $route,
        ]);
    }

    public function remove(string $botId, string $channelId, ?SpaceId $space = null): void
    {
        if (! $this->configured) {
            throw new LogicException('AgentRouteGuard is not configured with durable storage.');
        }

        if ($this->transactions instanceof SpaceTransactions && $this->spaces instanceof SpaceDefinitions) {
            if (! $space instanceof SpaceId) {
                throw new InvalidArgumentException('SpaceId is required when removing routes on a space-backed AgentRouteGuard.');
            }

            $resolvedSpace = $this->scope instanceof BridgeScope ? $this->scope->canonical($space) : $space;
            $connection = $this->transactions->connection($space);
            $table = $this->spaces->get($resolvedSpace)->table($this->table);

            $connection->table($table)
                ->where('bot_id', $botId)
                ->where('channel_id', $channelId)
                ->delete();

            return;
        }

        assert($this->pdo instanceof PDO);

        $stmt = $this->pdo->prepare(sprintf(
            'DELETE FROM %s WHERE bot_id = :bot_id AND channel_id = :channel_id',
            $this->table,
        ));
        $stmt->execute([
            ':bot_id' => $botId,
            ':channel_id' => $channelId,
        ]);
    }

    public function routeFor(string $botId, string $channelId, ?SpaceId $space = null): ?string
    {
        if (! $this->configured) {
            return null;
        }

        if ($this->transactions instanceof SpaceTransactions && $this->spaces instanceof SpaceDefinitions) {
            if (! $space instanceof SpaceId) {
                return null;
            }

            try {
                $resolvedSpace = $this->scope instanceof BridgeScope ? $this->scope->canonical($space) : $space;
                $connection = $this->transactions->connection($space);
                $table = $this->spaces->get($resolvedSpace)->table($this->table);

                $route = $connection->table($table)
                    ->where('bot_id', $botId)
                    ->where('channel_id', $channelId)
                    ->value('route');

                return is_string($route) ? $route : null;
            } catch (Throwable) {
                // Fail closed when the route table is unavailable or unmigrated.
                return null;
            }
        }

        assert($this->pdo instanceof PDO);

        $stmt = $this->pdo->prepare(sprintf(
            'SELECT route FROM %s WHERE bot_id = :bot_id AND channel_id = :channel_id LIMIT 1',
            $this->table,
        ));
        $stmt->execute([
            ':bot_id' => $botId,
            ':channel_id' => $channelId,
        ]);

        $route = $stmt->fetchColumn();

        return is_string($route) ? $route : null;
    }

    public function allows(string $botId, string $channelId, string $expectedRoute, ?SpaceId $space = null): bool
    {
        if (! $this->configured || ! in_array($expectedRoute, self::ALLOWED_ROUTES, true)) {
            return false;
        }

        return $this->routeFor($botId, $channelId, $space) === $expectedRoute;
    }

    public function allowsOutbox(string $botId, string $channelId, ?SpaceId $space = null): bool
    {
        return $this->allows($botId, $channelId, self::ROUTE_OUTBOX, $space);
    }

    public function allowsCapture(string $botId, string $channelId, ?SpaceId $space = null): bool
    {
        return $this->allows($botId, $channelId, self::ROUTE_CAPTURE, $space);
    }

    public function maxBotHops(): int
    {
        return $this->maxBotHops;
    }

    /**
     * Derive trigger_key strictly from the Chatom message UUID (never an outbox event ID).
     */
    public static function triggerKeyFromMessageUuid(string $messageUuid): string
    {
        $trimmed = trim($messageUuid);

        if ($trimmed === '' || $trimmed !== $messageUuid) {
            throw new BridgeFailure('TRIGGER_KEY_INVALID');
        }

        return $messageUuid;
    }

    /**
     * Derive an explicit regeneration trigger_key strictly anchored to `chatom_message_uuid`.
     */
    public static function regenerateTriggerKey(string $messageUuid, string $commandId): string
    {
        $canonicalUuid = self::triggerKeyFromMessageUuid($messageUuid);
        $trimmedCommand = trim($commandId);

        if ($trimmedCommand === '' || $trimmedCommand !== $commandId) {
            throw new BridgeFailure('TRIGGER_KEY_INVALID');
        }

        return $canonicalUuid.':regen:'.Shape::id($trimmedCommand);
    }

    public static function isKnownBotActor(ActorRef $actor, ?ActorKind $kind = null): bool
    {
        return $kind === ActorKind::Agent || in_array($actor->type, self::BOT_ACTOR_TYPES, true);
    }

    /**
     * Resolve authoritative actor kind via {@see ActorDirectory::kindOf()} when bound.
     * Unknown or unregistered actor providers fail closed as {@see ActorKind::Agent}.
     */
    public function resolveActorKind(ActorRef $actor, ?ActorKind $fallbackKind = null): ?ActorKind
    {
        if ($this->actors instanceof ActorDirectory) {
            try {
                return $this->actors->kindOf($actor);
            } catch (Throwable) {
                return ActorKind::Agent;
            }
        }

        return $fallbackKind;
    }

    public function isBotActor(ActorRef $actor, ?ActorKind $kind = null): bool
    {
        $resolvedKind = $this->resolveActorKind($actor, $kind);

        return $resolvedKind === ActorKind::Agent || in_array($actor->type, $this->botActorTypes, true);
    }

    public function shouldIgnoreBotMessage(ActorRef $sender, ?ActorKind $senderKind = null, int $botHops = 0): bool
    {
        if ($this->isBotActor($sender, $senderKind)) {
            return true;
        }

        return $botHops > $this->maxBotHops;
    }

    /**
     * Read trusted `chatom.agent.depth` from message extra_data or the authoritative messages table.
     *
     * @param  array<string, mixed>|null  $extraData
     */
    public function resolveAgentDepth(SpaceId $space, MessageId $messageId, ?array $extraData = null): int
    {
        $depth = 0;

        if ($extraData !== null) {
            $raw = $extraData['chatom.agent.depth'] ?? null;
            if (is_int($raw) && $raw > $depth) {
                $depth = $raw;
            }
        }

        if ($this->transactions instanceof SpaceTransactions && $this->spaces instanceof SpaceDefinitions) {
            try {
                $connection = $this->transactions->connection($space);
                $messagesTable = $this->spaces->get($space)->table('messages');
                $rawExtra = $connection->table($messagesTable)
                    ->where('id', $messageId->value)
                    ->value('extra_data');

                if (is_string($rawExtra) && $rawExtra !== '') {
                    $decoded = json_decode($rawExtra, true, flags: JSON_THROW_ON_ERROR);
                    if (is_array($decoded) && is_int($decoded['chatom.agent.depth'] ?? null)) {
                        $depth = max($depth, $decoded['chatom.agent.depth']);
                    }
                } elseif (is_array($rawExtra) && is_int($rawExtra['chatom.agent.depth'] ?? null)) {
                    $depth = max($depth, $rawExtra['chatom.agent.depth']);
                }
            } catch (Throwable) {
                // Keep previously discovered depth; non-space or unmigrated tests stay deterministic.
            }
        }

        return max(0, $depth);
    }

    /**
     * CaptureAgentInvocations TriggerPolicy seam: permits only `route === 'capture'`,
     * fails closed when unconfigured or unassigned, suppresses bot messages / hop loops,
     * hidden messages, and edits.
     */
    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        return $this->captureTriggerKey($trigger) !== null;
    }

    /**
     * DurableAgentHandler seam: admits a captured invocation into the exact same
     * canonical {@see IncomingInput} / {@see IncomingInbox} turn boundary as {@see IncomingConsumer},
     * using `trigger_key = chatom_message_uuid`.
     */
    public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void
    {
        if (! $this->allowsCapture($invocation->agent->id, $invocation->channel->value, $invocation->space)) {
            return;
        }

        $senderKind = $this->resolveActorKind($invocation->message->sender);
        $depth = max($invocation->depth, $this->resolveAgentDepth($invocation->space, $invocation->message->id));

        if ($this->shouldIgnoreBotMessage($invocation->message->sender, $senderKind, $depth)) {
            return;
        }

        if ($this->messages instanceof MessageSnapshotReader) {
            $snapshot = $this->messages->find($invocation->space, $invocation->message->id);
            if (! $snapshot instanceof MessageSnapshot
                || $snapshot->channel->value !== $invocation->channel->value
                || $snapshot->type !== MessageType::Regular
                || $snapshot->status->isHiddenFromStream()
                || $snapshot->editedAt !== null) {
                return;
            }
        }

        if (! $this->inbox instanceof IncomingInbox) {
            return;
        }

        $input = $this->incomingInputFromInvocation($invocation);
        $this->inbox->accept($input);
    }

    /**
     * Build the canonical {@see IncomingInput} for a captured invocation so both `outbox` and
     * `capture` paths converge on the identical `trigger_key = chatom_message_uuid` and admission key.
     */
    public function incomingInputFromInvocation(AgentInvocation $invocation, ?string $policyRevision = null): IncomingInput
    {
        $origin = $invocation->space;
        $canonicalSpace = $this->scope instanceof BridgeScope ? $this->scope->canonical($origin) : $origin;
        $tenant = $this->scope instanceof BridgeScope ? $this->scope->tenant() : $invocation->tenant?->value;
        $source = SourceReference::fromArray([
            'owner' => 'chatom',
            'id' => $invocation->message->id->value,
            'channel_id' => $invocation->channel->value,
        ]);

        $resolvedPolicyRevision = $policyRevision;
        if ($resolvedPolicyRevision === null && $this->selection instanceof IncomingSelection && $this->messages instanceof MessageSnapshotReader) {
            $snapshot = $this->messages->find($origin, $invocation->message->id);
            if ($snapshot instanceof MessageSnapshot) {
                foreach ($this->selection->targets($origin, $snapshot) as $target) {
                    if ($target->assistant === $invocation->agent->id) {
                        $resolvedPolicyRevision = $target->policyRevision;

                        break;
                    }
                }
            }
        }

        $target = new IncomingTarget(
            $invocation->agent->id,
            $resolvedPolicyRevision ?? 'capture.v'.$invocation->handlerVersion,
        );

        return new IncomingInput(
            tenant: $tenant,
            origin: $origin,
            space: $canonicalSpace,
            eventId: 'capture:'.$invocation->invocationKey,
            family: 'message.created',
            source: $source,
            revision: $invocation->message->revision,
            target: $target,
            triggerKey: self::triggerKeyFromMessageUuid($invocation->message->id->value),
        );
    }

    /**
     * Evaluate a CaptureAgentInvocations trigger and return its canonical trigger_key
     * (strictly `chatom_message_uuid`), or null when this path must be a no-op.
     */
    public function captureTriggerKey(
        AgentTrigger $trigger,
        bool $explicitRegenerate = false,
        ?string $regenerateCommandId = null,
    ): ?string {
        if ($trigger->message->status->isHiddenFromStream()) {
            return null;
        }

        $eventFamily = $trigger->message->editedAt !== null ? 'message.edit' : 'message.created';
        $depth = max($trigger->depth, $this->resolveAgentDepth($trigger->space, $trigger->message->id, $trigger->message->extraData));

        return $this->evaluateTrigger(
            botId: $trigger->agent->id,
            channelId: $trigger->channel->value,
            route: self::ROUTE_CAPTURE,
            eventFamily: $eventFamily,
            messageUuid: $trigger->message->id->value,
            sender: $trigger->message->sender,
            senderKind: $trigger->message->senderKind,
            botHops: $depth,
            explicitRegenerate: $explicitRegenerate,
            regenerateCommandId: $regenerateCommandId,
            space: $trigger->space,
        );
    }

    /**
     * Unified single-trigger evaluator shared by both `outbox` (IncomingConsumer)
     * and `capture` (CaptureAgentInvocations) routes.
     *
     * Returns the canonical `trigger_key` (derived strictly from `chatom_message_uuid`)
     * when admitted, or null (no-op).
     */
    public function evaluateTrigger(
        string $botId,
        string $channelId,
        string $route,
        string $eventFamily,
        string $messageUuid,
        ActorRef $sender,
        ?ActorKind $senderKind = null,
        int $botHops = 0,
        bool $explicitRegenerate = false,
        ?string $regenerateCommandId = null,
        ?SpaceId $space = null,
    ): ?string {
        if (! $this->allows($botId, $channelId, $route, $space)) {
            return null;
        }

        if ($this->shouldIgnoreBotMessage($sender, $senderKind, $botHops)) {
            return null;
        }

        if (in_array($eventFamily, ['message.edit', 'message.updated'], true)) {
            if (! $explicitRegenerate || $regenerateCommandId === null || trim($regenerateCommandId) === '') {
                return null;
            }

            return self::regenerateTriggerKey($messageUuid, $regenerateCommandId);
        }

        if (! in_array($eventFamily, ['message.created', 'message.restored'], true)) {
            return null;
        }

        return self::triggerKeyFromMessageUuid($messageUuid);
    }
}
