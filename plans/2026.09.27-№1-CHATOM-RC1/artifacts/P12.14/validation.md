# P12.14 validation — 2026-10-08

Executor: codex/gpt-6.1-sol/medium; provider-attested session `01a119c5-34c3-7bf2-82d5-02739750508f`. Review mode none. Current Task plan.py lifecycle replaces the stale installed plan-work adapter. All six acceptance checks pass. Final CI and infrastructure qualification ran exclusively on the mirror.

## Candidate

[source-fingerprint.json](source-fingerprint.json) binds 2,579 source/test/tool/config files to the local base revision and the exact mirror snapshot. Foreign initial changes (bench/bin/check-sweep.php, ModelEntryPointsTest.php and prior generated plan views) retain their owner and stay outside this item's commit. The mirror tests the actual candidate bytes including the existing worktree source state. [tools.json](tools.json) records local tool versions; fresh mirror dependencies and actual commands are retained in mirror logs.

## Acceptance evidence

| Check | Actual execution | Outcome / evidence |
| --- | --- | --- |
| V1 | `composer quality:php` (the exact Pint, analyse, Rector, test:types and final all-mode policy sequence) | exit 0; `V1-final.log`; type coverage 100.0%; PHPStan 2.3.0, Rector 2.7.0; earlier successful passes retained, then repeated only after mirror-proven source corrections |
| V2 | `composer test:api-manifest && composer test:api-classification && composer test:contracts && composer test:ownership` | exit 0; `V2.log`, `V2-corrected.md`; final clean generation/check and manifest tests pass after correcting 12 stale platform.config paths; native type inventory unchanged (`manifest-semantic-diff.json`); final mirror repeats manifests/classification, contracts and ownership successfully |
| V3 | `pnpm quality:js` | local initial exit 0 (`V3.log`); final build-first gate and existing client checks pass on Node22/24 in mirror run 37724767237; both JS jobs are success (`mirror-js-qualified.json`), while the unrelated PHP support-doc gate in that run failed and was repaired |
| V4 | `php8.4 scripts/mutation.php --package=all --config-check` | exit 0; `V4.log`, `V4-corrected.log`; no production score claim, per D31 |
| V5 | Mirror CI/workflow/infrastructure qualification | Final runs [37727419381](https://github.com/axiomik/chatom-mirror/actions/runs/37727419381) / [37727423462](https://github.com/axiomik/chatom-mirror/actions/runs/37727423462) both SUCCESS; `V5-final.log`, `mirror-ci-final.json`, `mirror-infrastructure-final.json` and full logs; mirror-only actionlint, no local CI simulation |
| V6 | `composer test:docs-claims && php8.4 scripts/bc-check.php --mode=self-test` | exit 0 (`V6.log`); final docs claims exit 0 after owning source corrections (`docs-claims-final.log`); unchanged native BC controls reused |

## Additional affected validation

- Six affected planner controls pass: poll source closure, testkit harness, mutation harness/all owners, docs-only explicit empty selection, JS tooling and missing-base refusal (`affected-controls.json`). Config/workflow/bench selection retained after removing the old unconditional PHP checks (`affected-config-control.log`, `affected-bench-control.log`). Scoped Pint and shell syntax checks pass.
- The real testkit wrapper exits 0: root harness plus owning units, 22 tests/87 assertions, dependency analysis green (`testkit-wrapper.log`). Fresh Testbench uses an explicit test User model. The original configuration failure is preserved in `testkit.log`.
- Root viewer/doctor/plugin/testkit scope: 99 passed, 26 platform skips, 336 assertions (`affected-tests.log`). Core receipt/read scope: 27 passed, one platform skip, 83 assertions. Webhooks: seven passed/24 assertions. Voice: 18 passed/34 assertions. Forum vote/null compatibility: 17 passed/118 assertions. Activity repair: five passed/11 assertions. Their owning logs retain exact outputs and exit files.
- Forum's initial clean-skeleton run used the framework's database cache default and failed for a missing cache table; the corrected disposable profile uses CACHE_STORE=array (`forum-affected-tests-corrected.log`). No product cache behavior was changed; the separately corrected core manifest is described below.
- Mutation report controls independently reject security MSI94, consistency MSI89 and general covered MSI89.9 despite total MSI89.9 passing its 75 floor. Focused local check exits 0; final mirror control suite is retained in `mirror-controls-qualified/` and its run log. Public trait typing/history/strictness, missing/stale reports, missing widget/runtime coverage, private Knip orphan, public any and BC refusal controls run through the shared disposable sensitivity harness.
- Support-doc version and declaration controls exit 0 (`support-matrix-positive.log`, `support-matrix-negative.log`): supported patch versions remain accepted; unsupported PHP/Laravel/PostgreSQL/MySQL families and a MariaDB support claim still fail. Platform axes/constraints remain unchanged.

## Mirror failure ledger

1. Configured ax1oma/chatom-mirror attempts 37723504166 / 37723509997 could not start runners: GitHub billing/spending refusal. Actual qualification uses the prior owner-designated axiomik mirror.
2. axiomik candidate db867724: CI 37723685774 failed because fresh PHPStan2.3 detected 11 unused parameters/assignments and JS lint ran before package export declarations were built. Infrastructure 37723690362 failed before new controls completed. Initial raw logs are preserved.
3. Candidate c8fc6113: PHPStan source repair passed; fresh Rector suggested two additional rewrites. JS quality passed on Node22/24, then existing check-clients failed because its wire generator had no PHP Composer autoload in JS jobs. Infrastructure 37724024821 passed workflow/PHP controls then exposed the missing JS declaration build prerequisite; its PHP controls were 87 tests/214 assertions and artifacts are retained.
4. Candidate 65f621b6 infrastructure 37724459954 was cancelled while queued after a newer source/config candidate superseded it; it is not GREEN evidence.
5. Candidate 04f978e4: infrastructure 37724771202 GREEN, PHP aggregate GREEN, JS jobs GREEN; existing support-doc scanner rejected historical patch versions and literal driver declaration vocabulary. Candidate ab3b8e14 infrastructure 37725080676 GREEN with the additional independent mutation floor controls.
6. Candidate 7bd11cf9: infrastructure 37725571454 GREEN; CI 37725567635 passed PHP/support gates and exposed stale core API snapshot config defaults. Clean app probes proved current source defaults are correct and the frozen metadata is stale. Deterministic generation now uses the clean harness; exactly 12 platform.config paths corrected, native type inventory unchanged (manifest-semantic-diff.json). Final candidate 67752d58 passed both 37727419381 / 37727423462. Manual skip_js explicitly reuses the previous GREEN JS jobs after PHP-only tool/CI changes; default PR/scheduled JS gates still run.

Private unused parameter/assignment repairs, explicit PDO release via unset, safe ActivityRebuilder nullsafe access and ForumPostVote early return preserve public/native/wire contracts. The forum regression proves stored null and zero values stay unchanged; no thresholds, source roots, baseline, blanket ignores or unsafe casts were introduced.

## P13 handoff and remaining qualification

[quality-reconciliation.md](quality-reconciliation.md) maps every P12 item/outcome to checks/evidence, retains D34's exact mixed-boundary exceptions and supplies concrete P13 commands. Full product/all-package/database suites, production mutation MSI, report convergence and all-package BC preparation remain P15 under D31. Release BC enforcement stays P14 with an explicit tag baseline. P11.5 deviations remain unchanged: only three A/A runs are recorded; experiments 4/5 and local calibrated policy remain unqualified after PostgreSQL SIGILL/kernel Machine check failures. No publishing, origin push or independent review occurred.
