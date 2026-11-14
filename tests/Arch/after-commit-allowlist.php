<?php

declare(strict_types=1);

/*
 * The first-party stages that run in the AfterCommit phase (AfterCommitStagesTest). Work that must not be lost is done
 * in the transaction of the operation (Project, Record) or by an outbox consumer; a stage listed here runs after the
 * commit, so a failure is reported and the committed write stays. Each row says why the stage cannot be part of the
 * transaction (`reason`) and how the state is restored when it fails (`recovery`). A new AfterCommit stage needs a row;
 * a row whose stage no longer exists fails as stale. The checked owner, guarantee, intent and recovery contract is
 * tests/Fixtures/Architecture/effects.json (RequiredEffectsCatalogueTest); a reason string is not that contract.
 */
return (static function (): array {
    $realtime = [
        'reason' => 'optional bounded relay wakeup; Record already captured core.broadcast delivery rows atomically with the mutation',
        'recovery' => 'tenant-aware chatom:relay polls pending delivery rows; retries preserve the wire event ID, and clients deduplicate/reconcile via GET /channels/{channel}/recovery',
    ];

    return [
        'agents.trigger' => [
            'reason' => 'legacy non-durable handlers only: enqueues a job after commit. Configured durable agents are captured by CaptureAgentInvocations before commit and skip this stage',
            'recovery' => 'none for the legacy enqueue. Durable invocations resume from the delivery row and reply slots',
        ],
        'broadcasting.publish-extension-updated' => $realtime,
        'broadcasting.publish-member-added' => $realtime,
        'broadcasting.publish-member-removed' => $realtime,
        'broadcasting.publish-member-role-changed' => $realtime,
        'broadcasting.publish-pin-added' => $realtime,
        'broadcasting.publish-pin-removed' => $realtime,
        'broadcasting.publish-channel-updated' => $realtime,
        'broadcasting.publish-channel-archived' => $realtime,
        'broadcasting.publish-channel-deleted' => $realtime,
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
            'reason' => 'durable mode only wakes the relay for the core.push.fanout intent recorded before commit; explicit legacy_after_commit is the named migration-only best-effort sendBulk exception',
            'recovery' => 'durable: tenant-aware chatom:relay resumes bounded fanout and per-recipient delivery; legacy_after_commit: no recovery or conformance claim',
        ],
        'forum.rescore-deleted' => [
            'reason' => 'retained compatibility stage ID is a no-op; the rerank mark is already stored in the transaction',
            'recovery' => 'the needs_rerank mark set in Project is picked up by chatom:forum:rerank',
        ],
    ];
})();
