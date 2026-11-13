# Proposals left out of the branch

These are not implemented. Each one either drops a proof, rewrites a measured baseline, or would claim a result that was not run. Another pass can take them one at a time.

## MySQL catalog proofs do not run on the only MySQL CI lane

`SchemaDoctorHarness::provable()` returns true for PostgreSQL 17/18 and MySQL 8.4 only. The same predicate is copied in `tests/Integration/Schema/TwoSpaceMatrixTest.php`. Skip messages in the schema integration tests still name PostgreSQL 17 and MySQL 8.4, and `tests/Fixtures/Architecture/runtime-applicability.json` records those strings.

After this branch, CI starts MySQL 9.7 only. The doctor proofs skip there. PostgreSQL 18 still runs them. Turning `provable()` to MySQL 9.7 without a 9.7 run would either be an unearned claim or a red CI lane. The next step is to run the schema doctor tests on MySQL 9.7 and only then change the predicate, the skip text, and the applicability fixture together.

## Do not adopt MySQL 26.10 or PostgreSQL 19 yet

On 2026-11-13 the newest PostgreSQL stable was 18.7. PostgreSQL 19 was release candidate 2, with a planned general availability later that month. MySQL 9.7 is the current LTS line this repository already runs. MySQL 26.10 is the innovation line from the October 2026 release and is not in the suite. Moving the matrix there is a new qualification, not a deletion of a duplicate lane.

## Rebaseline the bench stand only with a new capture

`bench/compose.yaml` and `bench/versions.lock.json` still pin `postgres:17`. Actions bench jobs use `postgres:18` because the support gate rejects a service image outside the matrix. The paired smoke compares two revisions on the same job image, so both sides move together. The published numbers under `bench/baselines/` and `docs/reference/performance.md` were captured on PostgreSQL 17.11. Replacing the compose digest, or rewriting that generated paragraph to say 18, would present a different machine as the old capture.

## The server root suite still runs Unit and most of Arch

A file count, not a Pest run: root `Unit` is 83 `*Test.php` files and none bind `TestCase`. `Consumers` is 11 files, 8 of them pure. Cutting the server Pest command down to Integration, Feature, and Modules would drop `Performance` (Postgres contention and the MySQL index-choice tests) and two Arch files that read the live connection (`tests/Arch/SchemaJsonColumnsTest.php`, `tests/Arch/ProjectionRecoveryCoverageTest.php`). Golden on MySQL would also disappear. That cut was not made. A later command can skip Unit and the Arch files that do not touch the job connection, and must keep Performance, Golden, Integration, Feature, and Modules.

## Forum and voice-message tests still run twice on each engine

Root `phpunit.xml` `Modules` includes `packages/forum/tests` and `packages/voice-message/tests`. The new package jobs run those directories again through each package's own Pest binary and bootstrap. Deleting them from `Modules` would shorten the root server suite. It would also stop running them under the root `TestCase`. That needs a case-by-case check before either copy is removed.

## Coverage is still a third full SQLite run

`composer test:coverage` is unchanged. Parallelizing it is plausible and was not done. The coverage script has its own process and memory settings, and a wrong change shows up as a false coverage percentage rather than a faster green run.

## PHP 8.4 is still a required cell

The SQLite matrix is still PHP 8.4 and 8.5. Dropping 8.4 would remove one full SQLite cell. The support line is `^8.4`, and recent fixes were about PHP 8.5 failures that 8.4 did not show. Cutting 8.4 is a support change, not a runner tweak.

## The JS job runs the client suite twice

`pnpm quality:js` builds, lints, typechecks, runs `lint:packages`, then coverage. The next step, `scripts/check-clients.sh`, installs again and repeats build, lint, typecheck, `pnpm test`, and `lint:packages`, then does the checks `quality:js` does not do (`generate:wire --check`, AsyncAPI, `check-js-pack`, `size`). This happens on Node 22 and on Node 24.

Do not delete `pnpm test` from `check-clients.sh` as it stands. The script is the client gate for more than that one job, and `quality:coverage` is not the same command as `pnpm test`. A later change can split the script into the part the quality script already ran and the tail that is unique, and keep the coverage artifact upload.

## Intentional repeats that stay

- The PostgreSQL job runs `ConcurrencyHarnessTest` again after the root suite. The step is marked repeatability. Removing it weakens that check.
- `docs.yml` runs the language and PHP gates that `composer docs:check` also runs. A docs-only dispatch does not run the CI lint job, so those steps are the gate for that workflow.

## Hot paths

A read-only pass did not find a production N+1 where the neighboring code already batches the same read. History, search, pins, mentions, and viewer state already batch. Per-row reads that remain are lock order or repair. No production PHP was changed.

Race tests sleep (`usleep(400_000)` in the Postgres message idempotency race and its siblings) to hold an overlap window. Replacing that with a lock poll would change what the race proves. Not touched.

## Security review, 2026-11-13

The pass covered HTTP visibility, message policy, webhook signing, egress, search bindings, attachment finalize, and the voice probe. Two items stay here because changing them changes a shipped behavior.

Poll `close` is any interactor who already has `ChannelAction::InteractWithExtension`, the same grant as voting (`packages/poll/src/Internal/Handlers/PollHandler.php`). `packages/poll/docs/index.md` says a poll never locks and voting never stops. `PollPostgresRaceTest` closes through `ExtensionActionService::act(..., 'close', ...)`. Restricting `close` to the message author, or removing it, changes that call. Either document the current grant or add a versioned author-only action. Not done here.

`FlysystemStorageDriver::temporaryUrl()` returns `disk->url($path)` when the disk cannot sign. The class comment states that fallback, and `AttachmentsSignedUrlCheck` only warns. Refusing those URLs would break locators on disks without temporary URLs. The object key is `chatom/{space}/{channel}/{opaque id}`, not the client filename. Not done here.

The ambient-proxy hole in `DeliverWebhook` is a separate commit. It does not change a method signature. Delivery was already specified as a direct connection to the pinned address, and there is no proxy key in `config/chatom-webhooks.php`.
