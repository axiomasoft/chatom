# P08.1 — Validation evidence

**Run:** `eb3bdeea2dc8ff66b7e5f60a7cb3ff7ecf4bdafe26da186ace9e85c603677422` · executor `claude-code/claude-opus-5-5/high` · 2026-10-02 ·
base `c0c17bea` + worktree. PHP 8.4.1 (host), PostgreSQL 17 / MySQL 8.4.10 (`scripts/db-test-env.sh`, image `chatom-test-php84`).

| # | Validation (item contract) | Result |
|:--|:--|:--|
| 1 | `pest tests/Unit/Plugins tests/Feature/Plugins` | GREEN — 43 passed (with `PluginRegistrarTypesTest`): `PluginGraphCompilerTest` 22 (9 §Ex-2 rows + permutation `serialize` equality, collected/sorted problems, DUPLICATE_ID, FOREIGN_NAMESPACE, FOREIGN_OPERATION, core capability, DATABASE, manifest codes, legacy pseudo-plugins), `PluginGraphCacheTest` 3, `PluginOperationTest` 7, `DriverFactoryTest` 6, `LegacyBridgeTest` 4 |
| 1a | §Ex-2 row 10 (Closure) | GREEN — `tests/Arch/PluginRegistrarTypesTest.php`: PHPStan on `tests/Arch/fixtures/plugins/ClosureRegistrar.php` reports 2×`argument.type`, `TypedRegistrar.php` clean |
| 2 | `PluginOperationTest` on PostgreSQL and MySQL | GREEN — pgsql 7 passed, mysql 7 passed (isolated space DB; no DDL inside a test transaction) |
| 3 | `config:cache && chatom:optimize` in Testbench, second `load()` without instantiating plugins | GREEN — `PluginGraphCacheTest`: both commands exit 0, `OpsPlugin::$instances === 0` on cached load; `chatom.plugins.disabled` change → recompiled graph (instances 1), cached fingerprint unchanged |
| 4 | `grep -rn "LegacyRegistration::" packages/core/src \| grep -v packages/core/src/Plugins/` | GREEN — empty (also asserted by `LegacyBridgeTest`) |
| 4a | `grep -rn "Plugins\\\\Legacy" packages tests` | Namespace `Chatom\Plugins\Legacy\` — 0 hits. The literal pattern also matches `Chatom\Plugins\LegacyRegistration` (31 lines): the bridge stays until P08.5 by Scope Excluded |
| 5 | `composer generate:api-manifest` + `test:api-manifest` | GREEN — 3 passed. Diff: added §Ex-1…§Ex-5 types + renamed contracts; changed `Capabilities` (`Capability\|string`, §Ex-3), `CapabilityAbsentException` (same), `ErrorCode` (`invalid_plugin`, `invalid_plugin_graph`, §Ex-2), `ChatomServiceProvider::CONFIG_SECTIONS` (+`PluginsSection`), `LegacyRegistration` (bridge) |
| 6 | `composer check` | GREEN — pint, phpstan, rector dry-run, api-reference, schema-migrations, config-schema, pipelines-doc, data-model-doc; `composer test` 970 passed / 37 skipped (after review fixes) |
| 7 | `composer test:packages` | GREEN — attachments 186, broadcasting 10, core 550, forum 224, poll 7, presence 73, search 23, voice-message 48, webhooks 80; `composer deps` clean |
| 8 | `composer test:golden` | GREEN — 84 passed, 1 skipped |

Logs: `checks/*.log`. Independent review: `review.md` (`review: claude-code/claude-opus-5-5 GREEN`, 2 rounds).

Deviations: D06 (`D-P08-X1`…`X5`). Known limitation: plugins have no public outbox-intent API until the event-family envelope
(PLAN3.P10.1); the `ops.touch` fixture proves the envelope with the core collector from the test namespace.
