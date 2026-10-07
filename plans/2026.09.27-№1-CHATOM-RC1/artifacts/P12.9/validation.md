# P12.9 validation

Base revision: `7d74bdc417831f734939754471fe191c1ae427ed`. Final source hashes: `source-fingerprint.json`. Executor: `codex/gpt-6.1-sol/high`, session `01a1176e-0e4c-71a0-affd-34d2237b9607`.

Root `phpstan.neon` now uses the complete existing strict profile; ten package source trees and `bench/src` (1104 files) pass max, strict/deprecation/bleeding-edge rules with no baseline entries, configuration ignores or inline source suppressions. No companion source, dependency manifest, public manifest, benchmark calibration or historical performance results changed.

| Check | Actual execution and result | Evidence |
|---|---|---|
| V1 | `composer analyse`: exit 0, initial 800 diagnostics → final 0 | V1-final.log, strict-before.json |
| V2 | `php8.4 scripts/quality-policy.php --mode=strict --final`: exit 0; `php8.4 vendor/bin/pest tests/Arch/QualityPolicyTest.php tests/Unit/Bench/K6PointReaderTest.php --compact`: exit 0, 23 tests, 64 assertions | V2-final.log |
| V3 | `php8.4 vendor/bin/pest tests/Unit/Bench tests/Integration/ContractFixtureParityTest.php tests/Arch/QualityPolicyTest.php --compact`: initially 151 passed, 4 failed; owning standalone preflight and baseline error-label fixes; `CompareGateTest.php HostProfileTest.php`: exit 0, 43 tests, 96 assertions; V2 targeted policy/k6 rerun green. `bash scripts/test-quality-packages.sh --packages=core`: exit 0, 508 passed, 27 conditional skips, 1713 assertions; dependency analysis green | bench-policy-tests.log, bench-repaired-tests.log, core-package-tests.log, core-deps.log |
| V3 affected follow-up | ReadReceiptServiceTest: exit 0, 16 tests/32 assertions; new HTTP boundary tests: exit 0, 2 tests/3 assertions | read-repaired.log, http-boundary-green.log |
| V4 | Frozen API manifest and classification: `AUTH_MODEL=Illuminate\Foundation\Auth\User php8.4 scripts/with-clean-testbench.php vendor/bin/pest tests/Arch/ApiManifestTest.php tests/Arch/ApiClassificationTest.php --compact`, exit 0, 5 tests/25 assertions; `composer test:perf-envelope` and `composer test:docs-claims`: exit 0 | api-final.log, perf-envelope.log, docs-claims.log |
| V5 | Pint affected core/bench roots initially found formatting; formatted owning files, selected correction checks green. Other successful unchanged checks reused | V5.log, pint-fix.log, pint-repaired.log, support-pint.log, correction-pint-final.log |
| Refactor | Rector dry-run on changed source: exit 0, 0 changes/0 errors after owning suggestions applied | rector-final.json, correction-rector-final.json |

## Compatibility and exception inventory

- Kept Eloquent accessors/casts, opaque history cursors and correlated unread SQL semantics; typed records and framework boundary validation replace mixed casts. Native constructor rejection retained for edit-message and push data rather than widening accepted input through conversion.
- Bench result/host/profile metadata stays open, SQL query identifiers remain strings, optional S3 client remains duck-typed and fresh-checkout preflight remains usable without Composer. No timed benchmarks ran.
- Final compatibility regressions demonstrated RED then GREEN: repeated HTTP exception headers (401 previously became 500), falsy validation message `0` default fallback, and duration samples lacking timestamps (retain rejection rather than synthesizing a window). Negative final baseline yields `POLICY_BASELINE` before include traversal. Tests are in owning core/bench scope.
- Raw root API checks initially encountered polluted Testbench vendor skeleton configuration. Used existing clean Testbench wrapper as P12.8 did; no manifest regeneration or dependency/harness change.
- Per owner/D31: no other package test suites, full monorepo checks, DB services, mutation runs or benchmark recalibration. 27 existing conditional core tests skipped; broad final matrix belongs to P15. PHPStan turbo-extension startup warning is environmental; analyser exits 0.
- Owner file `tests/Feature/Spaces/ModelEntryPointsTest.php` is preserved at SHA256 `3275510f22aad61421216dec9f1aad044ca92d28b8775378c10d363c6ea675ae` and excluded from commits.

## Final native review

Requested route: `grok/grok-4.7/high`, native session `cbcc704e-6046-466a-90ce-2187115afdef`, no context CLI parameter. Tools restricted to read_file/grep/list_dir; no shell/edit/network. Initial read-only sandbox could not start (UID namespace denied); tool-only boundary used. Interrupted unfinished exploration after >15 minutes, retained full-scope native history and resumed same session with final corrections and three-turn limit. Final verdict **GREEN**, no findings (`grok-review.json`, `review-native-session.json`). The first completed verdict was RED (`grok-review-red.json`): three claimed PHP language regressions. Installed PHP 8.4.26 execution of actual enum comparisons, reordered associative/emoji arrays and SeedManifest roundtrips disproved all three (`review-finding-probe.php/log`). One bounded reconsideration in the same native session withdrew every finding. No source change or repeated acceptance suite was required. Two completed review responses, no recursive review loop.
