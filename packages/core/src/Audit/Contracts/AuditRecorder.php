<?php

declare(strict_types=1);

namespace Chatom\Audit\Contracts;

use Chatom\Audit\Data\AuditRecord;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Legacy synchronous host recorder: unchanged record/recorded ABI, including custom fakes and nullable IDs.
 * Required first-party delivery separately requires IdempotentAuditSink. No methods are added here.
 *
 * @deprecated 1.0 Host-only synchronous recorder; required destinations implement IdempotentAuditSink.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AuditRecorder
{
    public function record(AuditRecord $record): void;

    /**
     * @return list<AuditRecord>
     */
    public function recorded(): array;
}
