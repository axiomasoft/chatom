# Chatom internal review and release-candidate qualification

The owner accepted this work on 2026-11-03: independently review the shipped Chatom packages, repair demonstrated defects, preserve public contracts, and qualify a local release candidate. Publishing, tags, remote changes and native planner state are outside this execution. The AI transcript H/A/L/V contract remains separate; its earlier host checkpoint is evidence for its recorded tuple, not automatic qualification of this source revision.

The configured `chatom-reviewer` rules were used by an independent agent. The owner clarified that **Argon is reached through `agy` / Antigravity**; `/home/vostrikov/.local/bin/agy` and its CLI help were confirmed. Argon itself has not run and is the next session's requested review route. Review so far covered core authorization/read paths, durable relay/push, attachments storage, poll locking, forum visibility, media guards, providers and JS recovery/retry paths. This was a targeted source review backed by executable gates, not proof that every possible defect is absent.

## Repaired findings

1. **Webhook authority after IO.** Endpoint disable, revoke or revision changes during DNS/signing preparation or a redirect could leave the next request using stale authority. The existing job now reloads and checks the endpoint immediately before each HTTP POST. The existing suppression ledger handles denial; no second worker or delivery identity was added. Regressions exercise DNS disable, secret-store revoke and a revised same-origin redirect.
2. **Push authority after host dependencies.** Presence, actor-directory and driver preparation could outlive recipient/message authority. Preparation now precedes fresh reads, and the exact recipient seat/preference is checked again after host policy/projection work, before the final lease guard and provider call. Regressions change membership, preference and message visibility during presence IO and preference during the host channel grant.
3. **Stale JS recovery/history.** Responses from an old connection or a request predating authoritative clear could restore removed data, checkpoints or cursors; old cleanup could erase newer request state. Private lifecycle tokens and identity-guarded cleanup now fence those writes. Authoritative clear also removes the channel unread count.
4. **Changed optimistic retry input.** Retry previously reconstructed a partial input from the displayed message, losing rich content, silent/reply/parent/extra fields. The client now snapshots the exact JSON request and query space, preserving them across retries and caller mutation. Older local rows without that request remain displayable but return `undefined` on retry; the upgrade guide documents explicit new-send handling.

The independent reviewer approved the repaired PHP diff after the additional host-grant race was reproduced and closed. Root review checked the JS implementation separately. Meaningful red/green runs are retained in the evidence root below.

## Existing quality gates

The adopted Rector rules identified 66 PHP files. Reviewed transformations preserve declared nullable types, callback contracts, short-circuit/order behavior, query ordering and public signatures. `AgentReplyException::$reason` was retained; its constructor remains equivalent and no broad Rector exception was introduced.

The public PHPStan profile now loads the same existing legacy-host compatibility resolver as the whole-source profile. Its exact compatibility allowlist was not broadened. A two-profile regression still rejects the same three forbidden legacy consumers.

The existing exact mixed-member catalogue now contains 202 records, retaining all 130 original keys and the unchanged nonfinal policy. The 72 added records identify actual public JSON/engine boundaries and concrete owner regressions; four older channel constructor test references were corrected. No wildcard exception, new analysis baseline or disabled check was introduced. Additional authority-handle deserialization, detached JSON value/wire and actual send/edit capability assertions cover previously undocumented boundary provenance.

The strict policy loader now handles PHP configuration maps through the same recursive parameter/include validation as NEON, isolating configuration-local variables. Positive and negative tests cover valid service metadata, direct/nested suppression attempts, cycles and invalid return values.

An earlier type-coverage process returned zero despite six missing fork results. That partial percentage is not accepted as complete evidence. The existing gate now bounds fork memory and verifies the fresh JSON report against exactly the plugin's selected files. The actual bounded run covers all 1386 selected files, with no omissions/duplicates/unexpected rows or warnings, at 99.75% against the unchanged 99.5% threshold. Fixture tests prove a producer's zero exit cannot make missing, duplicate or unexpected rows pass.

Four VitePress dead links to repository files outside its source root were replaced with repository source links. Generated package documentation was not edited by hand.

The full runs also exposed checked-in inventory drift. The existing maps now record exactly the four previously approved transcript types and pin the two supported SPI surfaces. Original migration digests, phase records, status claims and interfaces remain intact. Negative controls still reject omitted rows, unapproved methods, wider SQL operations and missing guards. The removed historical audit remains a historical reference; current T55/T56 sources point to their adopted ADR. The generated upgrade section was updated through its generator.

BC snapshot tooling omitted exports from declared `autoload.files` outside `src`. It now includes the exact owning files, with physical-file deduplication and missing/foreign-path refusal. Testkit's 19 fixture functions are measured; export equality and public-manifest completeness remain strict. The actual Testkit preparation gate and 14 focused cases passed.

The server runner used the pre-18 PostgreSQL tmpfs path. Numeric PostgreSQL 18+ image tags now mount the parent directory, and an early failed start prints the owned server log before cleanup. Real PG18/PHP85 preflight plus an existing SQL test passed, as did 19 runner unit cases. The earlier local PHP images were rebuilt from the already adopted Dockerfile, which supplies npm, ffmpeg and the required locale.

