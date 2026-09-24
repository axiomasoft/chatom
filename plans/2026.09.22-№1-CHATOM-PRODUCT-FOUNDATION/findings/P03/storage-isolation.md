# P03.3 storage and transaction connection isolation

**Item:** P03.3
**Date:** 2026-09-23
**Affirms:** D06, CH-005, CH-006, A21

## Storage identity

`Panel::storage()` is the compiled boundary: named connection plus
`channels`/`members`/`messages` tables. `storageFingerprint()` includes the
connection so two dedicated databases may share table names. An explicit
`aliasOf($target)` must match that fingerprint. Implicit sharing on the same
connection still raises `SharedStorageException`.

`Panel::connection($name)` names the Laravel connection. Frozen copies resolve
it at compile (`database.default` when unset) and never reread live config.

## Transaction runner

`PanelTransaction` opens `DB::connection($panel->connectionName())` and does
not mutate `database.default`. `SendMessagePipeline` uses that named
connection for the send transaction; after-commit broadcast/push callbacks bind
to the same connection. Services (channel create/direct, message edit,
reaction, pin, extension action) use the runner. Global outbox/webhook writes
stay on the application connection and are outside the atomic claim (P06).

Models that own a panel entity (`$chatomEntity` or `$chatomPanel`) resolve
`getConnectionName()` from the panel. Repositories fail closed with
`MixedConnectionException` when a mapped model would write elsewhere.
Unknown connection names raise `UnknownPanelConnectionException` before schema
or transaction work. `PanelTablesBuilder` creates and drops tables on the
panel connection only.

## REG-CH-005 / CH-006

REG-CH-005 is green: the send pipeline source contains `DB::connection(` and
behavioral tests prove named-connection commit/rollback. CH-006 compile-time
fail-closed remains green; overlapping IDs on two named connections read and
write only their own rows.

## Proof profile

SQLite uses disposable file connections (supported SQLite profile). PostgreSQL
uses a dedicated schema on the guarded test database. Acceptance is
domain-visible rows on the write connection; read replicas are not consulted.

## A21

Connection identity is diagnostic. Receipt rows live in
`tests/Feature/PanelConnectionIsolationTest.php` and
`tests/Feature/Evidence/PanelTransactionConnectionTest.php`.
