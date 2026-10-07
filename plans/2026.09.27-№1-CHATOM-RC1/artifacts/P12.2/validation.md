# P12.2 validation

Source revision before this item: `6b59f4fc` (`refactor(chatom-rc1): type core and benchmark boundaries and enable root max strict analysis (PLAN3.P12.9)`).

| Check | Result |
| --- | --- |
| `composer test:types` / V1 | PASS, exit 0. Public parameter/return/property coverage is 100%; the all-source Pest aggregate is 100.0%; the broad AST public-types gate passes. |
| `composer refactor:check && composer analyse && composer lint:check` / V2 | PASS, exit 0. Rector dry-run is clean; PHPStan analysed 1,104 files with no errors; Pint passed. PHPStan Turbo emits a startup warning because dynamic loading is unsupported in this PHP build. |
| `php8.4 vendor/bin/pest tests/Arch/QualityPolicyTest.php tests/Arch/ApiManifestTest.php tests/Arch/ApiClassificationTest.php --compact` / V3 | PASS, exit 0: 29 tests, 80 assertions. The negative fixture for an uncatalogued `array<string, mixed>` is rejected. |
| `php8.4 vendor/bin/pest tests/Unit tests/Arch --compact` / V4 | PASS, exit 0: 488 tests, 1,422 assertions. |
| `bash scripts/test-quality-packages.sh --packages=core` | PASS, exit 0: 510 passed, 27 skipped, 1,716 assertions; Composer dependency analysis found no issues. |
| `php8.4 scripts/quality-policy.php --mode=public-types` | PASS, exit 0. |
| `bash scripts/test-quality-packages.sh --packages=core,attachments,broadcasting,forum,poll,presence,search,testkit,voice-message,webhooks` | PASS in the affected-package run during this item; all ten packages passed. |

The first broad audit found 105 uncatalogued nested PHPDoc mixed cases and showed that the previous detector missed `array<string, mixed>`. The detector now finds `mixed` at every nesting depth, rejects stale entries, and passes the negative control. The catalog has 104 exact member keys; every entry has a reason and an existing test path. There are no wildcard entries, PHPStan suppressions, or baselines. Fixed DTO outputs use concrete shapes where supported. Polymorphic inputs that must preserve the existing `MessageNodePayload::fromArray(array<string, mixed>)` contract remain explicitly enumerated rather than narrowed incompatibly. D34 records this P12.2-specific extension of D29.

The first V4 run identified four catalog reasons containing retired glossary terminology and an `EventFamily::toArray()` shape annotation that introduced a new companion-residue match. The reasons now use accepted terminology, and the return is documented as `array<string, bool|int|string>`; the focused Glossary, CoreCompanionResidue, and QualityPolicy suites pass, followed by the clean full V4 rerun. An initial direct `vendor/bin/pest packages/core/tests/Feature/Audit/MembershipAuditTest.php` invocation failed during package bootstrap because `CompiledPipelines` was not bound; running the owning package through `scripts/test-quality-packages.sh` passed.

Rector's preview initially proposed changes in more than 20 files. Changes were applied and checked in a detached scratch worktree before transfer. The final ruleset skips model-scope visibility changes, public-property renames, local static-to-instance rewrites, server-variable facade rewrites, and readonly conversions. Laravel's target floor remains 12.0 and PHP sets target 8.4. No runtime API signatures were narrowed to satisfy the type gate.

The unrelated pre-existing `tests/Feature/Spaces/ModelEntryPointsTest.php` change and generated plan views outside this item remain outside its scoped commit.
