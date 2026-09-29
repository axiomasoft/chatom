<?php

declare(strict_types=1);

namespace Chatom\Audit\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Audit\Data\AuditRecord;

/**
 * Durable A24 trail (D25 E-AUDIT). Records who/what/when/correlation, never
 * bodies, secrets, or private viewer projections.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface AuditRecorder
{
    public function record(AuditRecord $record): void;

    /**
     * @return list<AuditRecord>
     */
    public function recorded(): array;
}
