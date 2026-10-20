<?php

declare(strict_types=1);

/*
 * The first-party stages that run in the AfterCommit phase (AfterCommitStagesTest). Work that must not be lost is done
 * in the transaction of the operation (Project, Record) or by an outbox consumer; a stage listed here runs after the
 * commit, so a failure is reported and the committed write stays. Each row says why the stage cannot be part of the
 * transaction (`reason`) and how the state is restored when it fails (`recovery`). A new AfterCommit stage needs a row;
 * a row whose stage no longer exists fails as stale.
 */
return (static function (): array {
    $realtime = [
        'reason' => 'publishes to the broadcast driver, a network call that cannot join the transaction; the broadcast is a hint, the database is the source of truth',
        'recovery' => 'not replayed; a client sees a gap in the channel position and reads the authoritative state again (GET /channels/{channel}/recovery)',
    ];

    return [
        'agents.trigger' => [
            'reason' => 'enqueues an agent job on the queue, a system other than the space connection',
            'recovery' => 'none: the enqueue is best effort; once queued, the job runs at least once',
        ],
        'broadcasting.publish-extension-updated' => $realtime,
        'broadcasting.publish-member-added' => $realtime,
        'broadcasting.publish-member-removed' => $realtime,
        'broadcasting.publish-message-created' => $realtime,
        'broadcasting.publish-message-deleted' => $realtime,
        'broadcasting.publish-message-updated' => $realtime,
        'broadcasting.publish-messages-read' => $realtime,
        'broadcasting.publish-reaction-added' => $realtime,
        'broadcasting.publish-reaction-removed' => $realtime,
        'core.dispatch-events' => [
            'reason' => 'announces the domain events to host listeners, which must never roll back or hold a committed write',
            'recovery' => 'none for the write: the same facts are in the outbox row recorded in the transaction; a failing listener is reported and not replayed',
        ],
        'core.notify-offline' => [
            'reason' => 'sends a push notification through the push driver, a network call that cannot join the transaction',
            'recovery' => 'none: a best-effort hint; the message is stored and the member sees it on the next read',
        ],
        'forum.project-search' => [
            'reason' => 'a failing search index must not roll back the post',
            'recovery' => 'ForumSearchRebuilder rebuilds the documents: chatom:repair PRJ-FORUM-SEARCH --scan lists them and --apply rewrites them',
        ],
        'forum.record-audit' => [
            'reason' => 'the copy goes to audit_records of the default space on another connection, so it cannot join the transaction of the forum space; the durable record (forum_moderation, or the topic row for accept-answer) is written in Persist',
            'recovery' => 'none: a best-effort copy, the durable record exists',
        ],
        'forum.rescore-deleted' => [
            'reason' => 'the immediate rescore after a delete is best effort; the rerank mark is already stored in the transaction',
            'recovery' => 'the needs_rerank mark set in Project is picked up by chatom:forum:rerank',
        ],
    ];
})();
