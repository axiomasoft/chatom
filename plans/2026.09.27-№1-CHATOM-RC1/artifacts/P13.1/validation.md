# P13.1 validation

Executor: anthropic/sonnet-5.5/high. PHP 8.4.26 (`php8.4`). Move report: `move-report.json` (26 moved, 3 deleted, 121 links rewritten, 1 unlinked handled by hand: `release-truth.md` "P09 naming" sentence kept without link).

| Check | Command | Result |
|:--|:--|:--|
| V1 | `php8.4 scripts/docs-claim-gate.php && ... negative` | exit 0; `"claims": 14`; negative set includes `unresolved-symbol.md` |
| V2 | `composer docs:check` | exit 0 (sync 9 published, commands reference, api-reference, config-schema, pipelines, data-model, error-codes, contracts, claim gate + negative) |
| V3 | old-path `git ls-files` / `git grep` | exit 1 — only false positives: `.agents/skills/ecosystem-setup/SKILL.md:50` and `.claude/skills/ecosystem-setup/SKILL.md:50` name `packages/maind/docs/guide/…` (another project, ecosystem-generated, outside scope). No chatom old path remains. |
| V4 | `cd docs && npm ci && npm run docs:build` | exit 0, "build complete" (vitepress v1.6.4) |
| V5 | `pest tests/Consumers/Docs tests/Arch/GlossaryTest.php` + `pint --test scripts tests/Consumers` | 9 passed; pint passed |
| V6 | `grep -c '^### `chatom:' docs/reference/artisan-commands.md` | 21 |
| V7 | `scripts/check-affected.sh --base HEAD` | exit 1 — see below |

## V7 detail (all failures pre-existing / environmental, none in files changed by this item)

- `composer test`: 2665 passed, 1 failed — `Tests\Unit\Quality\LarastanInstanceMethodsTest`. The underlying `phpstan -c phpstan.strict.neon` run on `tests/Unit/Quality/fixtures/larastan-instance-positive.php` reports 11 errors identically at clean HEAD (checked in a detached worktree) → pre-existing (Eloquent `staticMethod.dynamicCall` typing under laravel/framework 13.35.0).
- `composer quality:php`: rc 1, `phpstan` 152 errors, all in `packages/{core,forum}/src` (same `staticMethod.dynamicCall` class); no PHP src was changed here.
- `scripts/check-clients.sh`: rc 1, `size-limit` ENOTDIR on `packages/attachments/dist/vue/index.js/index.js` (build output layout); `pnpm quality:js`: rc 1, knip `ERR_REQUIRE_ESM` under Node v22.11.0 (repo wants >=22.12). Environmental.
- rc 0: `test:api-manifest`, `test:api-classification`, `test:ownership`, `support-matrix-gate`, `pest tests/Arch`, `phpstan-baseline-guard`, `docs:check`.

## Deviations

- Symbol-gate resolver also reads `autoload-dev` PSR-4 (root + packages): `architecture/structure.md` documents `Chatom\Tests\Feature` / `Chatom\Forum\Tests\Unit`.
- Generated commands reference escapes `< > |` in command/option text (`&lt;name&gt;` broke the Vue compiler in `chatom:make-space`).
- `tests/Arch/glossary-forbidden.json`: preserve entries for `docs/packages/<p>/…` duplicated for `packages/<p>/docs/…` (both are scanned); one `contains` link updated to the new path.
- `docs/package.json` description no longer says "Bilingual".
