# Proposals left out of the branch

These are not implemented. Each one either drops a proof, rewrites a measured baseline, or would claim a result that was not run. Another pass can take them one at a time.

## MySQL catalog proofs do not run on the only MySQL CI lane

`SchemaDoctorHarness::provable()` returns true for PostgreSQL 17/18 and MySQL 8.4 only. The same predicate is copied in `tests/Integration/Schema/TwoSpaceMatrixTest.php`. Skip messages in the schema integration tests still name PostgreSQL 17 and MySQL 8.4, and `tests/Fixtures/Architecture/runtime-applicability.json` records those strings.

After this branch, CI starts MySQL 9.7 only. The doctor proofs skip there. PostgreSQL 18 still runs them. Turning `provable()` to MySQL 9.7 without a 9.7 run would either be an unearned claim or a red CI lane. The next step is to run the schema doctor tests on MySQL 9.7 and only then change the predicate, the skip text, and the applicability fixture together.

## Do not adopt MySQL 26.10 or PostgreSQL 19 yet

On 2026-11-13 the newest PostgreSQL stable was 18.7. PostgreSQL 19 was release candidate 2, with a planned general availability later that month. MySQL 9.7 is the current LTS line this repository already runs. MySQL 26.10 is the innovation line from the October 2026 release and is not in the suite. Moving the matrix there is a new qualification, not a deletion of a duplicate lane.

## Rebaseline the bench stand only with a new capture

`bench/compose.yaml` and `bench/versions.lock.json` still pin `postgres:17`. Actions bench jobs use `postgres:18` because the support gate rejects a service image outside the matrix. The paired smoke compares two revisions on the same job image, so both sides move together. The published numbers under `bench/baselines/` and `docs/reference/performance.md` were captured on PostgreSQL 17.11. Replacing the compose digest, or rewriting that generated paragraph to say 18, would present a different machine as the old capture.

## Forum and voice-message tests still run twice on each engine

Root `phpunit.xml` `Modules` includes `packages/forum/tests` and `packages/voice-message/tests`. The new package jobs run those directories again through each package's own Pest binary and bootstrap. Deleting them from `Modules` would shorten the root server suite. It would also stop running them under the root `TestCase`. That needs a case-by-case check before either copy is removed.

## Coverage is still a third full SQLite run

`composer test:coverage` is unchanged. Parallelizing it is plausible and was not done. The coverage script has its own process and memory settings, and a wrong change shows up as a false coverage percentage rather than a faster green run.

## PHP 8.4 is still a required cell

The SQLite matrix is still PHP 8.4 and 8.5. Dropping 8.4 would remove one full SQLite cell. The support line is `^8.4`, and recent fixes were about PHP 8.5 failures that 8.4 did not show. Cutting 8.4 is a support change, not a runner tweak.

## Intentional repeats that stay

- The PostgreSQL job runs `ConcurrencyHarnessTest` again after the root suite. The step is marked repeatability. Removing it weakens that check.
- `docs.yml` runs the language and PHP gates that `composer docs:check` also runs. A docs-only dispatch does not run the CI lint job, so those steps are the gate for that workflow.

## Correctness notes left unchanged

These would change an outcome that ships today. They are not patched.

- `WebhookFanout::isUniqueViolation()` treats SQLSTATE `23000` as a duplicate key. On MySQL that state is every integrity error. A foreign-key or `NOT NULL` failure is swallowed, the fan-out returns no delivery id, and the event can still be marked `fanned`. Rethrowing those `QueryException`s would roll back the outbox transaction, including the domain write in that transaction. `packages/webhooks/src/Internal/Services/WebhookFanout.php`.
- `EloquentAttachmentStoreRepository::validToken()` accepts a different spelling than `KeyShape::accepts()` (wrong case, leading zeros on bigint). The database then resolves the canonical row. Rejecting those spellings changes tokens that succeed today into `AttachmentNotValidated`. `packages/attachments/src/Internal/Persistence/EloquentAttachmentStoreRepository.php`.
- `PollTallyRebuilder` inspects and applies only space id `default`, through unbound `PollExtension::query()`. Other spaces come back `wrong_space` with `drifted: 0`. Using `forSpace` would stop that refusal. It may be the contract. `packages/poll/src/Internal/Repair/PollTallyRebuilder.php`.
- The same rebuilder treats JSON `true` as equal to any positive tally, not only `1`. `PollTallyRebuilderTest` only pins the one-vote case. Mapping `true` to `1` would change dry-run `drifted` for every larger tally.

