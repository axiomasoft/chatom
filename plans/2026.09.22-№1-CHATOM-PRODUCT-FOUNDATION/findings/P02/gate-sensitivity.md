# P02.5 gate sensitivity and CI cadence

Commit binding: run `bash scripts/test-quality-sensitivity.sh` at `git rev-parse HEAD`.
Artifact stub: `var/gate-sensitivity/last-run.env`.

## Gate registry

| GATE-* | Trigger | Command | Protected risk | Owner | Artifact | Failure policy |
|:--|:--|:--|:--|:--|:--|:--|
| GATE-LINT | PR / push | `composer lint:check` | style drift | repo | CI log | block merge |
| GATE-ANALYSE | PR / push | `composer analyse` | static defects | repo | CI log | block merge |
| GATE-PEST-SQLITE | PR / push | `vendor/bin/pest` (matrix) | regressions | repo | CI log | block merge |
| GATE-PEST-PG | PR / push + schedule | `test-postgres` job | Postgres portability, CH-303 harness, REG baseline | P02.2/P02.3 | CI log + `findings/P02/harness-receipt.md` | block merge |
| GATE-CONSUMER | PR / push | `bash scripts/test-consumer-install.sh` (matrix subset) | artifact install | P02.1 | `tests/Consumer/receipts/*.json` | block merge |
| GATE-SNAPSHOT | PR / push | `composer test:api-snapshot` | public shape drift | P02.4 | `tests/Arch/__snapshots__/api-surface.snapshot.php` | block merge |
| GATE-FIXTURE | PR / push | `composer test:contract-fixtures` + client vitest | cross-language wire drift | P02.4 | `tests/Fixtures/Contracts/*` | block merge |
| GATE-REGRESSION | PR (`test-postgres`) | `bash scripts/test-regression-baseline.sh` | known-red promotion | P02.3 | `findings/P02/regression-baseline.md` | block merge |
| GATE-BOUNDARY | PR (`gate-sensitivity` job) | `tests/Arch/PackageBoundaryTest.php` | core→companion direction | P02.5 | CI log | block merge |
| GATE-MUTATION | weekly schedule / manual | `tools/quality` + Infection | high-risk logic gaps | P02.5 | `tools/quality/var/infection.log` | advisory until baseline MSI recorded |
| GATE-SUPPORT-MATRIX | schedule / release | full consumer matrix + D03 rows | supported floor/upper | P02.1 | `findings/P02/support-matrix.md` | release input (P12) |

## Controlled defects (disposable copies only)

| Gate | Defect injected | Expected assertion | Restored |
|:--|:--|:--|:--|
| GATE-SNAPSHOT | Mutate one contract method string in a temp golden | `diff -u` non-empty | temp dir deleted |
| GATE-FIXTURE | Manifest `FIXTURE-NEG-01` mutates `error` field | parity test `not->toEqual` | n/a (in-repo negative control) |
| GATE-REGRESSION | `--self-check` fingerprint mutation | runner exit ≠ 0 | temp ledger |
| GATE-CONSUMER | Unknown `CONSUMER_ROW_ID` | zero row files emitted | n/a |
| GATE-BOUNDARY | Synthetic `use Chatom\\Forum\\…` sample | regex detector | n/a |

## PR vs scheduled/manual

| Cadence | Jobs |
|:--|:--|
| Pull request | `lint`, `test` matrix, `coverage`, consumer subset, `test-postgres` (+ harness + regression), `gate-sensitivity`, snapshot + fixture gates |
| Scheduled (weekly) | `quality-mutation` Infection on authorization/idempotency/state/serialization paths |
| Manual (`workflow_dispatch`) | same as scheduled mutation + owner may rerun full consumer matrix locally |

Measured PR runtime: dominated by `test` matrix (~9 cells) and single Postgres job; snapshot/fixture gates add <15s on lint job (local sample 2026-09-23).

## Isolated quality tooling

`tools/quality/composer.json` installs Infection without raising root/package PHP floors. Target paths:
`SenderAuthorization`, `PersistMessage` pipe, `MessageResource`, `ExtensionActionService` cluster.

## Must not infer

| Rule | Reason |
|:--|:--|
| Line coverage gate ≠ mutation strength | Coverage job measures lines only |
| SQLite matrix green ≠ Postgres concurrency | Separate jobs |
| Mutation advisory green ≠ skip behavioural tests | MSI baseline not yet binding |
