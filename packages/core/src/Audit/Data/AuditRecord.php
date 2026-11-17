<?php

declare(strict_types=1);

namespace Chatom\Audit\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Enums\AuditAction;
use DateTimeImmutable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Privacy-safe A24 row. Target keys are a closed allow list.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AuditRecord
{
    /**
     * @param  array<string, bool|int|float|string|null>  $target
     */
    public function __construct(
        public AuditAction $action,
        public ActorRef $actor,
        public array $target,
        public string $outcome,
        public DateTimeImmutable $occurredAt,
        public ?string $correlationId = null,
        public ?string $id = null,
    ) {}

    /**
     * @deprecated 1.0 Host-only container adapter. First-party callers use AuditRecordFactory. No removal is scheduled; removal cannot precede 2.0 and at least one released 1.x minor.
     *
     * @param  array<string, bool|int|float|string|null>  $target
     */
    public static function forActor(
        AuditAction $action,
        Actor $actor,
        array $target,
        string $outcome,
        ?string $correlationId = null,
    ): self {
        $identity = resolve(ActorDirectory::class)->refOf($actor);

        return new self(
            action: $action,
            actor: $identity,
            target: $target,
            outcome: $outcome,
            occurredAt: new DateTimeImmutable,
            correlationId: $correlationId,
        );
    }

    /**
     * @return array{id: string|null, action: string, actor_type: string, actor_id: string, target: array<string, bool|int|float|string|null>, outcome: string, correlation_id: string|null, occurred_at: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action->value,
            'actor_type' => $this->actor->type,
            'actor_id' => $this->actor->id,
            'target' => $this->target,
            'outcome' => $this->outcome,
            'correlation_id' => $this->correlationId,
            'occurred_at' => $this->occurredAt->format('c'),
        ];
    }
}