## Webhooks reads the core outbox by table name

`packages/webhooks/src/Internal/Plugin/WebhookBacklogDoctorSlice.php` loads `outbox` through `$space->table('outbox')` and takes `min('available_at')`. The public outbox port, `OutboxWriter`, stages and consumes rows. It has no age query. `DeliveryStorage` and `RelayDoctor` are `Chatom\Outbox\Internal`, which webhooks cannot import. `outbox_age_seconds` is the documented `DOC-BACKLOG` field. A new public port changes the SPI. Dropping the query changes the doctor payload and `SIG-OUTBOX-AGE`. Not changed.

`WriteOwnership::bindMethod()` does not follow a callee return type unless the call is `$this->method()`. `SpaceTransactions::connection()` therefore leaves `->table($outbox)->min(...)` invisible to the read and write gates. Tightening that scanner also has to keep own-table reads, including names passed as strings (`ForumTaxonomyGraph::assertParent()`). `ArchitectureGateScanner::OWNED_TABLES` is a shorter list than `tests/Fixtures/Schema/logical-ownership.json`. Those missing names are not written from `packages/core/src` today. Updating the scanner is a gate change, not a behavior fix, and was not done beside the doctor query.

## Copied storage coercions

Five packages each have `Internal\Support\StoredValue` (`attachments`, `forum`, `poll`, `testkit`, `webhooks`). `string()`, and where present `integer()` and `map()`, are the same logic and the same exception text. They are not aliases of `Chatom\Support\Internal\Values`: that class adds the PHP type to the message, and `record()` casts keys to strings while `map()` rejects a non-string key. Features cannot import core `\Internal\`.

Collapsing them means a new public core type, an `#[Api]` entry, and a manifest update. That widens the supported surface. It was not done in this branch. A later change can add the type, switch the five classes to delegate without changing exception text, and leave `forum`'s `key()` where it is (`TypeError`, not `UnexpectedValueException`).

`ImmutableJson` in core documents and in attachments is a different shape: attachments validates object keys and rejects a list, core copies a JSON value. Same filename, not the same function. The two `RedisDriverFactory` classes and the two `WebhookStorage` classes are also different types that share a name.

## Hot paths

A read-only pass did not find a production N+1 where the neighboring code already batches the same read. History, search, pins, mentions, and viewer state already batch. Per-row reads that remain are lock order or repair. No production PHP was changed.

Race tests sleep (`usleep(400_000)` in the Postgres message idempotency race and its siblings) to hold an overlap window. Replacing that with a lock poll would change what the race proves. Not touched.

## Security review, 2026-11-13

The pass covered HTTP visibility, message policy, webhook signing, egress, search bindings, attachment finalize, and the voice probe. Two items stay here because changing them changes a shipped behavior.

Poll `close` is any interactor who already has `ChannelAction::InteractWithExtension`, the same grant as voting (`packages/poll/src/Internal/Handlers/PollHandler.php`). The poll page now says that. Restricting `close` to the message author, or removing it, still changes `PollPostgresRaceTest` and every caller of action `close`. That part stays here.

`FlysystemStorageDriver::temporaryUrl()` returns `disk->url($path)` when the disk cannot sign. The class comment states that fallback, and `AttachmentsSignedUrlCheck` only warns. Refusing those URLs would break locators on disks without temporary URLs. The object key is `chatom/{space}/{channel}/{opaque id}`, not the client filename. Not done here.

The ambient-proxy hole in `DeliverWebhook` is a separate commit. It does not change a method signature. Delivery was already specified as a direct connection to the pinned address, and there is no proxy key in `config/chatom-webhooks.php`.
