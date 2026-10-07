# Mirror CI — P12.6

Owner authorized GitHub Actions testing on `https://github.com/ax1oma/chatom-mirror` during this execution. The original `origin` remote is unchanged; the `mirror` remote was added. No push to the original repository, tag, release or pull request was performed.

## Product source and targeted run

- Product implementation: `4560b81e18673ff55b51625a0e715b3824471fa5`.
- Final PHPDoc whitespace correction: `528e8b9a`.
- Targeted mirror branch: `p12.6-ci`; commit `45c3c71a82e473eb045092d364174854a670aef0`.
- Targeted run: https://github.com/ax1oma/chatom-mirror/actions/runs/37634781698
- The mirror commit differs from the final product commit only in `.github/workflows/ci.yml`, verified with `git diff --name-only`. All source/test/config hashes were checked against `source-fingerprint.json`.
- Temporary workflow is captured in `mirror-ci.yml`; it is not applied to the main project workflow. It runs full owning-source max+strict, source Pint, baseline controls, isolated attachments/webhooks suites and dependencies, root Testkit/API checks, affected HTTP/event/viewer/agent integration, and PostgreSQL 18 backend/barrier/crash/cleanup, sweep lock/retry and webhook fanout proofs.
- PostgreSQL uses a disposable GitHub service with `chatom_test`, explicit testing environment and opt-in, service healthcheck and live `scripts/db-preflight.php` before tests. Package Composer calls export the existing release root version.
- Final observed remote status: **queued**, both jobs have no runner and no started steps. GitHub has accepted the workflow; there are no pending environment approvals or check annotations. This is pending external execution, not a passed check. Raw job metadata and source ids: `mirror-scope.json`.

The earlier scoped attempt was cancelled while queued because its source still contained the PHPDoc formatting error. A manual full-CI attempt was superseded by the delayed automatic push run under the existing concurrency policy. Neither cancelled attempt is acceptance evidence.

## Existing full workflow findings

Full run: https://github.com/ax1oma/chatom-mirror/actions/runs/37633645314 (original product commit). At cancellation, 18 jobs had failed and 14 had passed; the remaining broad jobs were cancelled after concrete failures to prioritize scoped work. Complete terminal job/step metadata is in `mirror-original-ci.json`.

| Finding | Evidence / disposition |
| --- | --- |
| Final FixturePlugins PHPDoc lacked a separation blank line | `mirror-full-lint.log`; corrected by `528e8b9a`, local full-source Pint report `V3-corrected.log` explicitly says `passed`. The original post-edit failure in `V3-last-files.log` remains visible. |
| Laravel 12 CI requires Pest `^4.4`, while testkit requires `^5.0` | `mirror-full-laravel12.log`; root workflow's Laravel/Testbench resolver must be reconciled in the existing quality CI work. No production dependency constraint was changed here. |
| Direct isolated package installs require `dev-main` but resolve owning path packages as `1.0.0-rc.1` | `mirror-full-forum.log`; the existing package wrapper's `COMPOSER_ROOT_VERSION` solves this in scoped qualification. Original matrix commands are retained. |
| JS jobs run the PHP contract generator without root vendor/autoload.php | `mirror-full-js.log`; unrelated to the PHP typing changes. |
| PostgreSQL attachments schema doctor reports equivalent server-normalized check/default definitions as drift | `mirror-full-postgres.log`; schema/compiler/doctor changes are outside P12.6. The focused PostgreSQL runtime proofs remain pending. |
| Existing isolated matrix still includes removed `delivery` and omits webhooks/testkit | Original `.github/workflows/ci.yml`; already assigned to P12.14. |

Full CI is **not green**. No failure was hidden by changing thresholds, dependencies, source scope, manifests, production code or the main workflow. P12.6's local acceptance and mirror runner state are reported separately. Next plan item remains P12.7.
