# P12.6 validation — 2026-10-07

Implemented on base `bd19e9075496f2a3e355653244b9293c46db1205`. The complete owning source/test/config hashes are in `source-fingerprint.json`; exact changed and added paths are in `change-map.json`. Runtime: PHP 8.4.26 for direct tools, PHP 8.4.1 for package Composer scripts, PHPStan 2.2.16. Both runtimes satisfy the supported PHP floor.

## Result

The strict profile analyzes all 37 attachments, 46 webhooks and 53 testkit source files (the original 51 testkit files plus two internal helpers), without ignores or exclusions. The initial max+strict report contained 394 errors (`phpstan-before.json`). Final scoped analysis has zero errors. The sole timestamp baseline suppression is removed; `ignoreErrors` is empty. Native Api/Spi signatures, manifests, wire formats, dependencies and database schemas are unchanged.

## Acceptance

| Check | Actual command / result | Exit | Evidence |
| --- | --- | --- | --- |
| V1 | `php8.4 vendor/bin/phpstan analyse -c phpstan.strict.neon --no-progress --memory-limit=2G packages/attachments/src packages/webhooks/src packages/testkit/src` | 0 | `V1-final.log` |
| V2 attachments | `bash scripts/test-quality-packages.sh --packages=attachments,webhooks`: attachments component passed (245 tests, 808 assertions; one PostgreSQL-only skip), including old, exact-cutoff, fresh and null timestamp cases; package dependency check passed. The subsequent webhook audit failure was repaired separately. | 0 for retained attachments component | `V2-packages-final.log` |
| V2 webhooks | `bash scripts/test-quality-packages.sh --packages=webhooks`: 186 passed, 654 assertions; two PostgreSQL-only skips; package dependency check passed. | 0 | `V2-webhooks-final.log` |
| V2 testkit | `php8.4 vendor/bin/pest tests/Feature/Testkit`: 21 passed, 82 assertions. | 0 | `V2-testkit.log` |
| V3 | `php8.4 vendor/bin/pint --test packages/attachments/src packages/webhooks/src packages/testkit/src`; a final PHPDoc formatting regression was detected by remote CI and corrected. | 0 | `V3-final.log`, `V3-corrected.log` |
| V4 | `php8.4 scripts/with-clean-testbench.php vendor/bin/pest tests/Arch/ApiManifestTest.php tests/Arch/ApiClassificationTest.php`: 5 passed, 25 assertions. The launcher executes the prescribed Pest command with clean Testbench framework configuration. | 0 | `V4-final.log` |
| Existing analysis | `composer analyse`: 1054 files, no errors. | 0 | `analyse-default.log` |
| Existing refactor | `composer refactor:check` | 0 | `refactor.log` |
| Strict source policy | `php8.4 scripts/quality-policy.php --mode=strict` | 0 | `policy.log` |
| Baseline controls | `bash scripts/test-quality-sensitivity.sh --baseline-only`: synthetic count/new-key growth rejected; shrink and empty repository baseline accepted. | 0 | `baseline-sensitivity.log` |
| Database guards | `php8.4 vendor/bin/pest packages/core/tests/Feature/Evidence/ConcurrencyHarnessTest.php`: 6 passed, 12 assertions; 5 PostgreSQL-only skips. | 0 | `guard.log` |
| Affected integration | Clean-launcher run of agent, two viewer projection, route/event/actor schema, HTTP schema and contract fixture suites: 80 other tests passed; eight agent assertions exposed incorrect count forwarding and were repaired. | 1 initial | `affected-integration.log.gz` |
| Repaired agent scenarios | `php8.4 scripts/with-clean-testbench.php vendor/bin/pest tests/Feature/Agents/EchoBotScenarioTest.php`: all 10 passed, 51 assertions. | 0 | `agents-final.log` |

The post-edit `V3-last-files.log` reported a formatting failure; that initial report is retained and superseded by the explicitly inspected passing `V3-corrected.log`. Remote CI caught this after the earlier source scope was green. The correction only adds PHPDoc separation whitespace.

Successful unchanged checks were retained; only checks affected by a correction were repeated. No independent review or broad mutation/benchmark runs were performed.

## Corrections and exceptions

- Timestamp and lease properties now declare actual nullable Eloquent types. Sweep retains blobs when timestamps are absent or newer than the cutoff, and reclaims old or exact-cutoff rows. Typed query forwarding preserves Eloquent hydration and locks; aggregates return their scalar result.
- External storage, config, schema and actor values are checked before use. Scalar/null/false/zero coercion is preserved; compound storage values are refused without including their contents in messages. Malformed DB identities retain `UnsafeTestDatabaseException` before any connection attempt. Signing secret errors retain `secret_format` and redaction tests.
- Attachment metadata had documented string keys but accepted invalid numeric-key metadata at runtime. The parser now enforces that existing map contract; a dedicated negative case records this behavioral correction. Invalid scalar field types continue to raise `TypeError`. The native signature and manifest are unchanged.
- Affected core dependencies are limited to truthful PHPDoc attributes on Channel, ChannelMember and Message, and the AuditRecord target's existing nullable profile values. Existing webhook egress profile audit assertions prove null `from`/`to` behavior is preserved. No owning core runtime implementation was changed.
- Nullable Testbench app state remains intact; a guarded accessor rejects use before initialization. Pending Artisan commands execute before reading generated files. Mutable fixture builders, driver factories, global-class aliases, nullable actor resolution and plugin registration remain available.
- Direct V4 reproduces the stale local skeleton configuration failure already documented by P12.1 (`V4.log`). The existing clean launcher passes without any manifest regeneration. Initial command-order and audit regressions are retained in `V2-packages.log` and `V2-packages-final.log`; corrected checks are green.
- Local PostgreSQL-dependent cases are explicit skips. The owner requested remote CI on the empty `ax1oma/chatom-mirror` repository; remote results and pending runner state are recorded in `mirror-ci.md` and the matching JSON metadata. No publication to the original repository is authorized or performed.

## Primary-source refresh

`web-01-phpstan.json` preserves the 2026-10-07 web response for PHPStan PHPDoc types, dynamic static-call diagnostics and mixed casts. Installed vendor sources and the current lockfile supplied runtime API/version evidence. No dependency update was needed.
