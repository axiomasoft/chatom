# P02.8 execution — GREEN

Docs and generated agent context now describe the actual Composer package graph and colocated JS. Ownership is strict with no baseline. The new core residue gate enforces exact patterns, nonzero counts and shrink-only limits; the Legacy gate requires documented removal owners for every temporary interface.

D37 is accepted by the repository owner (`brief/02-D37-owner-authorization.md` and `decisions/D37-core-residue-inventory.md`). Its three exact entries cover four pre-existing producer omissions. Production PHP, public API and wire behavior remain unchanged. The proposed JSON files and initial RED log are historical; the active manifest is `tests/Arch/core-companion-residue.json`.

## Current checks

- `check.log`: Composer lint, PHPStan, Rector and root suite GREEN: 606 passed, four existing database-specific skips.
- `arch.log`: all 75 architecture cases GREEN (PHP memory limit lifted as in the root Composer harness).
- `sensitivity.log`: live positive prerequisite and all ownership/residue/Legacy negative controls GREEN; controls reject unlisted rows, inventory growth, stale entries and excess counts.
- `packages.log`, `golden.log`: all package checks GREEN; golden 82 passed, one existing PostgreSQL-specific skip.
- `js.log`: frozen install, build, typecheck, tests and all package publication checks GREEN on Node 24.12.0/pnpm 12.6.0.
- `docs-build.log`, `docs-claims.log`: VitePress build and positive/negative claim gates GREEN.
- `consumer-matrix.log`, `consumer-summary.json`: all 14 declared matrix rows GREEN, including the isolated PostgreSQL test database; `laravel-consumer.log` proves reference consumer source/archive consistency.
- `archive-head.json`: exact committed HEAD archive proof for all ten source packages, with no JS/npm/test harness/cache files.
- `plan-lint.log`: no new diagnostics against `plan-lint-baseline.log`; historical P01 write-site notes and read-path/read-budget/Next lint mismatches are visible non-gating baseline.

The D37 activation only changes the test inventory and decision carriers, so earlier package/JS/consumer evidence remains current. The affected live Arch, sensitivity and complete Composer checks were rerun after activation.

## Bounded supporting repairs

The agent-doc generator preserves existing provider-managed appended blocks and passes its idempotent check. Archive/source hashing excludes `.phpunit.cache`: an observed nondeterministic consumer archive mismatch was caused solely by test-run history. `source-hash-sensitivity.log` proves cache churn is ignored and real package manifest changes still invalidate receipts. All ten package archives now exclude this cache.

No new independent audit was admitted for this reversible documentation/gate task. `design-bookkeeping-rebind.json` preserves the prior independent design review provenance for the unchanged check commands (delimiter repair) and phase completion prose; `design-bookkeeping.diff` records the exact nonmaterial delta. Phase closure uses the runtime assurance policy and current GREEN acceptance. Historical waiting-owner receipts describe the earlier authority boundary and are superseded by the final terminal receipt.
