<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Data\InboxAcceptance;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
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

    private readonly ?SourceLifecycle $lifecycle;

    private readonly ?BridgeAccess $access;

    private readonly string $table;

    private readonly string $bindingsTable;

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
        ?SourceLifecycle $lifecycle = null,
        ?BridgeAccess $access = null,
        string $bindingsTable = AgentRoutesSchema::CAPTURE_BINDINGS_TABLE,
    ) {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException('Invalid agent_routes table identifier.');
        }

        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $bindingsTable) !== 1) {
            throw new InvalidArgumentException('Invalid agent_capture_bindings table identifier.');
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
        $this->lifecycle = $lifecycle;
        $this->access = $access;
        $this->table = $table;
        $this->bindingsTable = $bindingsTable;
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
        ?SourceLifecycle $lifecycle = null,
        ?BridgeAccess $access = null,
        string $bindingsTable = AgentRoutesSchema::CAPTURE_BINDINGS_TABLE,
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
            lifecycle: $lifecycle,
            access: $access,
            bindingsTable: $bindingsTable,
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
        ?SourceLifecycle $lifecycle = null,
        ?BridgeAccess $access = null,
        string $bindingsTable = AgentRoutesSchema::CAPTURE_BINDINGS_TABLE,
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
            lifecycle: $lifecycle,
            access: $access,
            bindingsTable: $bindingsTable,
        );
    }

    public static function inMemory(
        int $maxBotHops = 0,
        ?ActorDirectory $actors = null,
        ?BridgeScope $scope = null,
        ?IncomingInbox $inbox = null,
        ?IncomingSelection $selection = null,
        ?MessageSnapshotReader $messages = null,
        ?SourceLifecycle $lifecycle = null,
        ?BridgeAccess $access = null,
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
            lifecycle: $lifecycle,
            access: $access,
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
                // Propagate storage failures as retryable, content-free BridgeFailure so durable handlers never ack undelivered work.
                throw new BridgeFailure('ROUTE_STORE_UNAVAILABLE');
            }
        }

        assert($this->pdo instanceof PDO);

        try {
            $stmt = $this->pdo->prepare(sprintf(
                'SELECT route FROM %s WHERE bot_id = :bot_id AND channel_id = :channel_id LIMIT 1',
                $this->table,
            ));
            if ($stmt === false || ! $stmt->execute([
                ':bot_id' => $botId,
                ':channel_id' => $channelId,
            ])) {
                throw new BridgeFailure('ROUTE_STORE_UNAVAILABLE');
            }

            $route = $stmt->fetchColumn();

            return is_string($route) ? $route : null;
        } catch (BridgeFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new BridgeFailure('ROUTE_STORE_UNAVAILABLE');
        }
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
     * Validate an explicit regeneration command while preserving canonical `trigger_key = chatom_message_uuid`.
     */
    public static function regenerateTriggerKey(string $messageUuid, string $commandId): string
    {
        $canonicalUuid = self::triggerKeyFromMessageUuid($messageUuid);
        $trimmedCommand = trim($commandId);

        if ($trimmedCommand === '' || $trimmedCommand !== $commandId) {
            throw new BridgeFailure('TRIGGER_KEY_INVALID');
        }

        Shape::id($trimmedCommand);

        return $canonicalUuid;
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
     * Authoritative bot-sender and trusted-depth suppression check shared across outbox staging,
     * v2 delivery handling, and capture evaluation. Unknown actor providers fail closed.
     */
    public function isSourceSuppressedByBotPolicy(
        SpaceId $origin,
        MessageSnapshot $message,
        ?ActorDirectory $actors = null,
        int $extraDepth = 0,
        ?int $maxBotHopsOverride = null,
    ): bool {
        $directory = $actors ?? $this->actors;
        if (! $directory instanceof ActorDirectory) {
            return true;
        }

        try {
            $senderKind = $directory->kindOf($message->sender);
        } catch (Throwable) {
            return true;
        }

        if ($senderKind === ActorKind::Agent) {
            return true;
        }

        $trustedDepth = $this->resolveAgentDepth($origin, $message->id);
        $botHops = max($trustedDepth, $extraDepth);

        if ($this->shouldIgnoreBotMessage($message->sender, $senderKind, $botHops)) {
            return true;
        }

        $limit = $maxBotHopsOverride ?? $this->maxBotHops;

        return $botHops > $limit;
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
                    if ($decoded === null) {
                        return max(0, $depth);
                    }
                    if (! is_array($decoded)) {
                        throw new BridgeFailure('BOT_DEPTH_STORE_UNAVAILABLE');
                    }
                    if (array_key_exists('chatom.agent.depth', $decoded) && $decoded['chatom.agent.depth'] !== null) {
                        if (! is_int($decoded['chatom.agent.depth'])) {
                            throw new BridgeFailure('BOT_DEPTH_STORE_UNAVAILABLE');
                        }
                        $depth = max($depth, $decoded['chatom.agent.depth']);
                    }
                } elseif (is_array($rawExtra)) {
                    if (array_key_exists('chatom.agent.depth', $rawExtra) && $rawExtra['chatom.agent.depth'] !== null) {
                        if (! is_int($rawExtra['chatom.agent.depth'])) {
                            throw new BridgeFailure('BOT_DEPTH_STORE_UNAVAILABLE');
                        }
                        $depth = max($depth, $rawExtra['chatom.agent.depth']);
                    }
                } elseif ($rawExtra !== null && $rawExtra !== '') {
                    throw new BridgeFailure('BOT_DEPTH_STORE_UNAVAILABLE');
                }
            } catch (BridgeFailure $failure) {
                throw $failure;
            } catch (Throwable) {
                // Propagate authoritative depth-read failures as retryable, content-free BridgeFailure
                // so a storage outage never degrades a depth-exceeded message to depth 0.
                throw new BridgeFailure('BOT_DEPTH_STORE_UNAVAILABLE');
            }
        }

        return max(0, $depth);
    }

    /**
     * Persist the immutable capture-time recipient and policy_revision binding inside the
     * source transaction so delivery retries never reselect routing policy.
     */
    public function recordCaptureBinding(
        SpaceId $space,
        string $botId,
        string $channelId,
        string $messageId,
        int $sourceRevision,
        string $policyRevision,
    ): void {
        if (! $this->configured) {
            throw new LogicException('AgentRouteGuard is not configured with durable storage.');
        }

        if (trim($botId) === '' || trim($channelId) === '' || trim($messageId) === '' || trim($policyRevision) === '' || $sourceRevision < 1) {
            throw new InvalidArgumentException('Capture binding fields must be valid non-empty identifiers with positive sourceRevision.');
        }

        if ($this->transactions instanceof SpaceTransactions && $this->spaces instanceof SpaceDefinitions) {
            $connection = $this->transactions->connection($space);
            if ($connection->transactionLevel() < 1) {
                throw new LogicException('SOURCE_TRANSACTION_REQUIRED');
            }

            $resolvedSpace = $this->scope instanceof BridgeScope ? $this->scope->canonical($space) : $space;
            $table = $this->spaces->get($resolvedSpace)->table($this->bindingsTable);

            $inserted = $connection->table($table)->insertOrIgnore([
                'bot_id' => $botId,
                'channel_id' => $channelId,
                'message_id' => $messageId,
                'source_revision' => $sourceRevision,
                'policy_revision' => $policyRevision,
            ]);

            if ($inserted === 0) {
                $existing = $this->findCaptureBinding($space, $botId, $channelId, $messageId);
                if ($existing === null
                    || $existing['source_revision'] !== $sourceRevision
                    || $existing['policy_revision'] !== $policyRevision) {
                    throw new BridgeFailure('CAPTURE_BINDING_CONFLICT');
                }
            }

            return;
        }

        assert($this->pdo instanceof PDO);

        $stmt = $this->pdo->prepare(sprintf(
            'INSERT INTO %s (bot_id, channel_id, message_id, source_revision, policy_revision)'
            .' VALUES (:bot_id, :channel_id, :message_id, :source_revision, :policy_revision)'
            .' ON CONFLICT (bot_id, channel_id, message_id) DO NOTHING',
            $this->bindingsTable,
        ));
        $stmt->execute([
            ':bot_id' => $botId,
            ':channel_id' => $channelId,
            ':message_id' => $messageId,
            ':source_revision' => $sourceRevision,
            ':policy_revision' => $policyRevision,
        ]);

        if ($stmt->rowCount() === 0) {
            $existing = $this->findCaptureBinding($space, $botId, $channelId, $messageId);
            if ($existing === null
                || $existing['source_revision'] !== $sourceRevision
                || $existing['policy_revision'] !== $policyRevision) {
                throw new BridgeFailure('CAPTURE_BINDING_CONFLICT');
            }
        }
    }

    /**
     * Read the immutable commit-time capture binding for (bot_id, channel_id, message_id).
     *
     * @return array{source_revision: int, policy_revision: string}|null
     */
    public function findCaptureBinding(SpaceId $space, string $botId, string $channelId, string $messageId): ?array
    {
        if (! $this->configured) {
            return null;
        }

        if ($this->transactions instanceof SpaceTransactions && $this->spaces instanceof SpaceDefinitions) {
            try {
                $resolvedSpace = $this->scope instanceof BridgeScope ? $this->scope->canonical($space) : $space;
                $connection = $this->transactions->connection($space);
                $table = $this->spaces->get($resolvedSpace)->table($this->bindingsTable);

                $row = $connection->table($table)
                    ->where('bot_id', $botId)
                    ->where('channel_id', $channelId)
                    ->where('message_id', $messageId)
                    ->first(['source_revision', 'policy_revision']);

                if ($row === null) {
                    return null;
                }

                return [
                    'source_revision' => (int) $row->source_revision,
                    'policy_revision' => (string) $row->policy_revision,
                ];
            } catch (Throwable) {
                // Propagate storage failures as retryable, content-free BridgeFailure so durable capture never drops work.
                throw new BridgeFailure('CAPTURE_BINDING_STORE_UNAVAILABLE');
            }
        }

        assert($this->pdo instanceof PDO);

        try {
            $stmt = $this->pdo->prepare(sprintf(
                'SELECT source_revision, policy_revision FROM %s WHERE bot_id = :bot_id AND channel_id = :channel_id AND message_id = :message_id LIMIT 1',
                $this->bindingsTable,
            ));
            if ($stmt === false || ! $stmt->execute([
                ':bot_id' => $botId,
                ':channel_id' => $channelId,
                ':message_id' => $messageId,
            ])) {
                throw new BridgeFailure('CAPTURE_BINDING_STORE_UNAVAILABLE');
            }
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (! is_array($row)) {
                return null;
            }

            return [
                'source_revision' => (int) $row['source_revision'],
                'policy_revision' => (string) $row['policy_revision'],
            ];
        } catch (BridgeFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new BridgeFailure('CAPTURE_BINDING_STORE_UNAVAILABLE');
        }
    }

    /**
     * CaptureAgentInvocations TriggerPolicy seam: permits only `route === 'capture'`,
     * fails closed when unconfigured or unassigned, suppresses bot messages / hop loops,
     * hidden messages, and edits, and in the source transaction verifies commit-time
     * selection, admits SourceLifecycle, and persists the immutable capture policy binding.
     */
    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        if ($this->captureTriggerKey($trigger) === null) {
            return false;
        }

        $origin = $trigger->space;
        $botId = $trigger->agent->id;
        $channelId = $trigger->channel->value;
        $messageId = $trigger->message->id->value;
        $revision = $trigger->message->revision;

        $existing = $this->findCaptureBinding($origin, $botId, $channelId, $messageId);
        if ($existing !== null) {
            return $existing['source_revision'] === $revision;
        }

        if ($this->selection instanceof IncomingSelection) {
            if (! $this->messages instanceof MessageSnapshotReader
                || ($this->inbox instanceof IncomingInbox && ! ($this->lifecycle instanceof SourceLifecycle))) {
                return false;
            }

            $snapshot = $this->messages->find($origin, $trigger->message->id);
            if (! $snapshot instanceof MessageSnapshot
                || $snapshot->channel->value !== $channelId
                || $snapshot->revision !== $revision
                || $snapshot->type !== MessageType::Regular
                || $snapshot->status->isHiddenFromStream()
                || $snapshot->editedAt !== null) {
                return false;
            }

            $matchedTarget = null;
            foreach ($this->selection->targets($origin, $snapshot) as $target) {
                if ($target->assistant === $botId) {
                    $matchedTarget = $target;

                    break;
                }
            }

            if (! $matchedTarget instanceof IncomingTarget) {
                return false;
            }

            if ($this->lifecycle instanceof SourceLifecycle) {
                $source = SourceReference::fromArray([
                    'owner' => 'chatom',
                    'id' => $messageId,
                    'channel_id' => $channelId,
                ]);
                if (! $this->lifecycle->admit($origin, $source, $revision)) {
                    $tenant = $this->scope instanceof BridgeScope ? $this->scope->tenant() : null;
                    try {
                        $this->lifecycle->assertOpen($tenant, $origin, $source, $revision);
                    } catch (BridgeFailure) {
                        return false;
                    }
                }
            }

            $this->recordCaptureBinding(
                space: $origin,
                botId: $botId,
                channelId: $channelId,
                messageId: $messageId,
                sourceRevision: $revision,
                policyRevision: $matchedTarget->policyRevision,
            );

            return true;
        }

        // Fail closed when an inbox is wired without commit-time selection; allow pure policy unit guards.
        return ! ($this->inbox instanceof IncomingInbox);
    }

    /**
     * DurableAgentHandler seam: admits a captured invocation into the exact same
     * canonical {@see IncomingInput} / {@see IncomingInbox} turn boundary as {@see IncomingConsumer},
     * using the immutable commit-time capture binding, validating current source authorization
     * and lifecycle admission, and verifying the returned {@see InboxAcceptance}.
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

        if (! $this->inbox instanceof IncomingInbox) {
            return;
        }

        $origin = $invocation->space;
        $botId = $invocation->agent->id;
        $channelId = $invocation->channel->value;
        $messageId = $invocation->message->id->value;
        $revision = $invocation->message->revision;

        // Require the immutable commit-time binding; never reselect policy or admit unselected assistants.
        $binding = $this->findCaptureBinding($origin, $botId, $channelId, $messageId);
        if ($binding === null || $binding['source_revision'] !== $revision) {
            return;
        }

        $canonicalSpace = $this->scope instanceof BridgeScope ? $this->scope->canonical($origin) : $origin;
        $tenant = $this->scope instanceof BridgeScope ? $this->scope->tenant() : $invocation->tenant?->value;
        $source = SourceReference::fromArray([
            'owner' => 'chatom',
            'id' => $messageId,
            'channel_id' => $channelId,
        ]);

        // Validate current source authorization, lifecycle admission, and exact revision before inbox acceptance.
        if ($this->access instanceof BridgeAccess) {
            try {
                $this->access->assertSource($tenant, $origin, $canonicalSpace, $botId, $source, $revision);
            } catch (BridgeFailure $failure) {
                if (in_array($failure->reason, ['SOURCE_UNAVAILABLE', 'SOURCE_SUPERSEDED', 'ASSISTANT_UNAVAILABLE', 'BRIDGE_SCOPE_CHANGED'], true)) {
                    return;
                }

                throw $failure;
            }
        } elseif ($this->lifecycle instanceof SourceLifecycle) {
            try {
                $this->lifecycle->assertOpen($tenant, $origin, $source, $revision);
            } catch (BridgeFailure $failure) {
                if (in_array($failure->reason, ['SOURCE_SUPERSEDED', 'BRIDGE_SCOPE_CHANGED'], true)) {
                    return;
                }

                throw $failure;
            }
        } else {
            return;
        }

        if ($this->messages instanceof MessageSnapshotReader) {
            $snapshot = $this->messages->find($origin, $invocation->message->id);
            if (! $snapshot instanceof MessageSnapshot
                || $snapshot->channel->value !== $channelId
                || $snapshot->revision !== $revision
                || $snapshot->type !== MessageType::Regular
                || $snapshot->status->isHiddenFromStream()
                || $snapshot->editedAt !== null) {
                return;
            }
        }

        $input = $this->incomingInputFromInvocation($invocation, $binding['policy_revision']);
        $accepted = $this->inbox->accept($input);

        if ($accepted->key !== $input->key()
            || ! hash_equals($input->hash(), $accepted->hash)
            || $accepted->receiptRef === ''
            || $accepted->turnRef === '') {
            throw new BridgeFailure('OWNER_ACK_INVALID');
        }
    }

    /**
     * Build the canonical {@see IncomingInput} for a captured invocation using the immutable
     * commit-time policy revision so both `outbox` and `capture` paths converge on the identical
     * `trigger_key = chatom_message_uuid`, admission key, and payload hash.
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
        if ($resolvedPolicyRevision === null) {
            $binding = $this->findCaptureBinding(
                $origin,
                $invocation->agent->id,
                $invocation->channel->value,
                $invocation->message->id->value,
            );
            if ($binding === null || $binding['source_revision'] !== $invocation->message->revision) {
                throw new BridgeFailure('CAPTURE_BINDING_MISSING');
            }
            $resolvedPolicyRevision = $binding['policy_revision'];
        }

        $target = new IncomingTarget(
            $invocation->agent->id,
            $resolvedPolicyRevision,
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
            version: IncomingInput::VERSION_CURRENT,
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

            $trimmedCommand = trim($regenerateCommandId);
            if ($trimmedCommand !== $regenerateCommandId) {
                throw new BridgeFailure('TRIGGER_KEY_INVALID');
            }
            Shape::id($trimmedCommand);

            return self::triggerKeyFromMessageUuid($messageUuid);
        }

        if (! in_array($eventFamily, ['message.created', 'message.restored'], true)) {
            return null;
        }

        return self::triggerKeyFromMessageUuid($messageUuid);
    }
}
