<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

use Chatom\Actors\Contracts\Actor;
use Chatom\Audit\Enums\AuditAction;

/** Blackboard fact: the audit record a committed moderation operation owes; RecordForumAudit writes it after commit. */
final readonly class ForumAuditEntry
{
    /** @param  array<string, string>  $target */
    public function __construct(
        public AuditAction $action,
        public Actor $actor,
        public array $target,
    ) {}
}
