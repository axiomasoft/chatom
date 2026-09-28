<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal\Services;

use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;

/**
 * In-process adapter for tests that need to inspect A24 rows without I/O.
 */
final class RecordingAuditRecorder implements AuditRecorder
{
    /**
     * @var list<AuditRecord>
     */
    private array $records = [];

    public function record(AuditRecord $record): void
    {
        $this->records[] = $record;
    }

    public function recorded(): array
    {
        return $this->records;
    }
}
