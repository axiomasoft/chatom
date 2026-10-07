# P12.1 validation — 2026-10-07

Outcome: the separate PHPStan max/strict/bleeding-edge profile passes search,
presence, broadcasting, voice-message and poll with zero errors. The shared rules
have no source paths or baseline; the strict profile includes all ten source
packages and bench, including the complete testkit source tree.

Source base: `ae98da7ad1856eaf3e32312bd897aa0d3eb3648a`; initial worktree was clean.
The exact changed product bytes and installed tool versions are in
`candidate.json`. Logs are retained alongside this report; digests are in
`SHA256SUMS`.

| Check | Actual command / procedure | Exit | Result |
| --- | --- | ---: | --- |
| V1 | `php8.4 vendor/bin/phpstan analyse -c phpstan.strict.neon --no-progress --memory-limit=2G packages/search/src packages/presence/src packages/broadcasting/src packages/voice-message/src packages/poll/src` | 0 | No errors; initial strict diagnostics had 71 errors (`strict-initial.json`). |
| V2 | `php8.4 vendor/bin/pest tests/Arch/QualityPolicyTest.php` | 0 | 16 tests, 40 assertions: valid profile; weakened level; missing testkit/directory; user ignores; product exclusions; cycles/missing includes; disabled/replacement rules; token-based inline suppression; final baseline; unavailable package selection. |
| V3 | `bash scripts/test-quality-packages.sh --packages=search,presence,broadcasting,voice-message,poll` with `DB_CONNECTION=sqlite DB_DATABASE=:memory:`; final test-only poll delta via `--packages=poll` | 0 | Broadcasting 16, poll 44, presence 77, search 29, voice 67: 233 passed; all five dependency checks passed. One existing PostgreSQL race test explicitly skipped. `V3.log` plus `V3-poll-delta.log`. |
| V4 | Affected source Pint check and existing `php8.4 vendor/bin/rector process --dry-run`, executed as separate components | 0 + 0 | Both components pass; `V4.log`. Additional checks cover the changed core PHPDoc, tooling and tests. |
| Legacy analysis | `php8.4 vendor/bin/phpstan analyse --memory-limit=1G --no-progress` | 0 | Existing default analyse remains green. |
| API manifest | `php8.4 scripts/with-clean-testbench.php vendor/bin/pest tests/Arch/ApiManifestTest.php` | 0 | Three tests, 23 assertions; no manifest regeneration. Direct reflection comparison also proves all 323 public type entries unchanged. |
| Root integration | `php8.4 vendor/bin/pest tests/Arch/ApiManifestTest.php tests/Integration/PollVoteRoundTripTest.php tests/Integration/PollSpaceStorageTest.php tests/Integration/Repair/CompanionRepairTest.php` | 1 initially | All 14 product integration tests passed; two API tests passed. The API platform comparison failed with the stale local Testbench skeleton and passed with the existing clean launcher above. Retained raw failure log. |
| Runner special owners | `bash scripts/test-quality-packages.sh --packages=testkit,full` | 0 | Full is explicit N/A; testkit runs its 17 root harness tests and owning dependency check. |
| Policy | `php8.4 scripts/quality-policy.php --mode=strict` | 0 | Live configuration/source policy passes. |
| Final-only control | `php8.4 scripts/quality-policy.php --mode=strict --final` | 1, expected | Existing baseline entry is rejected; this item does not claim final whole-source convergence. |
| Shell syntax | `bash -n scripts/test-packages.sh scripts/test-quality-packages.sh` | 0 | Selection delegates install/test/deps to the existing runner. |

The runtime uses PHP 8.4.26, PHPStan 2.2.16, strict-rules 2.0.12,
deprecation-rules 2.0.5, Larastan 3.12.2, Pest 5.2.1 and PHPUnit 13.3.4.
Only the two planned root dev dependencies were added; product constraints are
unchanged. Composer also refreshed the already present webhooks path-package
reference in the ignored local lock, without changing its version or source.
Primary documentation refresh is retained verbatim in `research-refresh.json`.

The new policy exposes strict mode. Public-types and hygiene modes fail explicitly
until their owning items implement them. Vendor extension defaults are trusted;
project includes are resolved relative to their configuration and checked
individually. Baseline removal and switching default analyse remain later work.

Three discovered poll defects and their regression tests are listed in
`defects.json`: malformed nested option values now produce validation refusal;
Laravel enum connection names no longer cause a return TypeError; corrupt
non-scalar totalVotes cannot pass a zero-ballot repair inspection. Scalar vote
coercions and unordered/scalar tally comparisons are preserved. The HTTP test
asserts 422, unchanged ballots/projection/outbox and a durable rolled_back receipt
without delivery intent.

Affected dependency expansion is limited to two schema PHPDoc properties on the
core Message model, the existing package runner and poll's Unit suite registration.
Native public signatures, manifests and wire formats are unchanged. No new
suppression, baseline entry or source exclusion was added. The initial dependency
check failure in test enum fixtures was fixed with their owning test namespace.

Task's installed Codex adapter referenced a missing `plan-work.py`. The current
marketplace runtime's canonical `plan-run.md` and `plan.py` lifecycle were used;
the observed provider route was codex/gpt-6.1-sol/high and review mode was none.
No independent review, publication or P11 performance rerun was started.

The current commit helper excludes tracked generated views unconditionally.
Its dry-run ownership/message were reused for one native scoped commit including
only the selected item files and those runtime-generated tracked views.
