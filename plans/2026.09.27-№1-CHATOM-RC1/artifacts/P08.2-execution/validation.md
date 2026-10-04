# P08.2 — Validation evidence

**Run:** `ad12ff0d789a4a3c8845a93520c4e64bd1bb04e8613e4550ffec3faa50a07bdf` · executor `claude-code/claude-sonnet-5-5/xhigh` · 2026-10-02 ·
base `bee946b9` + worktree. PHP 8.4.1 (host), SQLite in-memory (no DB-engine carrier in this item). Logs in `checks/`.

| # | Validation carrier (item contract) | Result |
|:--|:--|:--|
| E15 | `pest NodeDefinitionGraphTest NodeUpgradeTest NodeVersionPolicyTest UpgradeNodesCommandTest` | GREEN — 59 passed (`checks/pest-nodes.log`): graph 22 (one `it` per `NODE_*` code and the duplicate/core-collision/determinism/cache-codec rows), upgrade 12, version policy 16 (4 rows × send/edit/read, plus payload-after-upgrade, key-order-insensitive unknown compare), command 9 (dry-run `scanned=3 upgraded=3 conflicts=0 invalid=0` and 0 DB changes; real run → 3 rows `version:2`; revision swapped under the scan → `conflicts=1`; invalid payload → `invalid=1`, exit 1; `--chunk`, size bound, unknown `--node`/`--space`); `NodeActionVersionTest` 3 (action on an opaque node refused) |
| E16 | `grep -rn "ExtensionTypeDefinition\|ExtensionRegistry\|ExtensionPresets\|NodesSection" packages tests docs` → empty | GREEN for PHP, docs and tests; 13 hits remain, all the unrelated **frontend** TypeScript type `ExtensionRegistry` (renderer map, `packages/*/js/vue`) which P08.6 replaces (D07 X10, `checks/greps.log`) |
| E17 | `composer check` · `composer test` · `composer test:packages` · `composer test:golden` | GREEN — `composer check` (pint, phpstan level 6 with 0 errors, rector, api-reference, schema-migrations, config-schema, pipelines-doc, data-model-doc, full pest) 1032 passed / 37 skipped (`checks/composer-check.log`); `test:packages` exit 0 — attachments 176, broadcasting 10, core 498, forum 224, poll 7, presence 73, search 23, voice-message 47, webhooks 80, `composer deps` per package (`checks/composer-packages.log`); `test:golden` 84 passed (`checks/composer-golden.log`) |
| E18 | `composer generate:api-manifest` + `composer test:api-manifest` | GREEN — 3 passed (`checks/api-manifest.log`); diff: node SPI types and enums, `ResolvedExtension` (`status`, `reason`), `ViewerProjection` constructor, removed `ExtensionRegistry`/`ExtensionTypeDefinition`, `CONFIG_SECTIONS` (−`NodesSection`), config schema without `nodes` |
| E19 | Independent review (fresh context, model ≠ executor) | GREEN after 2 rounds — `review.md` |
| — | extra: TypeScript clients | GREEN — `pnpm typecheck` (all packages, `MessageExtension.status/reason` optional) |
| — | extra: docs claim gate | GREEN — `php scripts/docs-claim-gate.php` |

Generated carriers regenerated once: `php-api.json`, `docs/reference/{public-api,config-schema}.md`, `config-schema.json`, golden `chatom.messages.index.success`
(+`status`, `reason`), `json-schema/extension.json`.

Environment witness: the Testbench skeleton `vendor/orchestra/testbench-core/laravel/config/chatom.php` (gitignored vendor state, published
2026-10-01) carried the removed `nodes` key and failed every app-booting test with `chatom.nodes: unknown key`; the key was deleted from it
(the pre-edit copy is kept out of the repo). OptionalCapabilityMatrixTest still relies on that published file for `chatom.models` — unchanged behaviour.
