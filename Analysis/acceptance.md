# Independent acceptance, 2026-11-14

Scope: `analysis/latest-engines-faster-runs` through `a2e349bb`, the working changes present
at review start, and the repairs made during this acceptance. The initial review used an
isolated copy so that another active writer could not change the code being tested. That
writer was a separate Codex CLI session (`01a1d8d1-cf75-79a2-8ce3-69383deaaad7`,
PID 2042608), subsequently suspended and closed. Repair ownership was then assigned
explicitly. Subsequent full-run source manifests showed no concurrent changes.

This is the current evidence ledger, not an approval inferred from the original author's
notes. The original four-commit CI counts are [historical](2026-11-13-run-metrics.md).
The [disposition ledger](proposals.md) records the reviewed subjects and their evidence; its concurrency qualifications remain explicitly bounded.
Completed local qualification is recorded below. Hosted qualification belongs to the
workflow run on the committed candidate SHA; this document does not replace its verdict.

## Independently demonstrated defects and repairs

| Finding | Consequence and repair | Evidence |
| --- | --- | --- |
| Parallel server CI passed hundreds of positional paths | ParaTest accepted only one path and exited before running tests or producing JUnit. Both jobs now consume the same selection as a generated named PHPUnit suite; bootstrap, source paths and safety settings are retained. | Reproduced with 354 paths on root Pest 5.3.2/ParaTest 7.27.2 and with two paths on fresh Pest 5.3.5/ParaTest 7.27.5. The executable `CiServerSuiteTest` now runs three cases on two real workers, verifies JUnit, and proves an excluded failing file was not loaded. |
| Fresh Larastan 3.15 installation rejected the old source patch | Composer's post-install/update hook failed before analysis because upstream changed generic return-type construction. An additional patch preserves the new types while distinguishing builder instance forwarding from static model forwarding. The original 3.12 patch and the dependency range remain. | Real PHPStan positive and four-diagnostic negative controls pass on 3.15. Disposable installer controls prove clean application, idempotence and changed-context refusal. The legacy layout was separately exercised against actual 3.13 source. |
| Cache keys collided between space ids containing key separators | Different valid space/part tuples could share a distributed cache, lock or rate-limit key. `ScopeResolver::spaceSegment` now encodes separator-bearing and reserved-prefix space ids injectively. | Independent collision reproduction; coordinator owns the source regression and final suite result. |
| Concurrent extension requests could replace a later server commit with an earlier response | Ignoring an old request generation did not identify the order in which requests committed at the server. Per-instance requests now serialize and later optimistic reducers survive each commit or rollback. | Independent response-order reproduction; frontend owner maintains the executable action-queue and failure controls. |
| Initial presence snapshots could overwrite newer realtime transitions | React/Vue now use the same store-level snapshot reconciliation. Buffered transitions replay over the snapshot; channel removal or explicit replacement cancels obsolete reads. | Adapter and store regressions cover online/offline overlap, cancellation, failures and stale reads. |
| Forum unread cursor reconstruction used the PHP timezone | Three posts with a watermark after post two produced unread 1 on UTC, 3 on Europe/Astrakhan and 0 on America/New_York after reload. The persisted timestamp is now explicitly decoded as UTC. | Real `ForumReadStateReadRepository`/`SqlStreamAggregates` reproduction on SQLite in memory, then a production-path regression in `ForumReadStateSeamsTest` covering all three zones. |
| A media output-limit exception left its child process alive until garbage collection | Symfony Process retained its output callback. A later destructor could invoke that callback while unrelated application code was running. Both probe branches now finish cleanup before returning, with limit callbacks disabled during cleanup. Byte/time limits and best-effort waveform behavior remain. | Full PostgreSQL captured the escaped callback during Forum boot. Isolated real-process controls deterministically reproduced the live child after a rejected output; the exact later GC exception depended on collection order. All ten after-repair controls passed, covering both streams, timeouts, failures and success. |

The first two findings prevented the CI/installation proof from running. The other findings
changed product behavior under concrete supported inputs. None was accepted solely because
a previous agent labelled it a bug.

## CI composition retained

The declared engines remain PostgreSQL 18 and MySQL 9.7, SQLite retains the complete root
suite on PHP 8.4 and 8.5, and each owning package retains its SQLite/PostgreSQL/MySQL jobs.
Server selection omits static cases that cannot observe the job connection. Exporting it
as XML changes its transport to Pest, not its membership.

