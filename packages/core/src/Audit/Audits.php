<?php

declare(strict_types=1);

namespace Chatom\Audit;

use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Spi;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use DateTimeImmutable;

/**
 * Convenience factory for A24 rows. Audit is recorded after the domain commit.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class Audits
{
    public function __construct(
        private AuditRecorder $recorder,
    ) {}

    /**
     * @param  array<string, mixed>  $target
     */
    public function record(
        AuditAction $action,
        ActorRef $actor,
        array $target,
        string $outcome,
        ?string $correlationId = null,
    ): void {
        $this->recorder->record(new AuditRecord(
            action: $action,
            actorNamespace: $actor->type,
            actorId: $actor->id,
            target: DatabaseAuditRecorder::target($target),
            outcome: $outcome,
            occurredAt: new DateTimeImmutable,
            correlationId: $correlationId,
        ));
    }
}
