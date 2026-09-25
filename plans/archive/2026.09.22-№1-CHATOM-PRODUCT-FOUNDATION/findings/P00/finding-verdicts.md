# P00.4 finding verdicts

Detailed N/C reasoning and the ID census. The normalized matrix is `obligation-register.md`.
Product baseline `f87659ffcadb869dc8770ea1045f39c535e3c05c`; audit `00302acc3f5f19472789d2eaec13101b48d28e87`; P00.3 `7f4c6b1213c1f4b02802bd6a4e92ca0bf693fc0c`.

## ID census

Source: headings/tables in `coverage.md` (CH/A/N) and `evidence/code-findings.md` (C01–C08, N01–N11 headings).

| Family | Count | IDs |
|:--|--:|:--|
| CH | 32 | CH-001–CH-008, CH-101–CH-108, CH-201–CH-208, CH-301–CH-308 |
| A | 25 | A01–A25 |
| N | 11 | N01–N11 |
| C | 8 | C01–C08 |

Reconciled against coverage owner columns. No N12+ minted: every new observation in P00.1–P00.3 maps to an existing ID (PD-* → N05/N06/C02/C03/C04/C05).

## Duplicate / primary links

| Secondary | Primary | Why both IDs stay |
|:--|:--|:--|
| CH-001 | C07 | C07 is the ambient-context correction; CH-001 remains the isolation obligation. |
| CH-006 | C06 | C06 blocks a false shared-table inference; CH-006 remains the isolation obligation. |
| CH-008 | N04 | N04 is the static defect; CH-008 is the tuple/monotonicity close criterion. |
| CH-106 | C08 | C08 corrects exactly-once wording; CH-106 remains transport proof. |
| CH-208 | N09 | N09 is the json/jsonb docs miss; CH-208 is the schema/docs close criterion. |
| CH-302 | N06 / C02 / PD-SNAPSHOT | Snapshot described as present; spec exists; gate absent. |
| CH-303 | C01 / N05 | C01: job exists. N05: matrix drift. CH-303: real concurrency on that job. |
| A04 | N01 | Unique-violation classification vs aborted-transaction path. |
| A05 | N07 | Global outbox vs panel connections. |
| A10 | N04 | Concurrent mark-read vs backward cursor. |
| A02 | N06 / C03 | Dependency direction vs docs-ahead core split. |

## C01–C08 verdicts

### C01 — PostgreSQL CI already present

Status `confirmed-static`. `.github/workflows/ci.yml` defines `test-postgres` with PostgreSQL 16.
`findings/P00/package-support-matrix.md` records the job as CI-configured, not executed.
**Guard:** CH-303 and N05 must not be implemented as “create PostgreSQL CI”.
Next proof: P02.2/P02.3 real two-session races on the existing job.

### C02 — SemVer/snapshot spec exists

Status `confirmed-static`. Policy and snapshot documents exist. P00.2 `PD-SNAPSHOT` shows the executable gate is absent.
Do not treat missing CI as missing policy, and do not treat the document as an implemented gate.

### C03 — Core-boundary docs vs code

Status `confirmed-static`. `docs/architecture/core-boundary.md` describes companions; webhooks/attachments/presence/search still live in `packages/core`.
Today's core is not the target product boundary.

### C04 — MySQL is not a support promise

Status `accepted-decision`. Installation is PostgreSQL-first + SQLite. Matrix row `db-mysql` is unsupported/unknown.
Audit text mentioning MySQL does not add a tested platform.

### C05 — Empty tags do not prove zero consumers

Status `accepted-decision` via P00.3 `migration/deprecation`.
Local tags empty; remote tags advertised empty; Packagist/npm not-found = `no-public-record`; GitHub releases/packages `inaccessible`; private consumers `unknown`.
**Guard:** never word those observations as proof of no users. `zero-legacy` stays closed.

### C06 — Connection identity, P03.3

Status `confirmed-static`. Dedicated tables and shared-table tenancy are different contracts.
Absence of `where(panel)` does not prove leakage on dedicated tables.
**Next proof owner: P03.3** named connection on repositories, locks, migrations, transaction boundary.

### C07 — Ambient context, P03.2

Status `confirmed-static`. Request/job `scoped` binding does not isolate nested send in one lifecycle.
**Next proof owner: P03.2** explicit OperationContext through nested operations.

### C08 — Delivery intent vs fan-out, P06.1–P06.2

Status `confirmed-static`. One committed domain transition is not one network delivery.
Replace “broadcast/push exactly once” with “no duplicate delivery intent + documented retry/dedup”.
**Next proof owners: P06.1–P06.2.**

## N01–N11 verdicts

None are `confirmed-runtime`. Code-findings already labelled N01–N05, N08, N09, N11 as static; N07/N10 remain hypotheses.

