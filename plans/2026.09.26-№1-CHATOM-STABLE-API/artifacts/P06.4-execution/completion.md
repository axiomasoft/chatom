# P06.4 — Completion Notes

All 19 remaining commands use the operation runner; the compiled graph contains 20 operations including send. Each new operation has an individual commit and actual affected SQLite/PostgreSQL checks, recorded in operation-validations.json and commits.txt. Services retain public signatures and their existing finisher outcomes. Shared module-private helpers own channel bootstrap and transition recording, avoiding repeated orchestration. Public/Internal package seams follow ADR-0005.

Node actions now lock the channel, reauthorize under lock, resolve the complete current document, kind, version, handler and child state under that lock, and use NodeActionReceipts/StoreReceiptGate. The existing extension.act receipt namespace, target and fingerprints remain compatible. Outbox/event fields are preserved, and events publish only after the outer commit. New tests prove rollback discards domain state, receipt, outbox and pending event; a real PostgreSQL blocker proves concurrent membership removal denies the waiting action. Agent send uses the public Messages API and the same authorization stages, with origin Agent.

- composer check: exit 0; Pint/PHPStan/Rector, API/config/architecture gates; 744 passed, 4 profile skips, 4594 assertions.
- composer test:packages: exit 0; all ten dependency gates; 1238 passed, 33 profile skips.
- composer test:golden: exit 0; 84 passed, 1 profile skip, 1330 assertions; no wire fixture changes.
- PostgreSQL Evidence: exit 0; 34 passed, 1 SQLite-profile sentinel skip, 175 assertions, isolated disposable PostgreSQL 17.
- Pipeline golden: 20 operation IDs, each new stage/phase exactly matches the catalog; existing send graph remains unchanged.
- Source inventory: exactly one OutboundIntent staging call, in RecordOutboxIntents. MessageService uses SpaceTransactions only for purge; broad ->run grep also matches required operation runner calls.

D-P06-X13 records actual ChannelPolicy::changeMemberRole and unmute through transitionMembershipMute(until:null). Race actors now observe creation after outer commit; original PostgreSQL expectations are unchanged. The ChannelCreated listener regression verifies the approved observer reports failure while the committed channel is returned. Intermediate invocation/fixture/analysis/dependency-check failures and repairs are retained in attempt logs. Final whole-scope checks are green; no failed attempt is claimed as a pass.

Initial independent review found one stale-document race in node.act. A real PostgreSQL edit/action regression reproduced it; b4bcee59 fixes it with a separate immutable locked node snapshot consumed by both handler and receipt policy. All whole-scope checks were rerun successfully after the correction.

review: cursor/grok-4.7 GREEN (high; fresh independent full audit, sole finding corrected and independently rechecked).

Requested batch P06.3 P06.4 is complete. Next P06.5/P06.6 is outside this request. P06.5 must consume typed public projections/event views; it must not import Internal commands, TransitionOutcome or NodeActionOutcome. Preexisting owner changes to shared plan carriers/P07 artifacts remain intact and outside product commits.

Checkpoint: artifacts/P06.4-execution/completion.md.