The CI aggregator still requires both new package matrices and rejects missing jobs,
unexpected skips, failures and cancelled runs. Tag qualification still refuses quality-only
or reused-JS shortcuts. MySQL's explicit failure collection remains guarded by a nonempty
JUnit report and the known-red checker; it cannot turn a runner-startup failure into success.
Package server jobs now explicitly install all PDO drivers required by their preflight.

The client and mutation repeat removals retain their owning checks. `quality.yml` still
runs the mutation sensitivity control and real mutation runner self-test. PostgreSQL's
concurrency repeat remains. PHPStan diagnostics and runtime/type-coverage floors retain
their requirements; the Rector exclusion and reviewed bundle budgets are explained below.

At the owner's explicit request, free private mirrors skip CodeQL unless the repository
variable `CHATOM_CODEQL_ENABLED` is `true` after enabling GitHub Code Security. Public
repositories always require it. The aggregator retains CodeQL in `needs` and admits only
the policy's explicit skip; failures, cancellations and missing jobs still fail. The release
qualification verifier remains strict: a private opt-out run does not prove CodeQL or a
complete release qualification. The policy passed 46 tests and 157 assertions, including
real aggregator executions and refusal controls.

## Schema, public API and proof observations

The reviewed schema corrections append V2 steps for actor-scoped message hides, finalized
attachment order and immutable forum read positions. Existing V1 steps and their baseline
DDL remain historical. Generated default migrations belong to core/attachments; the forum
migration is generated for the application's forum space by schema sync.

PostgreSQL's original `schema/pgsql-default.json` remains byte-for-byte unchanged. The
separate `schema/pgsql-v2-additions.json` checks all 12 added columns, two unique indexes
and 12 constraints. Its candidate was generated against isolated PostgreSQL 18.7; the
original baseline independently compared equal before accepting the addition.

The new message cursor and bounded read methods are recorded by ADR 0013, the API manifest,
necessity ledger and transition map. `MessageStreamAggregates` is a Call SPI, and `Space` is
final with a trailing optional materialization parameter. Supported Implement contracts
are not expanded by these read additions. Recovery's generated wire fields are additive.

Changed conformance observations were checked against their owners rather than copied
wholesale from an execution log. The three new migration names match the appended steps;
the additional broadcasting stages match six added wakeups; the additional API type is
`MessageStreamCursor`. Ranking aggregate reads increase from four to six because each live
topic now verifies whether its opening post is visible before subtracting it. The deleted-only
case still performs zero aggregate reads and never uses tombstone ids as aggregate authority.
Negative controls, lock predicates and deleted-row exclusions are retained.

## Checks completed by the CI/tooling reviewer

These results apply to the named checks, not to the complete product qualification.

| Check | Result |
| --- | --- |
| CI/server selection, worker database naming, aggregator, client command composition, support matrix and release-gate controls | 40 tests, 520 assertions passed on PHP 8.4.27 before the fresh dependency resolution. |
| Server suite configuration regression on fresh Pest 5.3.5/ParaTest 7.27.5 | 3 tests, 380 assertions passed. Includes a real two-worker subprocess and three JUnit cases. |
| Larastan 3.15 PHPStan positive/negative controls and installer behavior | 2 tests, 10 assertions passed. Positive model-return checks include `restoreOrCreate` and static scopes. Negative diagnostics remain exactly `staticMethod.dynamicCall`, `argument.type`, `method.notFound`, `return.type`. |
| Legacy Larastan source layout | Actual 3.13 source restored to clean, patched with the original patch, then patched again without changing resulting bytes. The original 3.12.2 patch file is unchanged. |
| Composer post-install hook | Executed twice successfully after the 3.15 repair. |
| Definitions-cache behavior without an application container | Coordinator verified 9 passing `DefinitionsCacheTest` cases; native cache deletion remains available before Laravel boots. |
| Pint on changed runner/control PHP files | Passed. |
| Shell syntax for patch installer | Passed. |
| Support-matrix positive and negative commands | Both passed. |
| `actionlint` on `ci.yml` and `quality.yml` | Passed with the workflow's pinned 1.7.7 container/digest. |

The original poll coercion claim was independently refuted: PHP `(bool) "0"` is false,
and `PollData::fromArray` returned false on PHP 8.4. The platform-version premise was
checked against primary PostgreSQL/MySQL sources linked in the historical metrics note.
No new benchmark timing or full mutation/coverage score is claimed by this review.

