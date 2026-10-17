<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Forum\Internal\Pipeline\Facts\ForumAuditEntry;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/** AfterCommit: the moderation audit row of a committed forum operation (accept-answer, hide-post, restore-post). */
final readonly class RecordForumAudit implements Stage
{
    public function __construct(private AuditRecorder $recorder) {}

    public function handle(OperationContext $context): void
    {
        if (! $context->has(ForumAuditEntry::class)) {
            return;
        }

        $entry = $context->get(ForumAuditEntry::class);
        $this->recorder->record(AuditRecord::forActor(
            action: $entry->action,
            actor: $entry->actor,
            target: $entry->target,
            outcome: 'created',
        ));
    }
}