Three unavailable-trait dependency probes could produce a caught JSON receipt on PHP 8.5. Actual production class composition now occurs outside the probe receipt catch; both interpreters still require a native process failure and the exact denied dependency/owner diagnostic. Twelve runtime dependency cases passed on each PHP version. JSON roundtrip assertions now use the existing strict canonical JSON expectation, retaining types, list order and every field while accepting MySQL object-key ordering. The poison invalidation row uses a JSON-path predicate instead of text whitespace matching. All 102 affected cases ran on MySQL 9.7 (98 passing, four explicitly optional owner skips); the final corrected node-upgrade assertion also passed on MySQL 8.4.

The seven gitleaks findings were independently traced to historical isolated test fixtures. Only their exact commit/path/rule/line fingerprints were added to `.gitleaksignore`. The pinned scanner then inspected 1094 commits and reported no leaks. No wildcard suppression or history rewrite was added. Glossary fixes likewise preserve only five exact AgenTools source spellings and distinguish the root namespace from a suffix inside another owner's namespace; the negative controls remain executable.

## Dependency and environment evidence

Local Composer locks are ignored development inputs. The root lock was refreshed with only `symfony/mime` changing version, from 8.1.7 to 8.1.10; the core package lock metadata was refreshed without package-version changes. The [Symfony advisory](https://symfony.com/cve-2026-45070) confirms the patched floor. Runtime Composer audit and production pnpm audit found no advisories after resolution. The full dev audit reports the already documented `symplify/rule-doc-generator-contracts` abandoned-package exception; this is not a clean raw exit for the older local Composer version and is not represented as one.

PHP checks use `/usr/bin/php8.4`; supported PHP/DB and Node lanes record their actual runtime separately. Node 22.23.4 was installed alongside the existing Node 24 runtime without changing the default alias. Disposable DBs and packed consumers use their existing owning runners and isolated resources.

## Qualification evidence

Evidence root: `var/quality/package-release-readiness-20261103T044710Z`.

Commands, exits, durations and logs are recorded as `*-command.json` / `*.log`. `source-before.json` identifies the initial branch/HEAD and clean index. `development-locks-before.json` and `development-locks-resolved.json` identify the local dependency inputs. `js-fix-*` contains independent JS red/green runs and hashes.

Runtime/package source was frozen at `be809dc15a75e29e3e6622c618cab8d6957e0fae`; reconciled gate/runner source is `f4e8b75bd13172603cb2a55d3a4b28dc423083aa`. `candidate-inputs-final.json` hashes 4291 tracked files and ten dependency inputs and independently proves zero package-source or dependency changes between those commits. Later report-only changes do not change the qualified archives.

| Check | Observation and evidence |
| --- | --- |
| Adopted PHP quality | Exit 0, complete 1386-file type report at 99.75%; `php-quality-final-guarded` |
| JS quality and coverage | Exit 0 on Node 24 and Node 22.23.4; `js-quality-final`, `js-node22-qualified` |
| Seven owning PHP suites | Every executed test passed; two driver-specific cases skipped on SQLite. The batch's final dependency-analyser error was repaired and that owning check passed separately; `package-suites-qualified`, `webhook-deps-final` |
| SQLite/PHP 8.4 and 8.5 broad runs | Original failures retained. Corrected architecture/tooling, dependency and zone cases qualified separately; no claim that the original broad commands passed |
| PostgreSQL 17 broad run | Original architecture/tooling failures retained; no failing runtime case outside Arch/Unit-Quality. Final PG18 run supplies fresh server coverage |
| MySQL 8.4 broad run | Five JSON-test failures retained, with corrected affected cases and MySQL 9.7 coverage. Known-red classifier rejected these as new failures; the catalogue was not extended |
| PostgreSQL 18/PHP 8.5 full run | **Exit 1: 5972 cases, 13 failures, 75 explicit skips**, 34652 assertions; `root-pg18-final`. This remains unfinished qualification |
| Installed PHP consumers | All 16 configured cells have successful actual receipts; `php-consumer-receipts` |
| Reference applications | Installed Laravel/comments and TypeScript/forum applications passed; `laravel-receipts`, `ts-receipts` |
| Docs | Native `docs:check` and VitePress build passed; `docs-check-final`, `final-docs-build` |
| Release preparation | Seven package splits passed, no temporary refs retained. All seven BC preparation checks pass under the existing no-prior-baseline policy; this does not assert historical compatibility |
| Archives | Seven Composer ZIPs and six npm tarballs were built and hashed; the repeat build matched all seven ZIPs and the core tarball. Payloads were subsequently deleted at the owner's cleanup request; manifests and observations remain |

An exploratory Rector run explicitly targeting tests outside the adopted production-only profile suggested existing test-style rewrites. These were not applied or represented as a failed production gate. The adopted production profile and package bytes remain those of the passing quality run.

### Retained limitation: lifecycle fingerprint

The original 16-cell command failed in its last MySQL lifecycle cell: core definitions hash differed after forum removal, while core body, routes and schema hashes matched. Two fresh complete lifecycle executions passed, including the uninstrumented final execution, with the same baseline/removal hash and unchanged package bytes. Aggregate coverage is **15 original successful receipts plus one fresh final successful receipt**; the original command remains failed in evidence. The cause of the initial effective-definition difference is unproven and is not labelled repaired. Both failed and successful observations are retained in `consumer-observations`; disposable application copies were removed. A release reviewer must retain this observation when assessing repeat CI evidence.

### Release and transcript boundaries

Local release preparation is not remote qualification or publication. The adopted release verifier still requires successful `ci`, `quality`, `bench` and `docs` tag workflows on the exact candidate SHA. No tag, push, publication, native final-assurance acceptance or planner state transition was performed. Full source-wide remote qualification, including the documented driver-specific jobs and release gates, remains required.

The original H/A/L/V task still uses its existing handoff and result contract. This package review adds neither actual business Actions nor lifecycle/resource inventories, deletion authority or a native P11/live witness. A/L/V/I5.3 are not accepted by this report, and the earlier 168/4522 host result remains bound to its recorded tuple.

## Owner-requested session checkpoint and exact remaining work

The owner requested stopping this session after the current piece and continuing in a new session. The package is **not release-ready**. Runtime repairs, gate fixes and cleanup are committed; the following current PG18/PHP85 failures remain to diagnose and repair, without changing their acceptance criteria:

1. **Two schema-contract failures:** Forum and VoiceMessage `Schema two spaces up down doctor clean`, drift in `contract_bigint`. Owner: core Schema/Testkit. Inspect `packages/core/src/Schema/Internal/Services/{SchemaInspector,SchemaDoctor}.php` and `packages/testkit/src/Contracts/PluginContractTestCase.php`; reproduce the exact doctor findings before changing code or goldens.
2. **Six extraction failures:** all datasets of `tests/Integration/Extraction/PackageExtractionRehearsalTest.php` report `populated.json [tables] differs`. Owner: Schema/extraction harness. Compare actual and reference server observations; do not update baselines to hide drift.
3. **Five bench-tool failures:** four cases in `tests/Unit/Bench/CompareGateTest.php` and one in `SweepEvidenceTest.php` receive null where decoded CLI JSON verdict/counts are expected. Owner: bench tooling. Inspect subprocess exit/stdout/stderr under the actual Docker PHP85 environment before changing numerical thresholds or expected verdicts.

Start from `root-pg18-final/pgsql-junit.xml`, `pgsql-output.log` and `root-pg18-final-command.json`. Use the existing `scripts/t` runner with `PG_IMAGE=postgres:18 PHP_IMAGE_RUN=PHP85` and focused paths/filters. Rebuild shared JS outputs only when a selected publication/docs check requires them. The broad run above already exists; repeat it only after corrections warrant it. Two driver-only cases skipped by the owning SQLite suites still require their dedicated server executions if they are needed for final release qualification: `AttachmentSweepPostgresRaceTest` and `MySqlParentGuardTest`.

Use Argon through the actual `agy` catalogue/binding, not a search for a local `.claude` agent file. This review is separate from native planner final assurance; no automatic planner command or status edit is authorized here.

## Artifact cleanup and recurrence prevention

The owner explicitly requested removal of accumulated generated copies. **25 installed/profile trees, 166 generated payload paths, old compressed vendor backups, analysis caches and build archives were removed.** All 1858 protected compact logs/receipts/manifests were compared by SHA-256 and remain unchanged. `var/quality` dropped from approximately 23 GiB to 905 MiB. Canonical source repositories, their working dependencies, native WIP/index entries and planner state were excluded. `cleanup-result.json` and the path/protection manifests record the operation. Another 81 small scratch/build paths from this session were removed afterward.

The Chatom native consumer scripts now use one ownership-checked cleanup helper. Every generated application and archive directory is registered at creation; completed PHP rows are cleaned after receipt creation, and EXIT cleanup covers success and failure. Compact JSON observations remain separate from installed trees. Canonical/nonempty directories, changed owner markers and replacement symlinks are refused. Temporary archives are unique to a run, and the minimal runtime receives that actual archive path. Six focused cleanup cases plus existing consumer contracts passed (27 cases/345 assertions); a real packed PHP core cell passed and left no application or archive directory. Commit: `9eb858fa`.

Edufy's existing profile runner now wraps preparation/install/test in native top-level cleanup, removes its entire materialized owner/vendor/input trees, and restores compact manifests before native reinstallation when needed. Eight isolated lifecycle tests passed; this is fixture/filesystem evidence, not a new host/live run. Commit: `ac41e3a88f304119749975ccbf29cdea441820be` on the existing `feat/target-architecture` branch. The normal commit used an isolated temporary index to exclude the pre-existing native transcript-package WIP; every other native staged entry and all working file bytes were checked unchanged. No new branch or checkout was created.

Original host payload copies have intentionally been removed; their historical compact proof and original source references remain. A future host execution must rematerialize through the native runner and clean up afterward. Explicit release archive production remains available through `scripts/release/build-archives.sh <dir>`; do not retain copied vendors or full installed trees as evidence.