Rector's `UnlinkFuncCallToFileFacadeDeleteRector` is explicitly excluded because cache,
bootstrap and subprocess cleanup also run without an application container. Replacing
native `unlink` with `File::delete` would require a facade root and suppress native unlink
failure warnings. The exclusion preserves those dependency and failure semantics; it
does not suppress a PHPStan diagnostic or weaken the cache tests.

The working tree already increased two bundle budgets: core 19 to 22 kB and poll/react
1.5 to 1.75 kB. Those increases are accepted costs of the document/recovery/pagination,
actor-channel, presence/action-state and poll-selection corrections. Final size-limit
measurements are 22 kB and 1.60 kB respectively, both passing. Bundle ownership checks
found no framework import in the core headless artifact; poll keeps React/core external.
There is no measured per-fix byte attribution or clean poll HEAD comparison, and Vite's
gzip measurement must not be mixed with size-limit's measurement.

## Running the server selection

Inspect the selected paths without running tests:

```bash
php8.4 scripts/ci-server-suite.php
```

On an explicitly configured disposable PostgreSQL/MySQL test database, after the same
identity preflight and four-worker database creation used by CI, run:

```bash
mkdir -p var/ci
php8.4 scripts/ci-server-suite.php --configuration > var/ci/server-phpunit.xml
CHATOM_TEST_DB_PER_PROCESS=1 php8.4 -d memory_limit=1G vendor/bin/pest \
  --configuration=var/ci/server-phpunit.xml --testsuite=Server \
  --parallel --processes=4 --log-junit=var/ci/server-junit.xml
```

The workflows run `scripts/db-preflight.php` and `scripts/ci-db-workers.sh` before this
command. The XML preserves environment precedence, so the job's server connection selects
the engine; the root default remains SQLite. An unconfigured local call is not a server proof.

Focused regression commands with PHP 8.4 or later:

```bash
php8.4 vendor/bin/pest tests/Unit/Quality/CiServerSuiteTest.php
php8.4 vendor/bin/pest tests/Unit/Quality/LarastanInstanceMethodsTest.php
```

## Coordinator qualification ledger

