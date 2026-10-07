<?php

declare(strict_types=1);

namespace Chatom\Audit\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Spi;
use Chatom\Audit\Enums\AuditAction;
use DateTimeImmutable;

/**
 * Privacy-safe A24 row. Target keys are a closed allow list.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class AuditRecord
{
    /**
     * @param  array<string, string|null>  $target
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
     * @param  array<string, mixed>  $target
     */
    public static function forActor(
        AuditAction $action,
        Actor $actor,
        array $target,
        string $outcome,
        ?string $correlationId = null,
    ): self {
        $identity = app(ActorDirectory::class)->refOf($actor);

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
     * @return array<string, mixed>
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