| ID | Status | Why | Next |
|:--|:--|:--|:--|
| N01 | confirmed-static | PersistMessage unique-violation path has no savepoint; PG 25P02 risk | P04.2 |
| N02 | confirmed-static | claimPending commits dispatched before fanOut | P06.2–P06.3 |
| N03 | confirmed-static | cache claim before transaction | P04.4 |
| N04 | confirmed-static | cursor may move backward; unknown up_to → latest | P05.5 |
| N05 | confirmed-static | Pest 4 / PHP 8.2 / Laravel 13 vs labels; not 'missing Postgres job' | P02.1 |
| N06 | documentation-drift | snapshot and core-split described as present | P09/P11 |
| N07 | hypothesis | global webhook routing may be intended | P06.1 + P03.3 |
| N08 | confirmed-static | thin event overwrites known client fields | P07.5 |
| N09 | documentation-drift | json() documented as jsonb | P08.1 |
| N10 | hypothesis | order axes not a confirmed bug | P01.4 / P05.1 |
| N11 | confirmed-static | eager attachments vs optional table | P03.5 |

## F/UX reachability

Every F01–F14 and UX01–UX07 maps to at least one obligation:

| ID | Obligations |
|:--|:--|
| F01 | CH-001, CH-006, A08, A20, N06, N07, C06, C07 |
| F02 | CH-001, CH-205, CH-206, A21, N11, C07 |
| F03 | CH-002, CH-101 |
| F04 | CH-004 |
| F05 | CH-005, CH-006, CH-106, CH-303, A05, N01, N02, N07, C06, C08 |
| F06 | CH-002, CH-003, A04, N01, N03 |
| F07 | CH-007, CH-008, CH-102, CH-108, A10, A13, N04, N10 |
| F08 | CH-105, CH-106, A07, N02, N08, N10, C08 |
| F09 | CH-101, CH-103, CH-105, CH-201, CH-203, A03, N08 |
| F10 | CH-102, CH-103, CH-104, CH-302, A03, A09, C02 |
| F11 | CH-202, CH-204, CH-207, CH-208, CH-304, A01, A02, N03, N06, N09, N11, C03 |
| F12 | CH-306, A05, A08, A16, A17, A18, A19, A20, A24, N07 |
| F13 | CH-107, CH-301, CH-305, CH-306, A06, A12, A15, A24 |
| F14 | CH-202, CH-208, CH-302, CH-303, CH-307, CH-308, A03, A14, A22, A23, A25, N05, N06, N09, C01, C02, C03, C04, C05 |
| UX01 | CH-308, A02, N11 |
| UX02 | CH-002, CH-008, CH-106, N04, N08 |
| UX03 | CH-001, CH-005, CH-006, C06 |
| UX04 | CH-007, CH-203, CH-204, A11, A12, A13, A17 |
| UX05 | CH-201, CH-304, A01 |
| UX06 | CH-106, CH-301, N02, C08 |
| UX07 | CH-202, A09, A14, A22, C05 |

## Contradiction scan

Scan across `obligation-register.md`, this file, and `coverage.md`:

| Topic | Sources | Resolution |
|:--|:--|:--|
| PostgreSQL CI | audit CH-303 vs C01 vs N05 | C01 wins: job exists. CH-303 = concurrency on that job. N05 = matrix/label drift. |
| Zero consumers | empty tags vs C05 vs P00.3 | C05/P00.3 win: migration/deprecation; unknown private use. |
| Panel leak | missing where(panel) vs C06 | C06 wins: dedicated vs shared are different; P03.3 owns connection identity. |
| SendContext | CH-001 vs scoped binding vs C07 | C07 wins: ambient scoped is insufficient; P03.2 owns context. |
| Exactly-once delivery | audit wording vs C08 | C08 wins: intent uniqueness + retry/dedup, P06.1–P06.2. |
| Snapshot gate | api-snapshot.md vs PD-SNAPSHOT vs C02 | Both true: spec exists, gate absent. CH-302 documentation-drift. |
| Core split | core-boundary.md vs core code vs C03 | C03/N06: docs-ahead. |
| MySQL | audit mention vs C04 vs matrix | C04: unsupported/unknown. |
| json vs jsonb | installation.md vs N09 | N09/CH-208 documentation-drift. |
| Compatibility aliases | CH-202 vs P00.3 | Aliases not unconditional under migration/deprecation. |

Unresolved contradictions: none.

## Must not infer

- Registry not-found ≠ no installs.
- Empty tags ≠ zero-legacy.
- Existing Postgres job ≠ GREEN concurrency proof.
- Static code path ≠ confirmed-runtime.
- Historical `Done` in older notes is not P00 evidence.
- Shared-table tenancy is not implied by CH-006.
- Exactly-once network delivery is not implied by one domain event.

