# P10.3 doctor evidence (CH-301)

**Item:** P10.3  
**Date:** 2026-09-25  
**Affirms:** D25 E-DOCTOR, CH-301, P03 CAP-004

## Command

`php artisan chatom:doctor {--format=text|json} {--panel=}`

Read-only. Exit `0` when no error-severity findings; `1` when any `error` row
exists. Warnings (drift, DLQ) do not fail the process. JSON keys are stable:

`ok`, `panel`, `generated_at`, `findings[]`, `slices{DOC-*}`.

## Slices

| Slice | Source | Codes |
|:--|:--|:--|
| DOC-CONFIG | `ConfigurationDiagnostics` CAP-* plus recorder class existence | CAP-*, DOC-CONFIG-001/002 |
| DOC-CONNECT | compiled panel connection vs `database.default`; `select 1` probe | DOC-CONNECT-001 error, DOC-CONNECT-010 info |
| DOC-SCHEMA | `PanelTablesBuilder::expectedTables` | DOC-SCHEMA-001 missing table |
| DOC-INDEX | `PanelTablesBuilder::operationalIndexes` (QRY-* owners, roster_idx) | DOC-INDEX-001 missing, DOC-INDEX-010 table absent |
| DOC-BACKLOG | due / leased / dead / suppressed aggregates | DOC-BACKLOG-001 warning when dead > 0; 010 when tables absent |
| DOC-DRIFT | `PRJ-MEMBER-COUNT` vs active seats | DOC-DRIFT-001 warning; emits SIG-PROJ-DRIFT |
| DOC-WORKER | `lease_seconds` > `timeout`; scheduler presence | DOC-WORKER-001 error; DOC-WORKER-010 info if relay unscheduled |

Doctor never prints signing secrets, URLs with userinfo, message bodies, or
drifted row ids. Detection of drift is not a write and is not repair (P10.4).

## Evidence

| Obligation | Proof |
|:--|:--|
| CH-301 JSON + human | `tests/Feature/Diagnostics/DoctorCommandTest.php` |
| Zero writes | same; query listener rejects INSERT/UPDATE/DELETE during doctor |
| Seeded secrets absent | endpoint `signing_secret` and URL userinfo missing from both formats |
| Worker lease | timeout ≥ lease → DOC-WORKER-001, exit 1 |
| Drift without ids | member_count checksum → DOC-DRIFT-001, channel id absent from JSON |
| CAP-* reuse | DOC-CONFIG wraps P03 `ConfigurationDiagnostics` |
| Connection failure | undeclared panel connection → DOC-CONNECT-001 and exit 1; database slices carry `skipped_connection_failed` while worker/config diagnostics remain available |
