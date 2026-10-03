# P08.8 execution evidence

P08.8 GREEN. Implementation and declared validation are complete.

## Delivered

- Unpublished `examples/acme-badge` Composer/npm example uses classified Chatom API/SPI in production source, public PHP contract suites and JS renderNode. Its inline node is current v2 with a v1 upgrader, codec, Validate/Project/AfterCommit stages, its own badge_awards schema, in-process event family, protected route and escaped Vue renderer.
- Copied path installation (`symlink:false`) in a disposable PHP 8.4/Laravel 13/SQLite consumer: historical v1 write, lazy/eager v2 upgrade, immutable award projection, replay deduplication, rejection without side effects, owner/outsider route authorization, disabled plugin fallback. CI matrix includes the same row.
- `docs/advanced/plugins.md` is the Writing a plugin guide; extending.md points to the guide. Host overrides, identity/space contracts, schema/stage boundaries, frontend, testkit, disable and payload JSON Schema subset are documented.
- AST boundary gate scans example production source and rejects an internal type and an unclassified type in its negative fixture.

## SPI barriers

D12 records D-P08-X repairs: default-space external migration generation previously skipped every step; testkit eager migration loaded generated external steps without the core paths. Missing-step/idempotency/conflict regression failed before repair and passed after it. Production API signatures and package-owned DDL did not change.

D13 records the owner-selected Grok 4.7 review, the historical v1 seed process, and SQLite doctor limitations.

## Validation

- Example Composer install/test: exit 0; 11 contract tests pass.
- JS test/typecheck: exit 0; 4 renderNode tests pass, including escaped markup and unknown/future fallback.
- Affected core schema/architecture/testkit: 29 tests pass. Direct forbidden-import negative control returns the expected exit 1 with both violations.
- Root `composer check`: final exit 0; lint, analysis, Rector checks, generated assets and tests pass (1049 passed, 37 skipped, 5131 assertions). The initial run failed two affected scanner/link assertions; both were repaired and the final full gate is green.
- Example source PHPStan level 6: exit 0. Documentation claim check and VitePress build: exit 0.
- Final consumer-install: exit 0. Upgrade reports scanned=1 upgraded=1 conflicts=0 invalid=0; route 200/403; one award and one event despite replay; disabled node unknown.
- SQLite doctor: actual exit 1, structural findings 0, 90 definition checks unverified. Raw JSON and actual exit are persisted in acme-badge-doctor.json and acme-badge-doctor-exit.txt. Only the documented SQLite limitation kinds are allowed; structural drift fails the consumer.

Logs and structured results: checks/ and check-results.json. Consumer receipt: tests/Consumer/receipts/cell-php84-l13-sqlite-acme-badge.json. PHP84 in the plan denotes the active PHP 8.4.1 CLI.

## Review

review: xai/grok-4.7 GREEN

Independent owner-selected reviewer, high effort; CLI reports grok-4.7-build. Initial and continuation processes exhausted/interrupted their investigative runs without a verdict; final conclusion uses the same reviewer context and collected source evidence. Full machine output is grok-verdict.json; concise verdict is review.md. No executor heavy review or subagent review was run.

## Authorized scope

The owner authorized P08.8 only. P08.9 is the recommended successor and requires its own invocation; no successor product work is performed here. Foreign pre-existing worktree and index changes are preserved.

write-site: pre_mutation: allow · pre_final: allow
