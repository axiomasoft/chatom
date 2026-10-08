# P12.13 — validation (2026-10-08)

Status: acceptance V1–V5 GREEN. Preparation only; all-package/release qualification remains P15.5/P14 (D31).
Executor: codex/gpt-6.1-sol/high, session 01a119b0-a6a2-7e32-99cd-16322ea54e14. Review mode none.

## Source and tool

- HEAD: `c8d4cba1b6d70476067043f4bc0b0d6414b90d2b`; HEAD^: `b7c9a2b705f9a2db3218516c81a425d5df8fcb56`. Both refs resolved before archive; no source checkout changes.
- PHP 8.4.26; Roave 8.23.0; isolated Composer project `tools/bc-check`.
- Installation: `composer --working-dir=tools/bc-check update --no-interaction --no-progress` — exit 0, `tool-install.log`.
- CLI: `php8.4 tools/bc-check/vendor/bin/roave-backward-compatibility-check --help` — exit 0, `tool-help.log`.
- Tool dependencies and installed source dependencies: `same-core-complete/report.json`, `previous-core-complete/report.json`.
- Root Composer require/require-dev/autoload/repositories unchanged; the only root change adds `test:bc`.

## Acceptance

| Check | Actual command (repository root) | Exit | Evidence |
| --- | --- | --- | --- |
| V1 | `php8.4 vendor/bin/pest tests/Unit/Quality/BcSnapshotsTest.php` | 0; 7 tests, 39 assertions | `V1.log` |
| V2 | `php8.4 scripts/bc-check.php --mode=self-test --output=plans/2026.09.27-№1-CHATOM-RC1/artifacts/P12.13/self-test-complete` | 0 | `V2-complete.log`, `self-test-complete/report.json` |
| V3 | `php8.4 scripts/bc-check.php --mode=prepare --package=core --from=HEAD --to=HEAD --output=plans/2026.09.27-№1-CHATOM-RC1/artifacts/P12.13/same-core-complete` | wrapper 0, native 0, effective BC 0 | `V3-complete.log`, `same-core-complete/report.json` |
| V4 | `php8.4 scripts/bc-check.php --mode=prepare --package=core --from=HEAD^ --to=HEAD --output=plans/2026.09.27-№1-CHATOM-RC1/artifacts/P12.13/previous-core-complete` | wrapper 0, native 0, effective BC 0 | `V4-complete.log`, `previous-core-complete/report.json` |
| V5 | `composer analyse` and `php8.4 vendor/bin/pint --test scripts/bc-check.php scripts/quality tests/Unit/Quality tools/bc-check/inspect.php` | both 0; 1104 product/bench source files, no PHPStan errors; Pint passed | `V5-analyse.log`, `V5-pint.log` |

Additional affected check: `php8.4 vendor/bin/rector process scripts/bc-check.php scripts/quality/BcSnapshots.php tests/Unit/Quality/BcSnapshotsTest.php tools/bc-check/inspect.php --dry-run` — exit 0, no changes (`rector-final.log`). `git diff --check` — exit 0. Successful root product analysis reused after subsequent tool-only changes; affected unit/controls/Pint/Rector rerun for those changes.

## Owning snapshot proof

Core exports **684 classes**, **286 non-Internal/public classes**, matching its public manifest exactly. Both sides preserve the owning production Composer autoload, production requirements and autoload.files. Source declarations and the isolated BetterReflection Composer locator are reconciled in both directions; missing/foreign exports fail. All package directories from each original revision are archived separately; target at root, other owners under committed `.bc-deps`. Each dependency has its own side version/source/tree; path repository uses copies. Generated scratch locks make actual dependency installation reproducible across Roave clones; machine vendor/locks are never imported from the monorepo. Scratch source commits have no remotes or tags; cleanup is restricted to allocated BC scratch trees and never follows symlinks.

Unit fixtures prove changed dependency content/version/ref belongs to its own side, `.bc-deps` survives the temporary commit, testkit's class/function and autoload.files are included without ApiSurface markers, missing public manifests/exports and dirty owning source fail. Full is explicitly N/A as a source-less metapackage. Real all-package BC installations are deferred by D31; this item claims real core comparison and the per-package collector/controls, not a completed all-package run.

## Real controls

| Fixture | Native CLI exit | Effective BC exit | Result |
| --- | --- | --- | --- |
| Same revision | 0 | 0 | pass |
| Public parameter rename | 3 | 3 | break retained |
| Internal class deletion | 3 raw, 0 after exact native XML baseline | 0 | exact owning Internal declaration excluded |
| Public parameter references an Internal type | 3 | 3 | public declaration retained |
| Simultaneous public Internal-reference break + Internal deletion | 3 before/after baseline | 3 | public diagnostics unchanged |
| Final public parameter rename | 0 | 3 | omitted native check supplied by Roave's own ParameterNameChanged |
| Final Internal parameter rename | 0 | 0 | supplemental native change classified by exact owning declaration |

Ambiguous/unknown declaration messages, including an Internal name followed by an unknown event, fail closed. Missing Roave ref produces a tool error and is rejected (`self-test-complete/tool-error-raw.stderr.log`). Enforce without --from and with --from=HEAD both exit 1 (`refusal-exits.json`); only an explicit existing release-version tag may enter enforce. No tag activation or publishing was performed.

## Defect and exception inventory

1. **Corrected decoder failure:** embedded Composer prints successful-audit summaries before native JSON on core installations. Initial V3 wrapper exits 1 despite native 0 (`V3.log`, `V3-second.log`, `same-core/core-raw.stdout.json`). Recognize only the observed successful-audit prefix, reject all other non-JSON output, retain raw stdout/stderr. Final V3/V4 are green. Raw `.stdout.json` captures may therefore include that prefix; normalized data is in report.json.
2. **Corrected export inventory:** Composer's PSR4 + autoload.files can return the same function twice. Initial V1 has 1 failure (`V1-first.log`); normalize declaration identities while proving complete AST/locator coverage. Final V1 is green.
3. **Corrected tool omission:** installed Roave8.23 final-class branch lacks ParameterNameChanged. Additional real control exposed native exit0 (`V2-accepted.log`, `self-test-accepted/internal-method-raw.stdout.json`). The isolated inspector invokes Roave's native comparator for immediate public methods of owning final classes, preserves native no-named-arguments/internal annotations, merges public breaks into effective exit3, and reports original native exits separately. Public final and Internal final controls are green; no vendor edits or pin changes.
4. **No blanket suppression:** persistent package XML policies have an empty baseline. Run-owned native XML contains only escaped exact diagnostic lines after known message grammar + AST declaration-owner validation. Skipped/error diagnostics are tool failures, never accepted preparation breaks. No thresholds, production source or public contracts changed.
5. **Scope addition:** `tools/bc-check/inspect.php` proves real owning autoload and supplies the omitted native final parameter check; logged in Task.
6. **Commit isolation:** Task helper excludes generated views. Only P12.13 view was clean at invocation; a native scoped commit uses helper-selected paths plus that view. Initially dirty aggregate/previous-item views, `bench/bin/check-sweep.php` and `tests/Feature/Spaces/ModelEntryPointsTest.php` remain outside the commit.

No residual acceptance gap. All-package/heavy suites are intentionally deferred under D31. Independent review was not requested.

Terminal .log captures are normalized for readable Git evidence (ANSI/trailing whitespace only); raw/normalized hashes are recorded in log-normalization.json. Raw stdout .json captures and normalized reports are untouched. The first staged whitespace check caught terminal padding, corrected by this normalization; final staged check passes.
