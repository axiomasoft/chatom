# P13.5 validation

Environment: `php8.4` first in PATH (Composer scripts call nested `php`; system php is 8.3).

| Check | Command | Result |
| --- | --- | --- |
| V1 | pest tests/Unit/Errors tests/Feature/Diagnostics tests/Arch/BoostResourcesTest.php | 12 passed |
| V2 | root tests using compile exceptions | 333 passed, 1 skipped |
| V3 | package tests using compile exceptions | 70 passed |
| V4 | composer test:api-manifest, test:api-classification | exit 0, manifest has `chatom:about` |
| V5 | composer docs:check | exit 0, 22 commands in artisan-commands.md |
| V6 | lint:check, analyse, refactor:check | exit 0 (analyse: no errors) |
| V7 | cd docs && npm run docs:build | exit 0 |
| V8 | check-affected steps: test-quality-packages, composer test (pest --parallel, 8 processes), quality:php, test:ownership, docs:check, support-matrix-gate, baseline guard | all exit 0; pest 2689 passed, 68 skipped (PG/MySQL) |

## Negative controls (see nc.txt)

- `{#invalid-schema}` renamed to `{#invalid-schemas}` in errors.md: CompileErrorMessageTest red, restored.
- `Chatom\Plugins\Missing\NoSuchClass` appended to the plugin-development SKILL.md: BoostResourcesTest red, restored.

## Failures found on the way and fixed

Own changes: `tests/Arch/mutation-zones.json` (4 new core sources; `CompileErrorMessage` is zone `consistency` by the `Compile` pattern), `ProviderRegistrationTest` command list, `packages/core/composer.json` `owns.commands`, glossary term in the Boost guideline, `docs/reference/generated/public-exports.json` regenerated.

Present at HEAD, fixed at the owner's request:
- 152 `staticMethod.dynamicCall` in `composer analyse` and `LarastanInstanceMethodsTest`: the Larastan patch was missing from `vendor`; `bash scripts/patch-analysis.sh` applied it (no repo change).
- `GlossaryTest`: `voice`/`participant` in docs/getting-started/{full-stack,introduction}.md, docs/how-to/authorize-actors.md.
- `support-matrix-gate`: SQLite wording in packages/testkit/docs/index.md, then `composer docs:sync`.
- `QueryIndexParityTest`: two poll rows without a plan test moved out of the data-model query-to-index table into a sentence.
