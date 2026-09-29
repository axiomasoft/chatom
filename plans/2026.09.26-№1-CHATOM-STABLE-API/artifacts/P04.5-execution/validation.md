# P04.5 validation

Environment: own worktree vendors, Docker `chatom-test-php84`, APP_ENV=testing, SQLite :memory:, serial PHP suites; Node v24.12.0 / pnpm 12.6.0. The sensitivity run mounts the host ripgrep binary read-only because the PHP image has no rg.

- Baseline entry had `violations: []`; file and update mode removed. `test ! -e tests/Arch/api-classification-baseline.json && ! git grep -n CHATOM_UPDATE_API_BASELINE -- ':!plans'` exits 0. Consumer example test also has no baseline fallback.
- `composer check`: Pint, PHPStan, Rector dry-run and root Pest pass; 632 passed, 4 expected PostgreSQL-profile skips (`composer-check.log`).
- `composer test:packages`: every package test suite and dependency analyser passes (`packages.log`); database-profile skips remain explicit.
- `composer test:golden`: 84 passed, 1 expected PostgreSQL schema skip (`golden.log`). No wire fixtures changed.
- `php scripts/golden.php check-map`: GREEN (`golden-map.log`).
- `bash scripts/test-quality-sensitivity.sh`: exits 0; GATE-API rejects an unclassified probe; existing negative controls pass (`sensitivity.log`). The script explicitly skips its optional DB-guard control because its legacy test path is absent; this is not a database proof.
- `pnpm -r typecheck`, `pnpm -r test`, `pnpm -r build`: all exit 0 (`js-*.log`).
- ErrorCodesTest: 2 passed (`errors.log`).
- Final generator delta: Pint check; API classification 2 passed, GlossaryTest and generated-reference tests pass; manifest check 3 passed; docs claim gate ok (316 fences, 15 claims); `--php-api` generation and `--check` green (`generator-final.log`). This covers the constants rendering and final reference prose delta after the full phase run.
- Consumer example delta: its strict public-surface test and affected classification/glossary/reference checks pass (`delta.log`).
- `crosscheck-p04.php --final`: 264 types (146 API, 70 SPI call, 48 SPI implement); unclassified=0, internal_leaks=0, foreign_internal=0. All 17 DEVIATION lines are covered by D-P04-X09–X13 (`focused.log`, `delta.log`, `artifacts/P04/classification-final.tsv`).
- Self-check: generated types, signatures, public properties, constants and enum cases come from manifests in deterministic Composer/layer/FQCN order. SemVer layer table is copied verbatim from the design dossier; facade claim points to the generated page. Exact glossary wire-value preserve is D-P04-X14.

Plan-lint baseline before closure: six existing errors (`plan-lint-before.log`): predecessor write-site notes P01.1/P01.2/P04.2/P04.4, missing root read-budget-v1 contract, and prior handoff's `run-items` Next literal. `plan-lint-open.log` is byte-identical to the baseline: no new errors. Closure regenerates owning projections and updates handoff; final lint must add no new errors. No old execution evidence is invented to repair predecessor notes.

Product input hashes: `product-sha256.json`. Independent A04 checkpoint report: `A04-review.md` (required before terminal closure).

## Terminal bookkeeping result

- A04 finalized GREEN, no findings (`A04-review.md`). P04.5 and P04 closed GREEN; write-site receipts are recorded in `write-site.json` and the canonical codes are projected into the item state.
- D46 repairs only the three exact references to the relocated ConfigurationCompilerTest in P05.1, rebinds existing finished-design/GREEN audit lineage and resolves `bundles/P05.1.json`; no P05 implementation started.
- Final plan-lint: four historical predecessor write-site note errors (P01.1/P01.2/P04.2/P04.4), zero new errors (`plan-lint-final.log`). Previous handoff error is fixed; read-budget is no longer a live gate after phase closure. Item/decision/status/closure/selected-bundle freshness and terminal delivery are verified through the runtime.
- Cleanup limitation: security.safe-dirs rejected removal of six stopped Docker containers created by this invocation; they have no running services.
