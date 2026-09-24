# P01.1 source register

Reuse `research/sources.md` S01–S42 when still applicable. Rows below are either newly version-checked official pages or explicit P00 carriers. Perplexity P01-Q01 discovered candidates; status `D` only after the direct fetch in `research/P01-query-log.md`.

Checked: 2026-09-23. CI Postgres is 16; do not cite PostgreSQL `current` (18) as the support version.

| ID | Source | Status | Version / date | Access | Serves | Notes |
|:--|:--|:--|:--|:--|:--|:--|
| P01-S01 | [PostgreSQL 16 Transaction Isolation](https://www.postgresql.org/docs/16/transaction-iso.html) | D | 16 | 2026-09-23 WebFetch ok | Q-P01-016, D10, F07, N10 | Statement snapshot vs transaction snapshot. Not a display-order algorithm. |
| P01-S02 | [PostgreSQL 16 Sequence functions](https://www.postgresql.org/docs/16/functions-sequence.html) | D | 16 | 2026-09-23 WebFetch ok | Q-P01-016, D10 | `nextval` not rolled back; not gapless; not commit position. |
| P01-S03 | [Laravel 12 Service Container](https://laravel.com/docs/12.x/container) | D | 12.x | 2026-09-23 WebFetch ok | Q-P01-010, D07, C07, F01 | Replaces relying only on GitHub raw S04. `scoped` ≠ nested-operation isolation. |
| P01-S04 | [Matrix CS API v1.16 txnId](https://spec.matrix.org/v1.16/client-server-api/) | D | v1.16 | 2026-09-23 WebFetch ok | Q-P01-012, D08, F06 | Comparison only. Device+endpoint scoped retry identity. Not a Chatom requirement. |
| P00-BASE | `findings/P00/baseline-register.md` | L | HEAD `f87659f` | P00.5 closed-green | all Q | Authoritative P00 index. |
| P00-DOWN | `findings/P00/downstream-inputs.md` | L | 2026-09-23 | P00.5 | D01–D03, C05–C08 | P01/P02 contract. |
| P00-MODE | `findings/P00/compatibility-mode.md` | L | `migration/deprecation` | P00.3 | Q-P01-025, D02, C05 | Conservative compatibility. |
| P00-SURF | `findings/P00/public-surface-inventory.md` | L | P00.2 | source only | Q-P01-026–032, F09–F10 | No runtime snapshot. |
| S01–S42 | `research/sources.md` | mixed D/P | 2026-09-22 | prior plan research | see that file | Reused; P-status rows stay `[UNVERIFIED]` unless re-read. |

S07 (AWS Builders Library) and S15–S16 (Zulip) remain `P` / fetch-failed. They are not used as sole grounds for any Q row.

S33 (OWASP Multi-Tenant) remains `P`. F01 uses local scope analysis plus S21 (`D`).