Hosted checks are authorized only on [ax1oma/chatom-mirror](https://github.com/ax1oma/chatom-mirror).
The candidate branch is `acceptance/latest-engines-20261114`. Only `ci.yml` is dispatched,
with `quality_only=false` and `skip_js=false`; pushing this branch does not trigger the
mutation, benchmark, publishing or release workflows. The branch profile uses the normal
100 seeded examples; the 300-example schedule/tag profile and load measurements are distinct.

The final product freeze used PHP 8.4.27, Laravel 13.42.0, Pest 5.3.5 and ParaTest 7.27.5.
Each server run owned its containers and per-worker test databases. The preflight proved
the configured and actual database identities and all three PDO drivers. No tracked or
untracked source changed during `scripts/t all -j8 --compact`.

| Full root suite | Passed | Skipped | Failures/errors | Assertions | Pest wall time |
| --- | ---: | ---: | ---: | ---: | ---: |
| SQLite in memory | 5881 | 188 | 0 | 34507 | 1049.08 s |
| PostgreSQL 18.7 | 6021 | 48 | 0 | 35786 | 846.02 s |
| MySQL 9.7.4 | 5971 | 98 | 0 | 35480 | 1130.67 s |

Each lane selected all 6069 cases. Engine-specific cases skip on other engines; 24 optional
private AgenTools intake/delivery cases require their separate installed consumer and do
not become qualified by these results. Named Forum PostgreSQL is a separate profile: its
existing test was adapted to the model-based Internal taxonomy method after the full run,
then passed against two isolated databases with 57 assertions. This test-only correction
did not change product code or the default-profile skip. The exact committed CI also runs
the named profile, repeatability harness and commit-bound regression baseline.

| Evidence | State |
| --- | --- |
| Initial isolated review snapshot at `a2e349bb` plus captured working changes | Superseded diagnostic run: 43 failures were investigated; its results do not qualify the repaired tree. |
| Follow-up across previously failing classes, `/tmp/chatom-full-acceptance-failures-rerun.log`, JUnit `var/quality/acceptance-failures-junit.xml` | Superseded by later repairs: 425 passed, 11 skipped, 6 failed, 4517 assertions, 329.29 seconds. Remaining failures identified conformance/table, release-catalog hash, upgrade-guide and three Golden observations, assigned to the coordinator. |
| Intermediate full run with the media lifecycle error | Superseded diagnostic: SQLite 5858 passed/188 skipped, MySQL 5948 passed/98 skipped; PostgreSQL 5997 passed/48 skipped/one destructor error. The saved stack and subsequent failing old-code regression established the lifecycle repair. |
| Final full root suites | All three lanes passed, as tabulated above. JUnit, source manifest and summary: `var/quality/acceptance-final-candidate-root/`; log: `/tmp/chatom-full-acceptance-final-candidate-all.log`. |
| Owning-package environments | Earlier complete seven-package/three-engine matrix: 21 green cells, recorded in `var/quality/acceptance-own-20261114T080644Z/matrix.json`. After the media repair its owning PostgreSQL suite passed 27 cases/71 assertions; SQLite passed 23 with four real-binary skips. The hosted owning matrices qualify the committed package sources again. |
| PHP quality | `composer quality:php` passed on the final product code: Pint, PHPStan (1480 files), Rector dry-run, public typing and final policy. Type coverage is 99.7% across 1397 source files, distinct from runtime coverage. Log: `/tmp/chatom-full-acceptance-final-candidate-quality-php.log`. |
| JavaScript | Six JS packages: 568 owner cases plus 12 app/example cases. The latest local commands freshly ran all 580 cases with zero reuse across 12 context receipts (run `a83319c0-9c65-4089-8546-1905b26a3bb5`). Collective runtime coverage: 95.25% lines, 96.18% functions, 89.04% branches. `quality:js`, client/wire/AsyncAPI/pack/type/size checks passed. Hosted Node 22/24 jobs start without those local coverage receipts. |
| Documentation and generated contracts | `composer docs:check` passed, including 427 fences, 12 claims and negative controls; VitePress build passed. API manifests, recovery fields and upgrade notes are current. Original PostgreSQL schema baseline is unchanged; its V2 addition is checked separately. |
| Security checks | Root and all seven owning lockfiles passed Composer 2.11.2 audit with no advisories under the existing audit policy; no suppression was added. The existing root exception is the dev-only abandoned Rector dependency, which host Composer 2.8 did not understand. Production pnpm audit and workflow security passed. Hosted security repeats its own resolution and checks; CodeQL's owner-approved private opt-out is not an analysis result. |
| Packed Laravel consumers | Core artifact install and Laravel comments reference consumer passed in disposable applications, including migrations and cached/uncached behavior. Receipts: `var/quality/acceptance-consumers/`. |
| Packed TypeScript reference consumer | Passed real npm installs from package archives, the reference scenarios, TypeScript compilation and public-subpath bundle-graph checks. Receipt: `var/quality/acceptance-consumers/typescript/typescript-forum-npm-pack.json`. |
| Hosted CI on the committed SHA | Authoritative verdict: [candidate CI runs](https://github.com/ax1oma/chatom-mirror/actions/workflows/ci.yml?query=branch%3Aacceptance%2Flatest-engines-20261114). Require `ci-gate` success on the candidate's exact SHA. Hosted results and artifacts are attached by GitHub after this evidence snapshot is committed, rather than encoded as a self-approving result here. Origin or another mirror does not satisfy this qualification. |

Do not replace a failed or incomplete check with the success of a narrower test. Close
acceptance only after the final candidate's required checks finish and the remaining
findings are repaired or explicitly recorded with their actual acceptance consequence.

## Subsequent CI and coverage investigation

The first hosted run, [43585431153](https://github.com/ax1oma/chatom-mirror/actions/runs/43585431153), tested `554f0bf327b058fa79412df22ea527f263391531` and failed. Its Laravel reference lacked a freshly packed core prerequisite; the Forum fixture supplied an incomplete provider; and full PHP tests lacked built client artifacts. The candidate changes generate the prerequisite, use the real Forum facade and share a SHA-bound built artifact. JS coverage reuse now fingerprints transitive workspace inputs; the fresh result above supersedes the earlier reuse result.

The subsequent local full coverage attempt failed: one parallel coverage regression raised an invalid mutation test directory error, and the bridge exhausted its 2 GiB memory limit. The preserved log and reports are in `var/quality/acceptance-coverage-failed-20261114/`. This attempt did not reach the owning suites or establish the required 90% merged line coverage. The test now isolates and restores the fixture test directory. The bridge forwards the coordinator's bounded 6 GiB limit while workers retain 2 GiB; the final report process also has 6 GiB. An isolated replay of the old worker data confirmed that the old 2 GiB limit also fails at the final merge, and that the root-only merge completes at 6 GiB. A full new report including owning suites remains necessary; the first hosted run is not an approval.

PHP 8.5.12 reproduced 42 deprecated test outcomes in an isolated copy. All carried the `SplObjectStorage::contains()` warning. The affected eight test files passed 193 cases with `--fail-on-deprecation` after a diagnostic-only correction to Opis 2.3.0 in that copy. The root lock deliberately retains 2.3.0 as the supported minimum; these vendor warnings remain visible, and Opis 2.5.0 and later remove that particular deprecated call. A separate supported nested-fact scenario exposed the same deprecation in Chatom's `RunningOperation`; its `contains` and `attach` calls were replaced by their supported offset equivalents. The cyclic nested-fact regression and the entire 22-case operation runner test passed on PHP 8.4 and PHP 8.5, the latter with `--fail-on-deprecation`. Diagnostic logs: `var/quality/acceptance-php85-final/`. At that point the changed core initial-source-baseline hash was `051ad87632575c158cdf3fe2c301bf87100169d6e3e163a98e603a0c8bb1fdab`; it is not historical release evidence.

After that core correction, `composer quality:php` passed again, including PHPStan, Rector, Pint and 99.7% type coverage over 1397 source files. The earlier three-engine product freeze preceded this small correction; final hosted checks must test the final SHA.

The next full root attempt completed all 6072 cases (5884 passed, 188 skipped; 34547 assertions), but the bridge again exited 255 when PHPUnit's root configuration reapplied `memory_limit=2G` to the coordinator. Its full log, four worker coverage files and JUnit parts are preserved in `var/quality/acceptance-coverage-second-failure/`. A generated root configuration now retains the same test and source paths and environment while omitting that single memory setting; exact `--list-tests` output matched the original, and real PCOV controls observed 6 GiB for the coordinator and 2 GiB for each worker.

Standard PHPUnit/ParaTest components reconstructed the completed worker data. Independent verification matched all 1415 coverage file hit maps, 4675 coverage test results and all 6072 JUnit cases to the worker files. All seven owning coverage suites then passed. The first combined merge rejected four actual PHPUnit classes whose JUnit paths were display names and whose files are outside their PSR-4 locations. The merger now resolves only coverage-proven classes from parsed test declarations and rejects ambiguous matches; a real regression exercises both cases. The resulting combined report measured **23521/26016 lines, 90.410%**, above the unchanged 90% floor. Evidence, including the recovery and verification scripts, is in `var/quality/acceptance-coverage-recovered/`. This is a recovered local result, not a successful original bridge run; the later tooling/test changes require the full normal command and exact-SHA hosted CI. The hosted coverage job subsequently passed in 57 minutes 34 seconds with a 60-minute timeout. Its timeout is now 90 minutes to allow for normal runner variation; no test or threshold was removed.

An initial run of the corrected bridge exposed one further test-fixture error: a nested coordinator inherited `PARATEST` from its outer worker and was misidentified as a worker. The attempt was stopped after a matching failure was reproduced; its partial worker progress and the reproducing log are saved in `var/quality/acceptance-coverage-nested-test-failure/`. The fixture now distinguishes the actual coordinator and worker entry points. A real outer parallel PCOV run passed all three coverage regressions with 51 assertions; no coverage input or gate was excluded.

The subsequent normal `composer test:coverage` completed successfully without recovery: root 5885 passed and 188 skipped, 34560 assertions, followed by all seven owning suites. The complete eight-part report includes 7133 JUnit cases and **23521/26016 covered lines (90.410%)**, above the unchanged 90% floor. Its identity and every report hash passed `MutationCoverage::verify`; tracked changes and both new tests matched their saved start snapshot. Runtime was 37:04.78, peak RSS about 2.22 GiB. Logs and copied Clover/JUnit/identity: `var/quality/acceptance-coverage-qualified/`; full report: `var/coverage/`. This local result precedes later manifest, tooling and test changes and is not a substitute for exact-SHA hosted CI.

Fresh packed-core and Laravel reference consumer checks after the PHP 8.5 fix passed in an isolated copy, using the then-current core source hash and the same packed archive; their receipt gate passed 20 tests/276 assertions. Evidence: `var/quality/acceptance-consumers-final-core/`.

The first full CI for `4e76ca50244f9bea7c6878b7a9e5a58dc97f59b8`, [run 43605588347](https://github.com/ax1oma/chatom-mirror/actions/runs/43605588347), exposed missing direct Composer declarations in three packages. Their test suites passed, but the owning dependency analyser correctly rejected `illuminate/validation` in attachments, `illuminate/cache` in core, and the test-only `mockery/mockery` in forum. Each failure was reproduced locally; the components are now declared at the existing compatible version constraints, without analyser exclusions. The core runtime-require snapshot records the added direct declaration; these components were already provided transitively by the supported Laravel/Testbench installations. The current core initial-source-baseline hash is `609bbd59f01a6d27dab7c0507503ad5486ae137e8d7c507dab8ad196938322e0`. These manifest changes need fresh consumer checks and CI on their new committed SHA.

After these declarations, the canonical isolated package check passed for attachments, core and forum, including their dependency analysers; core/public budget controls passed 14 tests/174 assertions. The fresh packed core and Laravel reference checks also passed against the new core hash, and their receipt gate passed 20 tests/276 assertions. Evidence: `var/quality/acceptance-consumers-manifest-fix/`. The earlier local coverage and full-suite results used the preceding manifests; the new declarations do not change executed PHP, but exact-SHA hosted qualification remains required.

A separate manual `measure-package-budgets.php --check` against freshly captured archives does not pass: its 39 reported unreviewed axes are tied to a previous candidate source tree and were already stale on `4e76ca50` before the three manifest declarations. Controlled before/after captures attribute the declarations only to the direct core requirement and small archive-size changes; they do not qualify the older deltas. This command is not a job in the required CI workflow. Its historical baseline and change records have not been reset or carried forward without review; release budget qualification remains open. Evidence: `var/quality/acceptance-package-budget-audit/`.

The same hosted run also failed its PostgreSQL server selection because subprocess race actors run from `packages/core` and require its own `vendor/autoload.php`, but the job installed only the root vendor. The failure occurred before the actors reached their race gates, so it is not a product concurrency result. Both PostgreSQL and MySQL server jobs now install the core package dependencies before running the unchanged server selection; this restores the prerequisite present in the earlier local server qualification.

The hosted MySQL server selection also exposed two missing scoped grants for nested disposable worker databases: its worker setup granted only the worker database itself, unlike the local runner. CI now grants each worker the same escaped `<worker>_test_%` prefix used by the local test runner. A disposable MySQL 9.7 control created and dropped the actual tenant and mapping database patterns, opened all worker databases, and refused unrelated names; the worker-script controls also pass. No server tests or database guards were removed.

The following hosted attempt `ebc62b9b2608fd6cacec91d42213fe0cc642a7d3` exposed a retired glossary term in this report. It was replaced in ordinary prose without adding an exception. Follow-up local controls also found that the two new production requirements needed their corresponding executable witnesses in the strict dependency inventory. Those witnesses now point to the real `Rule::enum` call and cache `instanceof` check; the inventory count was updated from 76 to 78, and all 33 boundary cases passed.

On hosted candidate `11368e9f0feaed0ea833a90fdce3019a13a47e3c`, the PostgreSQL packed consumer failed its authenticated database connection check. The hosted log does not disclose the underlying PDO exception. An isolated PostgreSQL 18 control demonstrated a startup window where socket readiness succeeds before TCP accepts connections. The wrapper now checks TCP readiness and, only after validating its owned container and connection, waits a bounded time for real authentication; exhausted attempts still fail. Regression controls cover delayed success and refusal, and a real isolated packed-core PostgreSQL consumer passed the full install and lifecycle smoke. Evidence: `var/quality/acceptance-pg-consumer-readiness/`.

A subsequent bounded review found two tooling issues. The Infection bridge could inherit an unintended PHP memory limit because parent CLI settings do not pass to its child; the default 2 GiB bound is restored, with an explicit 6 GiB option solely for the parallel coverage coordinator. A two-worker nested PCOV control passed after the correction. Separately, the pre-existing MySQL CI grant for the worker database treated underscores as wildcards; the worker pattern now escapes them. An isolated MySQL 9.7 control confirmed access to the intended test databases and rejection of similar unrelated names. Workers share one test user, so this is not per-worker user isolation. No full suite or hosted CI was run after these changes.
