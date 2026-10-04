# P08.5 — Completion Notes

**Result:** GREEN validation. Run `8be8a917b0e0c593a219929086049a986ade4dd7613568a8aa71f97962c11a99`; executor `codex/gpt-6.1-sol/high`, 2026-10-03. `review: deferred (D11)`.

## Delivered

- Webhooks, broadcasting, presence and search have ordinary plugin manifests and registrar declarations, following the P08.4 provider/plugin split. All eight companions now register through `Plugins::add()`.
- Webhooks owns its schema, two config sections, two space entity models and scaffold suffixes, fanout consumer, purge guard, pruner, two health checks, suppression labels and two commands. Its provider keeps its own config merge, DNS binding, migrations and publication.
- Broadcasting retains every stage and anchor and declares Echo/Redis factories. Presence declares cache/Redis factories with cache as the default; search declares database search as the default. Presence/search routes are loaded in the core group, preserving names, middleware and `api/v1/chatom` URLs.
- The registration bridge and array node translator are removed completely, including graph compiler pseudo-plugins, namespace/schema exemptions, payload maps and graph cache inputs. `ChatManager::extend()` is removed; built-ins use a fixed class map, plugin drivers use `DriverFactory`. The already absent `NodeDefinition::fromLegacyArray` stays absent.
- `PipelineTesting::stage()` routes test contributions through ordinary plugin compilation. Mechanical call map: `stage-calls.txt` (25 source calls, including the two subsequently deleted bridge fixtures). Test-only spaces, schema components and outbox consumers also use fixture plugins. Driver spies use `DriverTesting::register()`.
- Architecture gate is `PluginRegistrationTest`: only core writes `chatom.*`, direct-write negative control is retained, removed classes/methods are absent. Sensitivity script now tests forbidden companion config writes. Driver/plugin docs and PHP API manifests/reference are current.

## Implementation details and deviations

1. The implemented registrar calls the purge contribution `purgeMember()`, not the design snippet's `purgeParticipant()`. The health-check contracts were already migrated in P08.1; existing webhook contributor names are preserved.
2. `CompileContext::$providedFeatures` was unused and was explicitly left to P08.5 by P08.4; it is removed along with its loader argument. The positional test caller is migrated.
3. Definitions cache format is 6 (previously 5) because the graph/context shapes changed. Old cache formats are rejected before hydration. Public manifests were regenerated for the removed API and four new plugin types.
4. New broadcasting factories directly use `Illuminate\Contracts\Container\Container`; `illuminate/contracts` is now an explicit production dependency, with the same Laravel version range. Package dependency analysis passes.
5. Fixture plugins are immutable generated PHP classes under a process-specific temporary directory. Their class/file identity contains the encoded declarations, so graph cache keys change with test contributions and no static declaration map can leak to another application. Global test classes receive aliases in a test namespace; stage bindings still resolve the original class. No production compiler exemption is added. The helper refreshes only the definitions binding; `DriverTesting` also clears the manager instance, preserving unrelated fixture bindings.
6. Lifecycle tests requiring an in-memory store disable the presence plugin. As specified in Ex-5, leaving the global core fallback `array` selects the installed presence plugin's `cache`; space overrides and explicit non-fallback host drivers still work.
7. Removed bridge-only assertions are superseded by normal plugin graph tests; companion consumer integration coverage is retained in `PluginContributionsTest`. The two extension-action suites still prove authorization, state preservation, receipts and broadcast fanout with their fixture bindings intact.
8. Files inventory includes the ancillary testkit helper, route files, dependency declaration, loader/cache cleanup, mechanical companion tests and driver documentation needed to remove every bridge call.

## Validation

- `composer check`: exit 0, including Pint, PHPStan, Rector, generated docs/schema checks and `composer test`: **1029 passed, 37 skipped**, 5072 assertions (`checks/root-check-final.log`).
- `composer test:packages`: exit 0; every package dependency gate green. Tests: attachments 179, broadcasting 12, core 499, forum 246, poll 11, presence 73, search 25, voice-message 51, webhooks 82 (`checks/packages.log`).
- `composer test:golden`: **84 passed, 1 skipped**, 1330 assertions (`checks/golden.log`).
- Plugin registration and API manifest: **6 passed**, including the direct-write negative control (`checks/registration-api.log`). The API manifest file contains no removed bridge class.
- Bridge residue scan: **0 matches** in packages/tests/docs/scripts (`checks/bridge-absence.log`); `git diff --check` clean. Plan lint green before closure; terminal reconciliation regenerates state, status, decisions and the successor bundle.
- Initial failures were repaired with focused tests (62 passed). The first final root run encountered filesystem exhaustion (`ENOSPC`); it is retained as `checks/root-check-enospc.log`, not counted as success. The 229 MB Testbench log was preserved in `/tmp/chatom-p085-testbench-log.gz` before truncation; the subsequent complete root run is green. Database tests use the existing guarded SQLite in-memory profile; PostgreSQL-only checks remain explicitly skipped.
- Package evidence predates only a readability change to the generated fixture PHP template; its runtime logic is unchanged, and the final root suite exercises the final template for stages, drivers, spaces and schema contributions. Successful package suites were not repeated for that formatting-only change.

## Review attention

Separate owner-requested review should focus on graph/context cache compatibility, testkit registration after Testbench boot, driver name/contract isolation, webhook model/scaffold defaults and route grouping. Independent review has not been substituted with self-review.
