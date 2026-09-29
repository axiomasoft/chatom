# P05.5 — lifecycle validation

## Outcome

Container adapters use `bind`; `ChatManager` and the public `Chatom` root use `scoped`; immutable definitions and the readonly event family table remain shared. No static properties remain in package source. Testkit preserves static public entrypoint signatures through application-owned resources that survive configuration/scope reset until teardown.

The owner approved the dependency-chain correction and dossier amendment (D51, D-P05-19). The global design fingerprint changed materially. The prior design audit is not rebound: current design finish and independent design audit must precede P06.1. See design-gate.json.

## Completed checks

| Carrier | Result | Evidence |
| --- | --- | --- |
| PHP 8.4 Composer check (lint, PHPStan, Rector, API/config generation, root tests) | exit 0; 692 passed, 4 skipped; 4395 assertions | composer-check.log |
| Package suites and package dependency checks | exit 0; all suites GREEN | packages.log |
| Golden suite | exit 0; 84 passed, one PostgreSQL schema check skipped | golden.log |
| Focused lifecycle, provider registration, residue and API manifest | exit 0; 16 passed; 642 assertions | focused.log |
| Source static-state scan and negative controls | no static properties; exact forbidden Request/static/scoped captures detected | static-state.log, focused.log |
| Artifact consumers, PHP 8.4/Laravel 12 and 13 | all 14 rows GREEN, including PostgreSQL | consumer-matrix.log, consumer-cache-parity.json, tests/Consumer/receipts/*.json |
| Laravel comments reference consumer | exit 0; GREEN; core packed artifact matches matrix receipt | laravel-reference-consumer.log, tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json |
| Documentation claims | ok=true; 317 fences, 15 claims | docs-claim-gate.log |
| Public PHP API manifest | generated and exact-match check GREEN | api-manifest.log, composer-check.log |
| Shell syntax, diff whitespace, final changed-test Pint | exit 0 | scripts/test-consumer-install.sh, var/P05.5/pint-final.log |

The daemon tests use the real database queue worker with stop-when-empty/max-jobs=2; they hold references to prove new manager/root identity, unchanged RuntimeDefinitions, and absent previous actor array-presence state. The restart test leaves the second job queued and starts a second daemon worker. HTTP tests exercise actual request actor/space boundaries and public realtime state, plus resource cleanup after configuration and scope reset. Companion driver registration is checked after scope reset; string repair singletons are included in the architecture scan.

## Consumer proof and harness correction

For each matrix application, the success/settings/digest markers exist and uncached, optimized, cleared output is byte-identical. The Chatom cache is created by optimize and removed by optimize:clear. A dedicated disposable PostgreSQL 18 cluster on port 55455 used only chatom_p055_test; readiness/database identity were checked, then the cluster was stopped after successful matrix completion.

An earlier matrix run was rejected during evidence inspection: Laravel reported an unknown smoke actor yet returned process code 0. The corrected fixture extends the consumer User model so its default actor provider recognizes it. Smoke catches Throwable and exits 1; the runner requires success and digest markers before producing receipts. An intentionally invalid actor now returns exit 1 (smoke-negative.log). No runtime configuration mutation or definitions recompilation was added to make optimized smoke pass. Only the corrected final matrix is accepted as GREEN evidence.

## Independent review

Initial fresh actor: Cursor grok-4.7-high, context a1b841ce-130e-4d93-8763-e5c3054f9b75; executor Codex gpt-6-sol/high. Round 1: no source defects, validation pending; future-regression gaps repaired in tests. Round 2 rechecks final changed delta and completed validation. Candidate file hashes and diff SHA-256: review-candidate.json. Final result: **review: cursor/grok-4.7 GREEN**. The reviewer independently confirmed final candidate hashes, completed Composer/package checks, and all fourteen applications against the parity evidence (review-round-2.md).

## Limits and continuation

Root/package/golden suites use the configured isolated SQLite profile; PostgreSQL-specific suite cases retain their existing platform skips. The real artifact consumer PostgreSQL row ran and passed. Actual Octane smoke remains PLAN3.P14 by P05.5 scope. TypeScript source/exports were unchanged.

Next gate: task:plan-design 2026.09.26-№1-CHATOM-STABLE-API finish, then current-fingerprint independent design audit. Next product admission after GREEN: task:plan-run 2026.09.26-№1-CHATOM-STABLE-API P06.1. The owner-requested P01/P02 audit follow-up remains preserved in handoff.md.

## Closure runtime repair

The initial finalizer reached delivery and exposed the Task phase fingerprint parser rejecting a nested brace path already declared by P05.1. The owning Task source was corrected at swissknifeman commit `872e45f1`; tracked-member fingerprint tests now cover nested paths, expansion bounds and escaping paths. Task validation passed 1245 tests plus compile/shell/publication/projection checks; final focused gate suite passed 26 tests. Existing unrelated Task worktree changes were preserved. Recovery reused the same P05.5 durable terminal and completed only phase closure/delivery; no new implementation attempt, product test replay or design-audit rebind.

Final plan lint with baseline/gate=new: exit 0, zero introduced diagnostics; seven existing missing write-site annotations remain in historical P01/P04/P05.2–P05.4 Completion Notes (plan-lint.log). P05.5 carries actual allow/allow write-site evidence.
