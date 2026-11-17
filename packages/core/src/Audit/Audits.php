<?php

declare(strict_types=1);

namespace Chatom\Audit;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use DateTimeImmutable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Legacy host convenience API. Calls the configured recorder synchronously once per call.
 * Required first-party producers use AuditIntents; this method makes no retry or cross-DB atomicity promise.
 *
 * @deprecated 1.0 Host-only synchronous convenience; required producers use AuditIntents.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class Audits
{
    public function __construct(
        private AuditRecorder $recorder,
    ) {}

    /**
     * @param  array<string, bool|int|float|string|null>  $target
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
            actor: $actor,
            target: DatabaseAuditRecorder::target($target),
            outcome: $outcome,
            occurredAt: new DateTimeImmutable,
            correlationId: $correlationId,
        ));
    }
}
