# P10.1 — completion

P10.1 delivered CloudEvents 1.0 structured JSON in realtime and webhook bodies; fixed ordered envelope attributes; server-derived actor origin; typed actor roles; typed wire.app_id with cache invalidation; owner-resolved event schemas and compiler prefix/file checks; open published schemas with strict producer conformance. All twenty registered families have actual producers. No legacy wire alias or dual publish was added. Public API/config projections, fixtures, twenty event goldens and affected consumer assertions were updated.

## Review and repairs

Owner-requested single whole-work Grok 4.7/high review: ../P10.1-grok-review/verdict.md (findings:5). ../P10.1-grok-review/triage.md records all five bounded repairs and regression evidence. No independent GREEN re-review is claimed. The launch receipt records the initially ignored project context configuration and same-session continuation with a quoted user-level context_window=500000 override. Both original configs were restored. The original snapshot is retained separately from repaired-work.diff/repaired-files.json.

Real user:1/bot:1 scenarios prove thirteen independent membership/read/reaction outbox facts and thirteen webhook deliveries, matching realtime IDs, with IDs <=64 bytes. Consecutive poll votes use distinct operation IDs and no schema-version-as-resource-revision. Multi-channel/multi-space presence proves six distinct source+id pairs and retained last_seen_at offline. Standalone null-driver heartbeat performs no channel query; queue lifecycle/restart regressions pass. Committed delete IDs also match realtime IDs. Existing operation/membership IDs are reused; wrap() does not generate IDs.

## Acceptance evidence

- conformance.log: 6 passed / 231 assertions; actual realtime + delivered webhook + committed outbox data checked against owned schemas; every registered family covered.
- Negative controls in the same suite inject undeclared data fields at the root and nested ActorRef, and remove emitted families. They require the production strict helper and coverage gate to throw with the offending field/family. A local-ref array item is also checked. These permanent controls leave no schema mutation behind.
- reviewed-regressions.log: 17 passed / 321 assertions, including all review scenarios and cache invalidation.
- wire-scan.log: exit 0. D20 transparently narrows the original impossible whole-packages grep to final event serializers and event/ActorRef schemas. legacy-diagnostic.log retains all legitimate internal DB/outbox/test and excluded REST/config matches; no such key is emitted as an old envelope/actor alias.
- packages.log: composer test:packages exit 0; 1352 passed / 33 skipped / 6009 assertions; dependency analysis clean.
- api-manifest.log: composer test:api-manifest exit 0; 3 passed / 23 assertions.
- contract-fixtures.log: composer test:contract-fixtures exit 0; 2 passed / 10 assertions.
- composer-check.log: composer check exit 0; lint, PHPStan, Rector, generated API/schema/node/config/pipeline/data-model checks and the full root suite passed. Tests:    37 skipped, 2284 passed (7561 assertions)

PHP 8.4 CLI is /usr/bin/php8.4; Composer children use its PATH wrapper. COMPOSER_PROCESS_TIMEOUT=0 avoids the default 300-second interruption. Canonical DB harness is isolated SQLite; PostgreSQL-only cases retain their declared skips. Product bytes were frozen before the final broad run. Earlier full runs were started before all repairs and are not claimed GREEN; the final logs and results.json are authoritative. No successful broad validation was repeated after final acceptance.

## Boundaries and next

D20 records necessary producer/integration deviations and the owner's review override. P10.2 signing/headers, P10.3 REST/errors and P10.4–P10.5 TypeScript changes remain future authorized items. P10.7 is still the independent whole-phase review. Unrelated .agents skill links/config are preserved, and no tag, push, release or consumer-repository write was performed.

Next recommendation: task:plan-run 2026.09.27-№1-CHATOM-RC1 P10.2 P10.3 (B10-A, implementation/high). This does not authorize executing those successors in the P10.1-only invocation.
