<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\VisibilityPolicy;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use PDO;

/**
 * Per-channel SSE event cursor backed by `channel_events(channel_id, event_seq, kind, payload_ref)`.
 *
 * Uses strict keyset progression over `event_seq` (never an offset or visible-message count).
 * Gaps in `event_seq` caused by hidden events are legal and never force a client reload;
 * periodic `cursor` heartbeat frames advance `Last-Event-ID` past hidden entries.
 */
final readonly class ChannelEventCursor
{
    public const string KIND_MESSAGE_CREATED = 'message.created';

    public const string KIND_MESSAGE_HIDDEN = 'message.hidden';

    public const string KIND_TURN_STATUS = 'turn.status';

    public const string SSE_HEARTBEAT_EVENT = 'cursor';

    /** @var list<string> */
    public const array ALLOWED_KINDS = [
        self::KIND_MESSAGE_CREATED,
        self::KIND_MESSAGE_HIDDEN,
        self::KIND_TURN_STATUS,
    ];

    /** @var list<string> */
    public const array ALLOWED_TURN_STATUSES = [
        'queued',
        'thinking',
        'checking',
        'blocked',
        'completed',
    ];

    private PDO $pdo;

    private string $table;

    public function __construct(
        private VisibilityPolicy $visibilityPolicy,
        ?PDO $pdo = null,
        string $table = AgentRoutesSchema::CHANNEL_EVENTS_TABLE,
    ) {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException('Invalid channel_events table identifier.');
        }

        if ($pdo === null) {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            AgentRoutesSchema::installOnPdo($pdo);
        }

        $this->pdo = $pdo;
        $this->table = $table;
    }

    public static function fromPdo(
        PDO $pdo,
        VisibilityPolicy $visibilityPolicy,
        string $table = AgentRoutesSchema::CHANNEL_EVENTS_TABLE,
    ): self {
        return new self($visibilityPolicy, $pdo, $table);
    }

    public static function inMemory(VisibilityPolicy $visibilityPolicy): self
    {
        return new self($visibilityPolicy);
    }

    public function append(string $channelId, int $eventSeq, string $kind, string $payloadRef): void
    {
        if (trim($channelId) === '' || $eventSeq < 1 || trim($payloadRef) === '') {
            throw new InvalidArgumentException('channelId, eventSeq (> 0) and payloadRef are required.');
        }

        if (! in_array($kind, self::ALLOWED_KINDS, true)) {
            throw new InvalidArgumentException("Unsupported channel event kind [{$kind}].");
        }

        $stmt = $this->pdo->prepare(sprintf(
            'INSERT INTO %s (channel_id, event_seq, kind, payload_ref)'
            .' VALUES (:channel_id, :event_seq, :kind, :payload_ref)',
            $this->table,
        ));
        $stmt->execute([
            ':channel_id' => $channelId,
            ':event_seq' => $eventSeq,
            ':kind' => $kind,
            ':payload_ref' => $payloadRef,
        ]);
    }

    /**
     * Append a service-only `turn.status` event carrying only status (zero text fragments).
     */
    public function appendTurnStatus(string $channelId, int $eventSeq, string $turnId, string $status): void
    {
        if (trim($turnId) === '' || ! in_array($status, self::ALLOWED_TURN_STATUSES, true)) {
            throw new InvalidArgumentException("Invalid turn.status payload for status [{$status}].");
        }

        $this->append($channelId, $eventSeq, self::KIND_TURN_STATUS, $turnId.':'.$status);
    }

    /**
     * Poll visible per-channel events strictly after `$lastEventId` (`event_seq > :after_seq`).
     *
     * Hidden events are filtered out via {@see VisibilityPolicy::isEventVisible()} without
     * requesting client reload (`requires_reload: false`). When hidden events advance the log
     * past the last emitted visible event, a `cursor` heartbeat frame is appended to move the
     * client's `Last-Event-ID` forward.
     *
     * @return array{
     *     events: list<array{id: string, event: string, event_seq: int, data: array<string, mixed>}>,
     *     last_event_id: string,
     *     requires_reload: bool
     * }
     */
    public function poll(
        SpaceId $space,
        ChannelId $channel,
        ActorRef $viewer,
        int|string|null $lastEventId = null,
        int $limit = 100,
        bool $emitHeartbeatOnHiddenAdvance = true,
    ): array {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('limit must be in 1..1000.');
        }

        $afterSeq = self::parseLastEventId($lastEventId);

        $stmt = $this->pdo->prepare(sprintf(
            'SELECT event_seq, kind, payload_ref FROM %s'
            .' WHERE channel_id = :channel_id AND event_seq > :after_seq'
            .' ORDER BY event_seq ASC LIMIT :limit',
            $this->table,
        ));
        $stmt->bindValue(':channel_id', $channel->value, PDO::PARAM_STR);
        $stmt->bindValue(':after_seq', $afterSeq, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array{event_seq: int|string, kind: string, payload_ref: string}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $events = [];
        $highestScannedSeq = $afterSeq;
        $lastEmittedSeq = $afterSeq;

        foreach ($rows as $row) {
            $seq = (int) $row['event_seq'];
            $kind = (string) $row['kind'];
            $payloadRef = (string) $row['payload_ref'];

            $highestScannedSeq = $seq;

            if (! $this->visibilityPolicy->isEventVisible($space, $channel, $viewer, $kind, $payloadRef)) {
                continue;
            }

            $events[] = [
                'id' => (string) $seq,
                'event' => $kind,
                'event_seq' => $seq,
                'data' => [
                    'channel_id' => $channel->value,
                    'event_seq' => $seq,
                    'kind' => $kind,
                    'payload_ref' => $payloadRef,
                ],
            ];
            $lastEmittedSeq = $seq;
        }

        if ($emitHeartbeatOnHiddenAdvance && $highestScannedSeq > $lastEmittedSeq) {
            $events[] = $this->heartbeat($channel, $highestScannedSeq);
            $lastEmittedSeq = $highestScannedSeq;
        }

        return [
            'events' => $events,
            'last_event_id' => (string) $lastEmittedSeq,
            'requires_reload' => false,
        ];
    }

    /**
     * Build a `cursor` heartbeat SSE frame advancing `Last-Event-ID` past hidden records.
     *
     * @return array{id: string, event: string, event_seq: int, data: array<string, mixed>}
     */
    public function heartbeat(ChannelId $channel, int $eventSeq): array
    {
        if ($eventSeq < 0) {
            throw new InvalidArgumentException('eventSeq must be >= 0.');
        }

        return [
            'id' => (string) $eventSeq,
            'event' => self::SSE_HEARTBEAT_EVENT,
            'event_seq' => $eventSeq,
            'data' => [
                'channel_id' => $channel->value,
                'event_seq' => $eventSeq,
            ],
        ];
    }

    /**
     * Render one frame to standard Server-Sent Events wire syntax (`id`, `event`, `data`).
     *
     * @param  array{id: string, event: string, event_seq: int, data: array<string, mixed>}  $frame
     */
    public static function formatSseFrame(array $frame): string
    {
        $json = json_encode($frame['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return "id: {$frame['id']}\nevent: {$frame['event']}\ndata: {$json}\n\n";
    }

    public static function parseLastEventId(int|string|null $lastEventId): int
    {
        if ($lastEventId === null || $lastEventId === '') {
            return 0;
        }

        if (is_int($lastEventId)) {
            if ($lastEventId < 0) {
                throw new InvalidArgumentException('Last-Event-ID must be >= 0.');
            }

            return $lastEventId;
        }

        if (preg_match('/^\d+$/', $lastEventId) !== 1) {
            throw new InvalidArgumentException("Invalid Last-Event-ID [{$lastEventId}].");
        }

        return (int) $lastEventId;
    }
}
