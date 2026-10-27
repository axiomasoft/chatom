<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Audit;

use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAppendResult;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Illuminate\Database\SQLiteConnection;
use PDO;
use RuntimeException;

/** Independent destination database, deliberately commits before losing a response. */
final class FaultAuditSink implements IdempotentAuditSink
{
    public SQLiteConnection $database;

    public bool $loseResponse = false;

    public bool $unavailable = false;

    /** @var list<string> */
    public array $ids = [];

    public function __construct()
    {
        $this->database = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->database->statement('CREATE TABLE audit (id TEXT PRIMARY KEY, action TEXT, actor_type TEXT, actor_id TEXT, target TEXT, outcome TEXT, correlation_id TEXT, occurred_at TEXT)');
    }

    public function append(AuditRecord $record, string $contentHash): AuditAppendResult
    {
        $this->ids[] = $record->id;

        if ($this->unavailable) {
            throw new RuntimeException('destination unavailable');
        }
        $result = (new DatabaseAuditRecorder($this->database, 'audit'))->append($record, $contentHash);

        if ($this->loseResponse) {
            $this->loseResponse = false;

            throw new RuntimeException('response lost after commit');
        }

        return $result;
    }
}
