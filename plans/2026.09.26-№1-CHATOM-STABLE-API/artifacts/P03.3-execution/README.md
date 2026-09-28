# P03.3 execution

Applied C01/S01/S02 in the prescribed js → php → docs order: 49 JavaScript files, 482 PHP-channel files, 50 documents; 70 PHP paths and one docs path moved. CSS spacing tokens use `--chatom-spacing-*`; product classes, config, schema discriminators, wire fields, query selectors, commands, stubs, clients and docs use Space. The 16-row UI exception table is unchanged. No other glossary rules were applied.

## Validation

- PHP 8.4.25, sequential suites; SQLite `:memory:` with the existing test guard. Composer check passes lint, PHPStan, Rector and 608 tests (4 PostgreSQL-only skips, 3935 assertions).
- All package-owned suites and dependency analysers pass: 1242 tests passed, 35 skipped. No new suppression or compatibility alias.
- PostgreSQL 17 Golden suite: 83 passed, 1329 assertions, including the full schema golden. A fresh private network and disposable `*_test` DB were created, PDO preflight proved actual DB = configured DB and SELECT 1, and all owned containers/network were removed.
- Golden map has 16 entries, reason D23 Panel→Space. A single apply-map to the exact input commit reproduces all 100 current Golden JSON files byte for byte, including schema identifier order. Application output is never mapped.
- Golden regression (16 assertions) and sensitivity checks reject unapplied/dead entries, key collisions, changed response status, uncovered routes, actual-output mapping and CI writes. SQL index identifiers, cumulative application and schema sort order are covered. The PHP image lacks rg, so the sensitivity script used a shell rg fallback to grep -E with the same -q selectors.
- Node v24.12.0 / pnpm 12.6.0: recursive typecheck, tests, build and package lint pass. The client snapshot retains the same 118 renamed lines; only their order was regenerated.
- PHP API snapshot was regenerated twice deterministically; its complete contents equal the input after S01/S02 plus ordering. Generated API reference and positive/negative docs-claim gates pass.
- Term verification passes all three channels. The UI-corruption scan is empty. Scope collision preflight: 0 collisions.
- Accumulated PHPStan rename map and phase-base shrink-only guard pass, with the same one baseline entry. The default-main check remains a pre-existing RED and is retained separately, as explicitly accepted by D38/D39/D40.
- Plan lint has no new findings; three older foreign findings remain (two P01 Completion Notes and the absent read-budget contract). The P03.3 terminal-producer Input now points to the closed producer evidence.

## Mechanical corrections

D40 accepts the corrected map checker/applicator, its regression/sensitivity checks, the two Golden PHP harness spelling updates, the residue comparator's use of the accepted key map with unchanged regex/count limits and negative controls, and two domain test comment rewordings that avoid false positives in the UI scan. See the decision for the owner-delegation source. No UI exception was added or widened.

The first package-core run encountered stale migration copies published into Testbench's generated vendor application by the previous item. Those generated copies were cleared and the complete package suite rerun GREEN; source migrations retain their original DDL apart from the authorized names.

Fresh independent full review: **review: cursor/grok-4.6 GREEN**, high effort, fresh Cursor session `87b2d35d-9b11-4f46-9c04-775cf6817dc6`. No blockers; review-round1.md and raw provider result are retained. This record does not claim a new independent plan-design audit.

## Workspace cleanup

At the owner's request, removed completed temporary consumer projects, old runs, package archives, Composer cache and obsolete logs from var: 8.1 GB → 428 KB immediately after cleanup. Current-item logs and the base commit file were preserved; final scratch copies will be removed after review.
