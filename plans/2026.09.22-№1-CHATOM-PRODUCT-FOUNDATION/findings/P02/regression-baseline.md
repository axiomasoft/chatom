# P02.3 commit-bound regression baseline

Executable catalog for N01–N04 and CH-001–CH-008 at product commit
`06daef90713236b67ef60731bfb73954d2353f62`. Tests assert the **correct** invariant.
The runner classifies the current outcome; it does not invert assertions to match bugs.
No file under `packages/` or `clients/` was changed.

## How to run

PostgreSQL 16, disposable `chatom_test`, same guard as P02.2:

```text
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=<isolated> DB_DATABASE=chatom_test \
  DB_USERNAME=chatom DB_PASSWORD=secret \
  bash scripts/test-regression-baseline.sh
```

`composer test` / default Pest stay green: `tests/Regression` is outside `phpunit.xml`
suites. CI extends the existing `test-postgres` job; this is not a second Postgres workflow.

`--self-check` mutates one known-red fingerprint in a temporary ledger copy and removes
one scenario; both must make the runner red.

## Ledger

| REG-* | Obligation | Owner | Env | Disposition | Fingerprint / note |
|:--|:--|:--|:--|:--|:--|
| REG-N01 | N01 | P04.2 | pgsql | **green** | loser re-reads only after `ROLLBACK TO SAVEPOINT chatom_receipt`; product proof is the receipt store race |
| REG-N02 | N02 | P06.2 | pgsql | known-red | `dispatched-without-fanout` after SIGKILL at the claim/fan-out barrier |
| REG-N03 | N03 | P04.4 | any | **green** | rolled-back extension receipt retries the handler |
| REG-N04 | N04 | P05.5 | any | known-red | older `markRead` rewinds the cursor; unknown `up_to` is later |
| REG-CH-001 | CH-001 | P03.2 | any | **green** | nested send keeps an independent operation context |
| REG-CH-002 | CH-002 | P04.3 | any | **green** | sequential same-key same-body: one message, one outbox |
| REG-CH-003 | CH-003 | P04.3 | any | **green** | same key, different body throws and writes nothing |
| REG-CH-004 | CH-004 | P03.2 | any | **green** | override without PersistMessage is rejected before any pipe |
| REG-CH-005 | CH-005 | P03.3 | any | **green** | `SendMessagePipeline` opens `DB::connection($panel)` |
| REG-CH-006 | CH-006 | P03.1 | any | **green** | second shared-table panel fails closed at compile unless `aliasOf()` |
| REG-CH-007 | CH-007 | P05.2 | pgsql | **green** | P05.2 membership linearization; `PostgresMembershipTransitionRaceTest` (`remove_rejoin`) |
| REG-CH-008 | CH-008 | P05.5 | any | known-red | `readBy` uses `last_read_at` vs `created_at`, not the cursor id |

CH-002 is green, not a silent xfail: sequential replay already satisfies “no second
message or outbox row”. Concurrent unique-violation remains N01. REG-CH-006 is green
as of P03.1: implicit shared-table panels fail at compile; P03.3 promoted REG-CH-005:
named-connection transactions and overlapping IDs on two connections. The runner treats an unexpected pass of a known-red as
`UNEXPECTED_PASS` until the ledger row is promoted.

## Concurrency / crash proof

REG-N01, REG-N02 and REG-CH-007 use `ConcurrencyScenario` independent processes, named
`ready` barriers and distinct `pg_backend_pid()` values. REG-N02 kills actor A with
SIGKILL after the claim commit and before the delivery insert. SQLite skips these three
with `TestDatabaseGuard::SQLITE_SKIP_REASON` (`infrastructure-red` if the ledger expected
known-red).

## Local PostgreSQL 16 receipt (2026-09-23)

Isolated `chatom-p02-test-pg` on `127.0.0.1:55435`, database `chatom_test`. Two consecutive
`bash scripts/test-regression-baseline.sh` runs produced the same twelve classifications.
`--self-check` turned REG-N01 unclassified after fingerprint mutation and rejected a
ledger with a missing obligation.

Promotion: the owner item keeps this `REG-*` id and assertion, moves the test into the
default Pest suite, and deletes the ledger row. Do not replace it with a different
happy-path test.
