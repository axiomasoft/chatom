# P04.4 extension action outcome

`extension.act` claims a D19 receipt after authorization and after the instance
is known. The client key is the caller's idempotency key. The receipt target is
the message, instance, extension type and schema version. Action and value are
in the fingerprint, so the same key with a different action or value conflicts
and writes nothing. A missing key stays an independent attempt and writes no
receipt.

Replay does not run the handler and does not dispatch `ExtensionUpdated`. It
returns `ProjectsActionState::projectAction()`, the actor's view, not the child
row's aggregate `data`. A handler exception rolls the receipt back to
`rolled_back`, so the same fingerprint can run again. Cache is not the
completion record.

Poll and the test counter implement the projection seam. A child row on a
different connection than the panel is rejected before the claim.

## Evidence

| Carrier | Result |
|:--|:--|
| Same key, same action | one counter increment, one `extension.updated`, actor projection on retry |
| Same key, different action or value | `ReceiptConflictException`, one receipt |
| Same instance id on two messages | two receipts, two increments |
| No client key | no receipt |
| Pre-seeded cache entry | does not block the handler |
| REG-N03, REG-CH-002, REG-CH-003 | green on SQLite and on `chatom_test` (PostgreSQL 16, `127.0.0.1:55435`) |
| PostgreSQL concurrent extension action | two backends, one increment, one committed receipt, no `25P02`; loser replays or returns contention `40001`/`40P01`/`55P03` |
| Extension round-trip, review fixes, poll vote | 35 passed on SQLite |
| Extension scope tests | 3 passed on SQLite |

The concurrent proof is `tests/Feature/Evidence/PostgresExtensionActionRaceTest.php`. SQLite skips that race.
