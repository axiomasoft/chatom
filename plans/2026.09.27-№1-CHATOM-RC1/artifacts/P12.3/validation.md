# P12.3 validation

Base revision: `714555047c6cafdbac545f4e06927b4fadc3cde3`. Candidate files and hashes: `candidate.json`.

- V1: `php8.4 vendor/bin/pest tests/Unit/Quality/MutationPlanTest.php tests/Unit/Quality/MutationReportTest.php` — exit 0, 17 tests / 66 assertions.
- V2: `php8.4 scripts/mutation.php --config-check --package=all` — exit 0, 1041 files in ten source packages, full N/A.
- V3: `php8.4 scripts/mutation.php --self-test` — exit 0, 16 mutants: killed 9, escaped 3, uncovered 4, errors/timeouts 0. Total MSI 56.25, covered 75; fixture-only floors 1/1. Both root and owning fixture mutants are killed. Stale coverage and broken original-suite controls refuse. Production floors remain 95/95, 90/90, 75/90.
- V4: `actionlint .github/workflows/quality.yml .github/workflows/ci.yml` — exit 0.
- Scoped Pint / Rector dry-run — exit 0. Composer analyse — exit 0, no errors in 1104 source files (local optional turbo extension startup warning retained).
- Production coverage sample: presence root and isolated suites collected and merged through official coverage API. Added isolated testkit StoredValue test passes: one test / five assertions (JUnit retained).
- CI on owner-designated mirror: first candidate failed because packaging export-ignore omitted package tests; snapshot assembly corrected to use the Git index. Run 37680756731 passed infrastructure and planner; coverage/mutation jobs intentionally skipped by infrastructure_only under D31. Pre-correction run 37681345276 passed. Grok round 1 returned one dependent-scope finding; correction and final checks are green, final mirror run 37684437623 passed infrastructure and planner; native grok/grok-4.7/high re-review GREEN in the same independent session.

Implementation corrections: php-code-coverage 14 uses Serialization Merger/Report Facade; older object format remains supported. Infection 0.35.6 needs explicit --with-uncovered. Merged JUnit resolves Pest friendly class/file names only using actual coverage IDs and Composer mappings. Deleted tests/harness/source changes also trigger full affected selection. Exact security inventory raises twelve authorization/revocation guards to security without removing source.

No product-source, public API, migration or wire-format changes. Heavy production score closure is deferred by D31 to P15. Existing unrelated worktree changes are preserved.

One correction: full dependent scopes are upgraded even when already selected; package runtime config changes trigger full ownership closure; fingerprints include non-PHP fixture/config inputs, scripts, bench helpers and the absolute checkout root; all nested coverage XML hashes are verified; every owner conservatively collects root Unit/Feature/Integration to retain indirect container/fixture coverage. Real self-test now kills a root-only mutant in nested source. Four failing regression controls are now green. Final logs use the -final suffix. The earlier presence collection sample proves the merge API; full production U/F/I collection remains deferred to P15 under D31.

Final acceptance: acceptance-exits.json records actual V1–V4 exit 0; V1-qualified.log through V4-qualified.log are the final exact commands. CI: https://github.com/axiomik/chatom-mirror/actions/runs/37684437623, snapshot d576d231e1b9086f59a2132eb578052185e55ea3. Reviewer: grok/grok-4.7/high, native session 0c5249e9-3e1d-4bfb-843a-91218689dc81; two completed rounds, one owning correction, final GREEN. Final implementation bytes match candidate-final.json.
