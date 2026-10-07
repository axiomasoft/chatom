<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Internal\Services\Redactor;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Durable A24 trail on the application connection. Target keys are allow-listed;
 * bodies, secrets, and viewer projections never persist.
 */
final readonly class DatabaseAuditRecorder implements AuditRecorder
{
    /**
     * @var list<string>
     */
    private const array TARGET_KEYS = [
        'channel_id',
        'message_id',
        'member_id',
        'endpoint_id',
        'topic_id',
        'post_id',
        'role',
        'previous_role',
        'action',
        'reason_code',
        'projection',
        'space',
        'range_digest',
        'checkpoint',
        'event_id',
        'destination_revision',
        'count',
        'from',
        'to',
        'version',
    ];

    public function __construct(
        private ConnectionInterface $connection,
        private string $table = 'chatom_audit_records',
    ) {}

    public function record(AuditRecord $record): void
    {
        $this->connection->table($this->table)->insert([
            'id' => $record->id ?? (string) Str::uuid(),
            'action' => $record->action->value,
            'actor_type' => $record->actor->type,
            'actor_id' => $record->actor->id,
            'target' => json_encode(self::target($record->target), JSON_THROW_ON_ERROR),
            'outcome' => $record->outcome,
            'correlation_id' => $record->correlationId,
            'occurred_at' => $record->occurredAt->format('Y-m-d H:i:s'),
        ]);
    }

    public function recorded(): array
    {
        return array_values($this->connection->table($this->table)
            ->oldest('occurred_at')
            ->get()
            ->map(fn (object $row): AuditRecord => new AuditRecord(
                action: AuditAction::from(Values::string($row->action)),
                actor: ActorRef::of(Values::string($row->actor_type), Values::string($row->actor_id)),
                target: self::target(Values::record(is_string($row->target)
                    ? json_decode($row->target, true, 512, JSON_THROW_ON_ERROR)
                    : (array) $row->target)),
                outcome: Values::string($row->outcome),
                occurredAt: new DateTimeImmutable(Values::string($row->occurred_at)),
                correlationId: $row->correlation_id !== null ? Values::string($row->correlation_id) : null,
                id: Values::string($row->id),
            ))
            ->all());
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, string|null>
     */
    public static function target(array $target): array
    {
        $clean = [];

        foreach ($target as $key => $value) {
            if (! in_array($key, self::TARGET_KEYS, true)) {
                continue;
            }

            if ($value === null && in_array($key, ['from', 'to'], true)) {
                $clean[$key] = null;

                continue;
            }

            if (! is_scalar($value) || is_bool($value) || $value === '') {
                continue;
            }

            $rendered = (string) $value;

            // Rotation records a decimal key version. Any other value under this
            // key is dropped so a secret cannot ride along under that name.
            if ($key === 'version' && preg_match('/\A[0-9]+\z/', $rendered) !== 1) {
                continue;
            }

            $clean[$key] = $rendered;
        }

        /** @var array<string, mixed> $redacted */
        $redacted = Redactor::fields($clean);

        $out = [];

        foreach ($redacted as $key => $value) {
            if ((is_string($value) && $value !== '[redacted]') || ($value === null && in_array($key, ['from', 'to'], true))) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
