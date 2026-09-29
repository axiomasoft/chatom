# P05.4 — GREEN validation (2026-09-29)

Provider-attested original batch route: Codex gpt-6-sol/high. Run b9d930f3816dbd526e641b90bb04557dee95eb876cb2cd85ecc16f6094956490, attempt 1. Durable admission precedes product writes. Tests use the existing guarded SQLite in-memory Testbench harness; production environment is simulated after isolated migrations, with no production resources.

| Carrier | Result |
| --- | --- |
| `php -d memory_limit=1G vendor/bin/pest tests/Arch/SafeDefaultsTest.php --compact` | Exit 0, 2 passed, 3 assertions; live violations empty, negative fixture produces exactly the five specified lines. Seed 1790677426. |
| `php -d memory_limit=1G vendor/bin/pest tests/Feature/Configuration/ProductionGuardTest.php --compact` | Exit 0, 5 passed, 23 assertions. Seed 1790677426. |
| `composer check` | Exit 0; Pint/PHPStan/Rector dry-run/API reference/schemas GREEN; 681 passed, 4 PostgreSQL-only skipped, 4292 assertions. Seed 1790677387, log `var/p054-check.log`. Includes golden tests with no fixture changes. |
| `composer test:packages` | Exit 0, all suites and dependency checks GREEN. Attachments 187, broadcasting 10, core 593, forum 225, poll 7, presence 73, search 23, voice-message 48, webhooks 79 passed. Log `var/p054-packages.log`. Optional PostgreSQL cases skipped on SQLite. |
| `php scripts/docs-claim-gate.php` | OK, 317 fences, 15 claims. |
| `php scripts/generate-config-schema.php --check` | Exit 0, five package schemas in sync. |
| `git diff --check` | Exit 0. |

RED-before-GREEN: `var/p054-red.log` showed the two genuine missing behaviours (doctor had no CFG-UNSAFE-001 rows, invalid space overrides compiled); the other five focused tests passed. After implementation, all seven passed (26 assertions, seed 1790677374).

Light self-check against §4 P05.4: numeric scalar/list/map settings checked for ranges; numeric-map negative control uses demo.b.count and retains exactly the specified five error lines. NULLABLE_TOGGLES and ZERO_IS_STRICTEST are byte-for-byte the specified memberships. Core checks only its two space keys before materialization, aggregates sorted errors across all providers, and does not bypass validation for unsafe settings. Attachments validates its own maps/lists with per-space paths, including unused type entries and unsafe lifts; no new core-to-companion dependency. Production rejection/explicit acceptance/local behaviour verified through real RuntimeDefinitions resolution. Doctor JSON includes one warning per unsafe path in DOC-CONFIG. Safety docs specify the unchanged normative ranges and CHATOM_ALLOW_UNSAFE.

Requested P05.2/P05.3/P05.4 scope complete. P05.5 lifecycle bindings/static-state/consumer-matrix work is not started. Existing owner audit finding remains untouched and outside commits.
