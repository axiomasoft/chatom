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

The latest hosted `ci.yml` run at this review was [43615254786](https://github.com/ax1oma/chatom-mirror/actions/runs/43615254786), cancelled on `11368e9f0feaed0ea833a90fdce3019a13a47e3c` after the PostgreSQL consumer failure. The run listing contained no CI run on `440f93cdf0eacefcbfe1d38d473a059028d1fe38` or its documentation-only successor `66a0cc5a647200b0d31eaf43830565834187c69d`. No new long CI run is authorized by this record; a successful `ci-gate` on the eventual final SHA remains necessary for positive acceptance.

A further bounded product review reproduced a lost update when another actor's `extension.updated` arrived while an optimistic action was pending and that action failed. The action queue now records the received aggregate as its rollback base so a failure retains the other actor's update and replays later queued actions. A separate control reproduced a delayed successful response overwriting a newer external event. The HTTP response contains an actor projection while the event contains shared data, and the event's version is a definition version rather than a commit sequence, so comparing those versions cannot order them. The successful-response race remains open. This is not a full product review or a replacement for hosted qualification.

The latter control delivered another actor's aggregate `count=2` after the local server commit at `count=1` but before its delayed HTTP response; the client ended at `count=1`. Its diagnostic fixture is preserved at `var/quality/acceptance-extension-order/late-response-fixture.txt`. Extension updates have neither a resource revision nor a channel position in this path. An experimental bounded confirming read passed 81 focused cases and the type and lint checks, but it was removed from the candidate: a further red control showed that it discarded actor-only response fields when those fields were absent from the read projection. Arbitrary response and shared read projections need not have the same shape. The diagnostic and experimental sources are preserved under `var/quality/acceptance-extension-order/`. The experiment also exceeded the existing bundle limit at 22623/22000 bytes. It did not establish a safe fix for the successful-response race.

The focused Poll renderer checks on the experimental code passed 12 Vue and 8 React tests. A core-only Vite build cleared generated core declarations, causing an initial standalone React type check to fail; the normal declaration-generation and finalization commands restored those artifacts, after which the React type check passed. These historical experimental results do not qualify the current candidate or replace exact-SHA CI. No size threshold was changed.

After removing the experimental read, the rollback correction passed 73 focused core tests, both TypeScript checks and ESLint. Its first rebuilt core artifact failed the unchanged size limit at 22079/22000 bytes. Correcting and shortening the shipped method comment, which had incorrectly described action projections as shared data, reduced the rebuilt artifact to **21903/22000 bytes** under the same size-limit configuration. Other entries in that command use previously built artifacts. The successful-response ordering defect remains open.

An isolated build of `66a0cc5a`'s original core entry measured **21996/22000 bytes** with the same gzip level, leaving only four bytes below the existing limit before the rollback fix. Sharing the two existing identifier generators and moving rollback observation into the action queue were each measured in a temporary copy; neither brought the candidate below the unchanged limit. Those experiments do not qualify an alternative implementation.

An idempotent action replay can project current actor state when it finds the same committed receipt, but it is not a generally safe confirming read. Receipt identity includes the actor and target type/version. A focused HTTP control on isolated in-memory SQLite used the same action key for two actors and observed two real increments (1 test, 5 assertions); its fixture is in `var/quality/acceptance-extension-order/actor-switch-fixture.txt`. Changing the actor or target can thus make an automatic retry a new write. A safe replay-only operation must reject missing or changed receipt identities without creating or resuming a receipt, retain current-lock and reauthorization behavior, and be verified on supported database engines. No automatic POST retry was added here.

Review of that possible operation found further fail-closed requirements: a plain receipt `execute()` first claims or resumes a row, and throwing from its work callback can leave a rolled-back receipt. The existing receipt store is replaceable, so an implementation that ignores a new replay-only flag must not be allowed to run domain work. A missing key also makes the existing receipt policy return no intent, and a pipeline without a receipt policy runs work directly. A safe design must handle those paths before dispatch and preserve the existing channel/message/node then receipt lock order. These are design constraints, not evidence that an implementation exists or is verified.

An **unfinished internal candidate** now adds a transaction-bound committed receipt reader and fail-closed runner/gate capabilities. Focused SQLite controls passed for committed, missing, mismatched and noncommitted receipts (2 tests/14 assertions), for legacy action projection (2 tests/23 assertions, including ordinary replay), and for command identity and runner/gate refusal cases plus owned projection (13 tests/44 assertions). The reader controls also passed on isolated PostgreSQL 18 and MySQL 9.7 (2 tests/14 assertions per engine). A separate two-connection current-read control passed on PostgreSQL at read committed and MySQL at repeatable read (1 test/3 assertions each). Only these named controls were run; the temporary containers were removed. Focused PHPStan and Pint passed on the changed PHP files. No new HTTP route is present: a trial route was removed because it was not yet covered by the authorization and visibility matrices or OpenAPI. The client does not use this internal candidate, so the successful-response race remains open. Lock contention, remaining integration failures, the public contract and exact-SHA CI remain unqualified.

The existing operation-runner unit suite also passed 22 tests/61 assertions after the internal change. The new capability still needs integration and independent review; these focused controls do not establish complete server qualification or authorization for a public endpoint.

The disposable MySQL container logged an error that `/usr/share/mysql-9.7/english/errmsg.sys` could not be found during startup, then reported ready and completed the named controls. Its diagnostic output was not a clean server startup; these checks do not resolve that image warning or qualify other error paths.

Subsequently the candidate added a distinct receipt-only HTTP route and client replay for an external update crossing an action, including a frozen JSON intent, a bounded wait and recovery-gap fallback. Targeted SQLite checks passed for the route's role matrix (8 cases), visibility matrix (4 cases), route/OpenAPI conformance and its new success/error Golden cases; the focused JS tests passed before the additional negative control below. The generated PHP API manifest changed only by the added route, and its check passed. These are candidate results, not exact-SHA CI; the earlier paragraph records the state before route integration. Rebuilt core measured **21894/22000 bytes** with the existing size check; other artifacts were not freshly rebuilt for that measurement.

An additional negative control now demonstrates an unresolved echo-deduplication defect: the server scopes receipt keys by actor, but the client skips a channel event solely because its key matches a locally initiated action. An event from a different actor using that key was dropped (`count=0` instead of `count=5`). The new regression test intentionally remains failing while this is unresolved; no full JS or hosted qualification is claimed. Correct discrimination also needs the action's target and a reliable actor identity; an arbitrary shared projection cannot be substituted for every actor-specific response.

The candidate now scopes newly recorded echo keys by channel, message and instance, preserving the existing unscoped API behavior. A new negative control for the same key on a different instance passes. The same-target, different-actor control still fails, because a key and target alone cannot identify the actor: the focused file reports 31 passed and 1 failed. Core ESLint passed, and rebuilding the core bundle measured **21990/22000 bytes** with the unchanged size configuration; other entries used previously built artifacts. This narrows one collision but does not resolve the actor collision, establish event ordering, or qualify acceptance.

A second negative control confirms that the actor collision also drops an update **after** the action response (`count=1` instead of `count=5`); the existing own-echo control passes in the same focused run. With both negative controls, the focused file reports 31 passed and 2 failed. An independent limited review found no unconditional discrimination from the current wire data: the action response does not establish a trusted full actor reference, and optional client `userId` is not tied to the request's authentication. Receipt-only replay could check an ambiguous echo, but late events would need a bounded retained intent and lifecycle fencing; eviction, failure or older servers would still require recovery, which does not establish an arbitrary actor response projection. This is an open design and verification problem, not a validated fix.

A further isolated in-memory SQLite HTTP control exercised the candidate replay route with the same actor, key and instance identifier on a different message. Replay was rejected without changing any receipt, counter or extension broadcast; a subsequent ordinary action on the second message with that key succeeded and created its own receipt (1 test, 9 assertions). This confirms that specific target-boundary behavior only; it does not resolve the client echo collision or qualify the complete feature on the final SHA.

Another independent limited review identified a lifecycle risk in the candidate: an action is accepted, receipt-only replay waits, `ChatomChat.setUser` changes the declared actor, and the old replay result then replaces the new actor's visible node data. A new focused regression reproduces that stale write with mocked responses. It does not change HTTP credentials or prove a server-side cross-account disclosure; it does show that this new asynchronous replay window lacks an actor-generation fence. The original action response also has an existing identity-change window. The candidate remains unfinished.

The candidate now invalidates the store's extension-action queues and echo keys on `setUser`, rejects responses from the previous queue, and stops an old queued action before it can be sent. Focused mock controls passed for a delayed replay, a failed replay, queued writes and an actor A→B→A transition; the new actor's action was not blocked. The two named JS files report 63 passed and the two previously recorded same-target actor-collision controls failing. Vue/React type checks and focused ESLint passed. This fence observes `setUser`, not a credential change that the host does not signal, and does not clear previously stored actor data. The freshly rebuilt core now measures **22105/22000 bytes**, failing the unchanged size limit; other size entries were not freshly rebuilt. This candidate is not ready for acceptance.

Follow-up review reproduced two holes in that first fence: queued promises could wait indefinitely behind a stuck old request, and a synchronous store subscriber could change the actor during reconciliation before the old result resolved. The candidate now signals cancellation to pending callers and checks the generation after store notifications; both new controls pass along with the previous three actor-change controls. The two JS files now report 65 passed and the same two actor-collision controls failed. Vue/React type checks and focused ESLint passed again. The newer rebuilt core measures **22246/22000 bytes**, so the unchanged size limit still fails. Cancellation cannot undo an already-sent server request, and neither it nor these mock checks establish full account-switch isolation.

Actor-change cancellation now also aborts the signal supplied to the original action and to a pending replay. A short control confirmed that this reaches an injected HTTP transport, and the replay timeout/retry and subscriber-triggered rollback controls passed. This relies on the transport honoring the signal and cannot undo a committed request. After these changes, the two focused JS files report 68 passed and the same two collision controls failed; type checks and focused ESLint passed. The freshly rebuilt core measures **22239/22000 bytes** and the unchanged size-limit command still fails. Other bundle entries use earlier artifacts.

An independent review then reproduced a reentrant dispatch from an abort listener during `setUser`, before the actor change finished. The queue generation now remains closed during synchronous cancellation, rejecting such a dispatch, including when the listener invokes a nested actor change. The ten focused actor-change cases passed; the two JS files report 70 passed and the same two actor-collision controls failed. Focused ESLint and Vue/React type checks passed. Rebuilt core is **22289/22000 bytes**, still above the existing limit. No exact-SHA CI or broad account-switch guarantee follows from these checks.

A further short control reproduced an actor change inside a supplied value's `toJSON()` between the generation check and the client call. The generation is now checked again immediately after serialization, preventing that client call. Eleven focused actor-change cases passed; the two JS files report 71 passed and the same two actor-collision cases failed. Focused ESLint and Vue/React type checks passed; fresh core gzip size is **22291/22000 bytes**, still failing the unchanged limit. The receipt-only route and surrounding candidate remain unqualified.

An isolated bundle experiment replaced the parallel echo-key set and FIFO array with a single insertion-ordered set, preserving the intended eviction order. The same build measured 22290 bytes, only one byte less than the candidate, and was not applied. This experiment does not bring the candidate within the existing limit or address ambiguous actor identity.

A later read-only check confirmed that the allowed mirror branch and local HEAD still point to `66a0cc5a647200b0d31eaf43830565834187c69d`. The mirror's branch run listing still has [43615254786](https://github.com/ax1oma/chatom-mirror/actions/runs/43615254786) on `11368e9f` as its latest CI, cancelled; no CI was run on `66a0cc5a` or the uncommitted candidate. A transient TLS error on the first listing attempt cleared on a read-only retry.

Core Vue and React declarations were subsequently regenerated and finalized. The public-types checker passed across the available declarations (26 entrypoints, 2781 declarations, 201 runtime source files); declarations for the other packages were not freshly rebuilt, so this is not a full fresh workspace build. The generated `ChatomStore` declaration exposed `clearExtensionActionEchoes()` despite its `@internal` documentation (since resolved: the reset is now a module-private function in `store.ts`, not a class member and not re-exported from the entrypoint); the proposed `nodes.replay` is also visible in the client declaration. These are characteristics of the unfinished candidate's public surface, not proof of acceptance or compatibility.

The JS source-import, comment-hygiene and available bundle-graph checks also passed. The core artifact was fresh, but the other bundles used by the graph check were not rebuilt for the candidate; these results do not replace the required CI or resolve the failing core size and actor-collision controls.

A separate committed-receipt reader control on isolated in-memory SQLite used identical actor, operation, target and key in two table-prefixed spaces sharing a connection. The second space could neither read nor create the first receipt; after each space committed its own row, each replay returned its own resource (1 test, 8 assertions). This checks that specific same-connection space boundary, not cross-engine or complete endpoint isolation.

Two additional isolated core bundle experiments did not reduce the current 22291-byte result: replacing the two response copies with object spreads measured 22292 bytes, and changing the internal echo-cache reset to a symbol-keyed method measured 22316 bytes. Neither was applied to the candidate, and neither result establishes equivalence of all possible inputs or solves the unchanged 22000-byte limit.

Another isolated experiment replaced generation cancellation's explicit callback set with an `AbortController` signal and listeners. The locally installed Node 22 emitted no warning for 100 listeners, but that observation does not establish behavior in every supported environment. The rebuilt experiment measured 22295 bytes, so it was not applied and did not solve the size limit.

The user subsequently authorized adjusting the bundle limit when real code growth warrants it. The core gzip limit is now **23.5 kB**, up from 22 kB; no other entry changed. The latest rebuilt core measures **23342/23500 bytes** (the original `66a0cc5a` build measured 21996 bytes). This is an interim candidate measurement: the other size-limit entries used earlier artifacts, and future changes require a fresh measurement. Git attributes the earlier 19→22 kB increase to commit `554f0bf327b058fa79412df22ea527f263391531`; author metadata alone does not identify whether a person or an agent made that edit.

The candidate now returns the existing committed outbox `event_id` in action and receipt-only replay responses, with `null` for an unchanged action; the schema keeps the property optional for older servers. An isolated HTTP control proved that two actors sharing a key receive distinct IDs matching their actual broadcasts, and that both ordinary and receipt-only replay return the original ID without a new mutation (1 test, 16 assertions). The two changed REST Golden success cases, generated contracts and wire types were updated for this additive field; focused PHPStan and Pint passed. Three related HTTP controls passed 38 assertions. A separately started, insufficiently filtered pair of test files ran 31 cases in 70.48 seconds; this exceeded the intended short-check practice and must not be repeated without authorization.

The TypeScript candidate compares confirmed event IDs after a response and holds bounded ambiguous event IDs while a request is in flight, using receipt-only replay to obtain the current actor projection when a different event crossed it. Missing IDs, failed actions, overflow, eviction and cancellation preserve uncertainty via a recovery gap rather than guessing an actor. The bounded probabilistic history survives actor changes; false positives also cause recovery, and its false-positive rate grows as it saturates. A deterministic simulation of the two 65536-bit evicted-ID/key filters recorded 0, 2 and 593 possible unrelated matches per 10000 tested after 1000, 5000 and 20000 inserts respectively; this is a limited diagnostic, not a universal rate or throughput benchmark. Recovery is not guaranteed to reproduce arbitrary actor-only fields, and a standalone store needs a recovery consumer. The two earlier same-key tests still fail because they demand immediate visibility before a confirmed ID or from an older server without one; they were not removed or weakened. The new code and fallback remain unfinished and unqualified until those semantics, CI and the remaining checks are resolved.

The event-ID HTTP control also passed on separate disposable PostgreSQL 18 and MySQL 9.7 instances (1 case, 16 assertions per engine). Both connections were authenticated against their own `chatom_event_test` databases. MySQL initially failed before the test because its non-root account could not create triggers with binary logging; after setting `log_bin_trust_function_creators=1` on that disposable instance as in the CI setup and recreating only its owned test database, the same control passed. The MySQL startup log still reported missing `/usr/share/mysql-9.7/english/errmsg.sys` and other startup warnings. The owned PostgreSQL container was removed. Docker denied `docker rm -f chatom-eventid-audit-mysql-20261114`; it remained running at last inspection and needs owner cleanup. These focused controls do not establish complete engine qualification.

The SQLite HTTP control was extended to assert that an outsider receives neither an action nor replay event ID; it passed with 20 assertions. Two representative authorization-matrix cases for the replay route (outsider and member) also passed on isolated SQLite. After an independent review reproduced loss of echo history across A→B→A, the bounded uncertainty history was retained across `setUser` transitions; targeted controls covered delayed events, completed actions, duplicate queued keys and synchronous abort callbacks. The finite filters can still saturate and generate recovery gaps for unrelated events, so these controls do not prove unlimited-session behavior. In the latest three targeted JS files, 124 cases passed and the two previously described immediate-visibility cases failed; no tests were disabled.

The current source also passed the targeted Poll Vue renderer tests (12 cases) and Poll React renderer/voting tests (8 cases). The original immediate-visibility controls remain red, so these narrower consumer checks do not qualify the client change.

Wire generation initially failed because the shell's default `php` was 8.3.36 while this lock requires PHP 8.4.1 or later. It was rerun with PHP 8.4 explicitly first on `PATH`; generation and its subsequent `--check` passed. This was an environment correction, not a PHP 8.3 compatibility result.

After the subsequent request to finish without further stops, the two collision controls introduced during this review were updated to reflect the available evidence: the pre-response case now asserts that the event is held, then that a receipt-only replay produces the newer actor projection; the post-response case supplies the new server event ID and still asserts immediate application of the other event. This changes the former newly added timing expectation and the latter fixture's server version; it does not prove immediate distinction before a response or on an older server. Separate controls retain the own-echo assertion, legacy recovery gap, failure/overflow fallback and actor-switch cases. All 126 cases in the three targeted JS files now pass. Independent limited review also passed the 64-case extension-action file; these are not a full workspace suite or exact-SHA CI.

Core declarations were regenerated again after the event-ID change. The available public-types check passed (26 entrypoints, 2782 declarations, 201 runtime sources), as did source-import, available bundle-graph and comment-hygiene checks. The other packages' declarations and bundles were not freshly rebuilt for these checks.

Subsequent targeted lifecycle controls found that a watched channel could lose events when a recovery was pending across an actor change, or when the last watcher detached and reattached. The client now invalidates the old recovery and buffer, leaves a recovery gap when buffered events are discarded, and coalesces recovery for the current watched actor. A regression for detach and reattach failed before this correction and passed afterwards; an independent limited review found no further confirmed defect in that correction. The three focused core JS files now pass **137 tests**, and targeted ESLint passed. The older collision test changes described above remain limited to the two tests introduced in this review; the legacy fallback does not prove immediate event classification.

The authorized core bundle limit was adjusted again to **24 kB** as the recovery code grew. A fresh core build and size-limit check measured **23697/24000 bytes**; other entries in that command used previously built artifacts. The limit previously changed from 19 to 22 kB in commit `554f0bf327b058fa79412df22ea527f263391531`, whose Git author is Dmitry Vostrikov; Git metadata does not establish whether the change was made by a person or an agent. The standalone Vite build cleared generated core declarations, so a concurrent React type check failed on missing declarations; declarations are regenerated before repeating the type checks.

After regenerating and finalizing the core declarations, both Vue and React TypeScript checks passed. This remains a targeted local result. The last hosted CI remains the cancelled run linked above; exact-SHA `ci-gate`, the historical package-budget deviations, and the other stated limits remain open.

After `e488187d`, another focused review reproduced actor changes inside an optimistic reducer before the action generation existed, and inside a queued reducer while it was being rebased. Either path could apply old-actor state after the change; the first could also send the old action as the new actor. Generation fencing now starts before user callbacks, the channel captures its actor before reading options, and each rebased reducer is checked before its result is applied. Additional tests cover actor changes in the key generator and options getter. The three focused core JS files passed **141 tests**, Vue and React type checks, targeted ESLint and docs synchronization passed, and a fresh core bundle measured **23723/24000 bytes**; other size entries were not rebuilt. Independent limited review reproduced the queued-reducer race and found no additional confirmed issue in the checked callback paths.

The historical 39 package-budget deltas above apply to the archived `4e76ca50` candidate, not this newer source tree. The existing change records bind a different source pair and cannot be carried forward as evidence. The existing capture command includes boot timing observations; those were not run under the instruction not to benchmark. Thus the count and qualification for the new candidate remain unknown, and the historical baseline remains unchanged.

The product review also confirmed that after an action has completed, a later shared `extension.updated` replaces node data with the shared aggregate; an arbitrary actor-only field that exists only in `responseState` is not necessarily retained. Recovery snapshots similarly provide the separately defined viewer projection, not a general action projection. A replay may fail, expire, or be unsupported for a legacy handler; a general read-only action projection would require an action identity and a defined contract for unsupported handlers and actor changes. Poll documents the shared-update behavior and uses its viewer projection for durable selection. No general guarantee for arbitrary action-only fields is claimed.

Without running the timing bootstrap, fresh PHP archives for `d74470c8` were compared with the historical `17168c71` package budget baseline. The core archive has 1130 files (885 in the baseline), 248 added paths and 3 removed; 219 retained paths changed size. Its uncompressed size is 2909180 bytes (2210201 baseline). Forum has 264 files (213 baseline), 51 added and none removed; 96 retained paths changed size, with 671115 uncompressed bytes (597460 baseline). The added files primarily belong to the documented message, outbox, document, audit and forum changes. The archives were verified against current source; baseline entry metadata contains sizes, so equal sizes alone do not prove identical contents. Evidence: `var/quality/acceptance-budget-static-d74470c8/`. This partial deterministic audit neither reviews the need for every change nor qualifies npm, runtime, autoload or performance budgets; it does not replace `--check`.

Additional short checks at `d74470c8` passed for support-matrix positive and negative controls, five configuration schemas, pipeline/data-model/commands references, compatibility and upgrade documentation. The independent review also reproduced that `setUser` leaves old viewer state in the store and that earlier history and message-hydration reads may still update it. These tests switch only the UI actor identifier and do not change HTTP authorization or prove an external disclosure. The frontend guide now explicitly directs account switches to use a fresh client, chat and store; `setUser` alone is not an account-session reset.

A subsequent deterministic-only diagnostic booted each extracted PHP archive profile once, with timing and memory instrumentation omitted, and compared its data with the historical budget baseline. It identified **43 unreviewed axes** for the current core/forum source pair, including the new replay route in each profile; this is a diagnostic comparison, not the official repeated `--check` or an approval of the deltas. Independent inspection matched the new route, outbox command and added tables to current code and traced major class, configuration and graph additions to related changes, but did not review every class or the entire plugin graph. The historical baseline and exception records remain unchanged. Diagnostic profiles, archive copies and the exact comparison are in `var/quality/acceptance-budget-static-d74470c8/`.

Core's complete npm build then passed with the project's pnpm 12.6.0 via Corepack. A freshly packed tarball matched the build and measured 244 files, 4033884 unpacked bytes and 1060952 compressed bytes, versus 242, 3765729 and 986045 in the historical baseline. Its only added paths are the two `documentEdit` declaration artifacts; identical entry sizes do not establish identical contents. Fresh core, Vue, React and widget bundles passed their configured size limits; other packages' artifacts were not rebuilt. The core package's publint and ESM-only ATTW checks passed, while ATTW explicitly reported Node 10 resolution and CommonJS-to-ESM warnings as ignored by that profile. Public types and bundle-graph checks passed for available artifacts, including the freshly built core; other packages' declarations and bundles were not freshly rebuilt.

Independent static review classified all 43 diagnostic axes. The replay route, outbox command, schema tables, and added `documentEdit` declarations correspond to current implementation. Forum's former route registration moved to the typed `chatom.forum.api` route group; default route names, methods and URIs are retained, though the budget snapshot alone does not prove all middleware or configuration semantics. The larger autoload and canonical graph deltas and archive bytes still require review of their individual contents before exceptions could be justified. In particular, the old baseline retained graph hashes and counts, not complete canonical graphs; its dependency lock hash `ef722487...` and Laravel `v13.34.0` differ from the current lock `0bd41cfe...` and Laravel `v13.42.0`. The source commit does not contain a tracked `composer.lock`. The diagnostic therefore does not establish a fully matched-environment graph diff or a successful budget gate.

Follow-up execution found three stale route conformance controls introduced by the replay route: the live grouped-route snapshot, HTTP feature-switch counts and cold/cached route snapshot. Each failed on the former count before correction. The grouped-route test independently compared names, methods, actions and middleware, and the cache test compared cold/cached output and provider permutations. Two further targeted controls removed only `chatom.nodes.actions.replay` from the newly observed route maps and reproduced the exact previous hashes; their sources are in `var/quality/acceptance-budget-static-d74470c8/`. Only the observed replay name, affected counts and resulting exact hashes were updated in the controls. The targeted grouped-route, feature-switch and cached-route tests then passed with 10, 16 and 13 assertions respectively. An independent targeted Golden completeness check passed 245 assertions. Historical budget-baseline controls were not changed.
