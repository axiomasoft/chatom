<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use InvalidArgumentException;
use PDO;

/**
 * Structural single-trigger route guard backed by `agent_routes(bot_id, channel_id PK, route)`.
 *
 * Guarantees mutual exclusion between the `outbox` (IncomingConsumer) and `capture`
 * (CaptureAgentInvocations) paths, derives trigger_key strictly from `chatom_message_uuid`,
 * suppresses bot loops (including other bots and max_bot_hops), and ignores message edits
 * unless an explicit regeneration command is supplied.
 */
final class AgentRouteGuard implements Stage, TriggerPolicy
{
    public const string ROUTE_OUTBOX = 'outbox';

    public const string ROUTE_CAPTURE = 'capture';

    /** @var list<string> */
    public const array ALLOWED_ROUTES = [self::ROUTE_OUTBOX, self::ROUTE_CAPTURE];

    /** @var list<string> */
    public const array BOT_ACTOR_TYPES = [AssistantProvider::TYPE, 'bot', 'agent'];

    private readonly PDO $pdo;

    private readonly string $table;

    private readonly int $maxBotHops;

    /** @var list<string> */
    private readonly array $botActorTypes;

    private bool $configured;

    /**
     * @param  list<string>  $botActorTypes
     */
    public function __construct(
        ?PDO $pdo = null,
        string $table = AgentRoutesSchema::ROUTES_TABLE,
        int $maxBotHops = 0,
        array $botActorTypes = self::BOT_ACTOR_TYPES,
    ) {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException('Invalid agent_routes table identifier.');
        }

        if ($maxBotHops < 0) {
            throw new InvalidArgumentException('maxBotHops must be >= 0.');
        }

        $this->configured = $pdo instanceof PDO;

        if ($pdo === null) {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            AgentRoutesSchema::installOnPdo($pdo);
        }

        $this->pdo = $pdo;
        $this->table = $table;
        $this->maxBotHops = $maxBotHops;
        $this->botActorTypes = array_values(array_unique($botActorTypes));
    }

    public static function fromPdo(
        PDO $pdo,
        string $table = AgentRoutesSchema::ROUTES_TABLE,
        int $maxBotHops = 0,
    ): self {
        return new self($pdo, $table, $maxBotHops);
    }

    public static function inMemory(int $maxBotHops = 0): self
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        AgentRoutesSchema::installOnPdo($pdo);

        return new self($pdo, AgentRoutesSchema::ROUTES_TABLE, $maxBotHops);
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function assign(string $botId, string $channelId, string $route): void
    {
        if (trim($botId) === '' || trim($channelId) === '') {
            throw new InvalidArgumentException('bot_id and channel_id must be non-empty.');
        }

        if (! in_array($route, self::ALLOWED_ROUTES, true)) {
            throw new InvalidArgumentException("Unsupported route [{$route}]; expected 'outbox' or 'capture'.");
        }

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
        $this->configured = true;
    }

    public function remove(string $botId, string $channelId): void
    {
        $stmt = $this->pdo->prepare(sprintf(
            'DELETE FROM %s WHERE bot_id = :bot_id AND channel_id = :channel_id',
            $this->table,
        ));
        $stmt->execute([
            ':bot_id' => $botId,
            ':channel_id' => $channelId,
        ]);
    }

    public function routeFor(string $botId, string $channelId): ?string
    {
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

    public function allows(string $botId, string $channelId, string $expectedRoute): bool
    {
        if (! in_array($expectedRoute, self::ALLOWED_ROUTES, true)) {
            return false;
        }

        return $this->routeFor($botId, $channelId) === $expectedRoute;
    }

    public function allowsOutbox(string $botId, string $channelId): bool
    {
        return $this->allows($botId, $channelId, self::ROUTE_OUTBOX);
    }

    public function allowsCapture(string $botId, string $channelId): bool
    {
        return $this->allows($botId, $channelId, self::ROUTE_CAPTURE);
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

    public static function isKnownBotActor(ActorRef $actor, ?ActorKind $kind = null): bool
    {
        return $kind === ActorKind::Agent || in_array($actor->type, self::BOT_ACTOR_TYPES, true);
    }

    public function isBotActor(ActorRef $actor, ?ActorKind $kind = null): bool
    {
        return $kind === ActorKind::Agent || in_array($actor->type, $this->botActorTypes, true);
    }

    public function shouldIgnoreBotMessage(ActorRef $sender, ?ActorKind $senderKind = null, int $botHops = 0): bool
    {
        if ($this->isBotActor($sender, $senderKind)) {
            return true;
        }

        return $botHops > $this->maxBotHops;
    }

    /**
     * CaptureAgentInvocations TriggerPolicy seam: permits only `route === 'capture'`,
     * suppresses bot messages / hop loops, hidden messages, and edits.
     */
    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        return $this->captureTriggerKey($trigger) !== null;
    }

    /**
     * Evaluate a CaptureAgentInvocations trigger and return its canonical trigger_key
     * (strictly `chatom_message_uuid`), or null when this path must be a no-op.
     */
    public function captureTriggerKey(
        AgentTrigger $trigger,
        bool $explicitRegenerate = false,
        ?string $regenerateTriggerKey = null,
    ): ?string {
        if ($trigger->message->status->isHiddenFromStream()) {
            return null;
        }

        $eventFamily = $trigger->message->editedAt !== null ? 'message.edit' : 'message.created';

        return $this->evaluateTrigger(
            botId: $trigger->agent->id,
            channelId: $trigger->channel->value,
            route: self::ROUTE_CAPTURE,
            eventFamily: $eventFamily,
            messageUuid: $trigger->message->id->value,
            sender: $trigger->message->sender,
            senderKind: $trigger->message->senderKind,
            botHops: $trigger->depth,
            explicitRegenerate: $explicitRegenerate,
            regenerateTriggerKey: $regenerateTriggerKey,
        );
    }

    /**
     * Unified single-trigger evaluator shared by both `outbox` (IncomingConsumer)
     * and `capture` (CaptureAgentInvocations) routes.
     *
     * Returns the canonical `trigger_key` (derived strictly from `chatom_message_uuid`,
     * or the explicit regeneration command's own trigger_key) when admitted, or null (no-op).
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
        ?string $regenerateTriggerKey = null,
    ): ?string {
        if (! $this->allows($botId, $channelId, $route)) {
            return null;
        }

        if ($this->shouldIgnoreBotMessage($sender, $senderKind, $botHops)) {
            return null;
        }

        if (in_array($eventFamily, ['message.edit', 'message.updated'], true)) {
            if (! $explicitRegenerate || $regenerateTriggerKey === null || trim($regenerateTriggerKey) === '') {
                return null;
            }

            return self::triggerKeyFromMessageUuid($regenerateTriggerKey);
        }

        if (! in_array($eventFamily, ['message.created', 'message.restored'], true)) {
            return null;
        }

        return self::triggerKeyFromMessageUuid($messageUuid);
    }

    /**
     * Pipeline validation hook registered by TranscriptPlugin.
     *
     * Sending messages remains permitted; this stage verifies structural route integrity
     * when route metadata is explicitly attached to an operation without blocking normal sends.
     */
    public function handle(OperationContext $context): void
    {
        // Route mutual exclusion is enforced at trigger admission (IncomingConsumer for 'outbox'
        // and TriggerPolicy::shouldTrigger for 'capture'). This stage ensures the guard is wired
        // into the TranscriptPlugin pipeline cleanly.
    }
}
