# P11.5 execution evidence

The implementation adds paired same-host PR comparisons, host-keyed nightly comparisons, isolated negative controls, and generated documentation based on committed historical measurements. D27 applies: machine configuration and new local baselines remain ignored; historical Xeon evidence is explicitly labelled and is not a universal performance promise.

## Checks completed before the fixed A/A experiments

- V1: `php8.4 vendor/bin/pest tests/Unit/Bench` passed (86 tests, 188 assertions); subsequent affected CompareGate cases passed after host-identity/calibration-policy refinements. See `checks/V1.log` and `checks/compare-identity-proof.log`.
- V2: the disposable PostgreSQL wrapper proved both negative controls and preserved the existing worktree. N+1 fails QRY-HISTORY-FIRST; dropping the history constraint fails PlanAssert and rolls back. See `checks/postgres-controls-verified.log`.
- The same wrapper captured all 16 owner SQL plans on ci cardinalities with the natural planner enabled; see `natural-choice-ci.json`.
- Generated envelope and docs-claims checks passed; see `checks/envelope-final.log` and `checks/docs-claims-final.log`.
- Root `composer check` passed the non-test gates, then hit Composer's default process timeout during the full test suite. The failed component was continued with `COMPOSER_PROCESS_TIMEOUT=0`: 2418 passed, 67 skipped, two failed, in 638.16 seconds. Both failures were stale checks (migration count after P11.4, and glossary coverage); they were repaired and the three affected tests passed (26 assertions). See `checks/V4-check.log`, `checks/V4-test-complete.log`, and `checks/V4-repairs.log`. These records preserve the original failures rather than claiming an unchanged all-green monolithic run.
- Affected Pint, PHPStan and Rector checks passed. Actionlint passed both workflows; ShellCheck passed the benchmark CI scripts. See the corresponding final logs under `checks/`.

## Execution adjustments

- The cached task adapter refers to the retired `plan-work.py`; execution uses the installed canonical `plan.py` interface and records all plan state through that CLI.
- The N+1 mutation targets `EloquentMessageRepository::getHistory`: the designed mapper mutation does not exercise the SQL budget tested by QRY-HISTORY-FIRST. Only an owned temporary copy is patched.
- Actual A/A startup exposed Testbench configuration before application boot and a shared raw-output permission problem. The benchmark bootstrap now configures the application during boot and writes raw output beneath its owned run directory. No package public API changes were needed.
- Historical committed `bench/baselines/ci` results are published with their original host, commit, dirty state and per-profile timing metadata. No universal reference-host baseline is invented.
- Failed startup and interrupted partial calibration attempts are retained in `checks/`; they are not complete experiments and are not counted in the fixed five-experiment receipt.
- No independent review, publication, push, tag, or GitHub required-check setting change is included in this execution.

## Fixed calibration

Three predeclared experiments completed and are recorded by `calibration.md` and `aa-1.json` through `aa-3.json`. Each uses one frozen working tree, two independent PostgreSQL databases, seven balanced pairs for all three smoke profiles, five seconds of warm-up and twenty seconds of measurement per side. Completed experiments are immutable; no retry to obtain a green verdict is allowed. Their outcomes are two INCONCLUSIVE and one PASS, with no FAIL; durations are 1060, 1061 and 1061 seconds. The two INCONCLUSIVE results already exceed the calibration qualification of at most one and are retained without retry.

The original five-run V3 remains incomplete (the resumed wrapper exited 2); the owner waived the remaining long experiments as a completion prerequisite under D27: a host reboot interrupted experiment 4; after restart, incomplete attempts failed when PostgreSQL entered recovery. The captured server log identifies a backend terminated by SIGILL while inserting into chatom_outbox. Kernel evidence independently records Machine check hardware errors and an invalid-opcode trap for postgres. The exact hardware cause is unproven. See `checks/calibration-postgres-after-reboot.log` and `checks/kernel-hardware-errors.log`.

The owner first chose this host for any future continuation after hardware stabilization, then reiterated D27 and requested completion without more long runs. Experiments 4 and 5 are optional local follow-up; the helper has already proved it can retain experiments 1–3 after verifying host identity and the identical measured-source fingerprint. No policy is generated from an incomplete experiment set.

After the owner deferred further timed experiments, the test script gained Composer\Config::disableProcessTimeout. Existing benchmark tests then passed through composer test with COMPOSER_PROCESS_TIMEOUT=1: 86 tests, 190 assertions, 3.16 seconds, proving the script survives the caller timeout without a long full-suite repeat. See checks/composer-timeout-repair.log. V4's original aggregate command is still not claimed green; its full-suite evidence and targeted repairs remain recorded. The exact measured Composer configuration is retained in measured-composer.json for any future isolated-copy continuation. The script-specific correction is supported by [Composer's official timeout documentation](https://getcomposer.org/doc/articles/scripts.md#managing-the-process-timeout).

The current Task CLI excludes generated views from scoped commits. Existing tracked legacy Markdown views produced by the CLI remain local changes; authoritative plan JSON, implementation and execution evidence are committed. No generated view is manually edited.
