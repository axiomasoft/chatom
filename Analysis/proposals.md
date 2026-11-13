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

## Agent reply lock order

`AgentReplyGuard::lockAhead()` locks the channel row and then the trigger message before `fence()` locks the delivery lease. `revise()` locks the reply message after the slot id is known and before `edit()`, which locks the channel and then the message. `completed()` still locks only the delivery row and reads the slot. A lost lease still throws `AGENT_INVOCATION_LEASE_LOST`. This order was not run on PostgreSQL.

A document key named `token`, `secret`, or `password` still fails `DeliveryJson::rejectCredentials()` and aborts the invocation. Skipping that scan would let those sends succeed.

## Membership policy, repair coercion, and repeat transitions

Member add, remove, role change, and mute now resolve `ChannelPolicies::forChannel`, the same resolver channel update already uses. With no space override that is the default `ChannelPolicy`, so a Member add that succeeded still succeeds. An override now applies on the service path as well as on channel update. `POST /channels/{id}/members` passes the requested role into that check. The pipeline already rejected a role the default policy denies, so a default-policy Member add stays 201. A caller who could add a Member but not a Moderator is denied at the HTTP check as well.

`PollTallyRebuilder` truncates `totalVotes` with `(int)`, and `ReactionRebuilder` does the same through `Values::integer`. A stored `1.9` or `1.5` matches a count of `1` on dry-run and would be rewritten on apply. Reporting that as drift changes the dry-run payload.

`projectForViewer` still returns `messageId => instanceId => overlay`. A one-space call never enters the merge. A multi-space call no longer mixes two ballots that share a message id: the first space's overlay stays whole. The flat map still cannot show the second space's ballot under that same id. A history page indexes messages by id, so that second row is already dropped before projection. Nesting the public return under the space id would change the one-space lookup.

Repeating a hide still bumps `revision` because the enum-to-string compare never sees "already applied". `mute(null)` does not store an indefinite mute. `disable()` and an unchanged endpoint update always bump `revision`. `forum_topics.closed_at` is on the resource and is never written, and replies do not read it. Each of those fixes changes what the repeat returns.

## Space alias tables and attachment indexes still disagree

An alias of `default` still materializes the literal `chatom_` prefix before it sees a customized default table map, so boot can throw `does not share its storage identity`. Copying the target's materialized table map would keep that exception for a real mismatch. `Members::add` keeps the alias id, then `chatomSpaceId()` unwraps one hop, so the lock and the event are not the caller's `SpaceId`. Changing that changes event space ids.

A voice node stores `attachmentIndex` as the send-list position. The file read numbers rows by `created_at` then primary key, so a reordered send or two uploads in one second resolve the wrong file. Persisting the finalize ordinal is a new column. `attachmentIndex: "1"` is rejected by `integer:strict` on the voice and image rules. `fromArray` still falls back to 0 for a stored non-int so an old node still renders. A bigint channel uploaded as `01` keeps that spelling in the object key. Binding a bigint id as text can fail on PostgreSQL for paths that do not use `KeyShape::bind`. Push and notification history bind the channel and message id. Attachment `whereKey` does not. A poll retry of `["a"]` after `"a"` is `ReceiptConflictException` because the receipt hashes the raw JSON. Normalizing before the fingerprint would replay instead.

## Client display names are still keyed by a bare actor id

Message lists now treat the acting session as `user:` plus `effectiveUserId`, so an agent that reuses that id is not marked own and is not grouped with the user. `nameFor` and `avatarFor` are still called with `sender.id` alone (`MessageList.tsx`). Changing that argument would change the callback hosts already implement. `onMessageDeleted` checks `scope` and then ignores it (`realtime.ts`). `DeleteScope::SelfOnly` is delivered on `chatom.user.{type}:{id}`, which this client does not join, so a successful own-message delete can leave the row on screen until the next load.

## Delivery state must not reuse the row status as an outcome label

`DeliveryRelay` passes the delivery-row status (`succeeded`, `pending`, `leased`) into `Signals::deliveryState` as `status`. `MetricOutcome` has no `succeeded` case, and `LabelGuard::fromDeliveryStatus` would rewrite that word to `rejected` if it were copied onto `outcome`. The `SIG-DELIVERY` set stays `status=succeeded` with `lease=none|active|expired`. Do not add `MetricOutcome::Succeeded`, and do not move the row status onto `outcome`. The dead-letter count stays `dead`.

## Second pass, left unchanged

These came out of the next read of areas the first pass did not edit. Each one changes a result, a page, a grant, or a doctor/telemetry label, so it is not in the branch.

- The JS client loads `GET /channels` once and keeps `page.data` (`packages/core/js/core/chat.ts`). The response carries `meta.next_cursor`. Walking that cursor changes which channels land in the store.
- Vue `VoiceMessageRenderer` passes any attachment URL to `new Audio`. React allows only `https?`. Matching them changes which URLs the Vue player will load.
- `MessageActions.vue` starts unpinned and always sends pin first, ignoring pins already on the store. Reading the store first changes the first click.
- `BroadcastingPlugin` wakes send, edit, delete, reactions, node actions, member add/remove, and read. Pins, channel update/archive/delete, and role changes stay pending until `chatom:relay`. Waking them at commit changes when those events arrive. `AllPipelinesGraphTest` currently asserts those stages are absent.
- `direct` is not a registered channel type. A DM can be opened and listed, and grant checks throw `InvalidChannelTypeException`. Registering a `direct` definition gives those members real grants.
- `mute(null)` is documented as indefinite and does not store a mute. Null is also how unmute clears `muted_until`. A separate stored value would change today's result.
- Rejoining a left member sets the role and does not bump `revision`, so a `changeRole` read from before the leave can still apply. Bumping the revision makes that write `stale_revision`.
- A hide `reason_code` of 65–100 characters and a flag `reason` of 256–2000 characters pass validation and do not fit the MySQL and PostgreSQL columns. SQLite stores them. V1 column widths are frozen.
- `PollData` boolean rules accept `"0"`, and `(bool) "0"` is true, so that poll toggles as multiselect. Treating only `true`, `1`, and `"1"` as multiselect changes a stored `"0"`.
- `ReadChannelAccess::decide()` uses `find()`, which omits soft-deleted rows, so a trashed channel is already `channel_not_found`. `view()` on a receipt loads the tombstone with `lockChannelTransition` and then rejects it. Both deny. Another `trashed()` check on `decide()` would not change that result.
- Search `index()` never sends `cursor` and drops `nextCursor`. Threading it changes which rows a later request returns.
- Forum ranking subtracts one from the visible message count even when the opening post is hidden or deleted. Subtracting only when that root is in the aggregate moves hot/top order.
- An empty delivery-handler map makes `parkUnsupported()` select every aged pending row and mark it dead. Returning early would leave those rows pending.
- The outbox relay runs one transaction for the whole claimed page. A consumer exception rolls the page back. A savepoint per event would commit the siblings.
- `ColumnShape` treats PostgreSQL timestamp precision null and 6 as the same type. Dropping that would change a doctor refusal on a host that sets `defaultTimePrecision` to 6. Shipped columns use precision 0.
- `dependsOn` skips a non-array return. Flagging it would fail `SchemaTesting`, which returns `$this->definition['depends_on']`.
- The SQLite branch of `TestDatabaseGuard` does not set `foreign_key_constraints`. Turning it on matches the server lanes and would fail a SQLite fixture that inserts an orphan. That needs one SQLite run first.
- A missing `ffprobe` is a doctor warning, and a missing binary rejects every voice upload. `ffmpeg` is the best-effort warning. Raising `ffprobe` to an error changes the doctor payload.
- A container duration that is not a finite number in `0..PHP_INT_MAX` is stored as a fabricated `duration_ms` (`(int) INF` is 0). Rejecting it changes which uploads succeed. The waveform path also `unpack`s the whole PCM buffer; a long decode can exhaust memory after duration already succeeded. Both stay here until a voice suite run covers them.
- `DeliverWebhook::body()` sits outside the failure fence. A projection error leaves the row leased, and retry claims it again. Suppressing it needs a new `SuppressionReason`, and that enum is copied into `tests/Fixtures/Plugins/compiled-graph.json` as telemetry labels.
- Attachment send accepts an unknown `type` and a numeric-string `size_bytes`, then `MediaKind::from` or `is_int` throws. Turning those into validation failures changes HTTP 500 to 422.
- The upload form `max` uses only the default size. A higher per-type or space cap is rejected with 422 before the service, which would have returned 201 or 413. Raising the form ceiling changes that status.
- `WebhookFanout` SQLSTATE `23000`, attachment token spelling, and `PollTallyRebuilder` are already in the correctness notes above. The write-ownership scanner still does not see `from`/`join` table names or `Connection::query()`. Closing those holes does not flag today's package code, and it was not changed in this pass.

## Delete for self still removes the row

`DeleteScope` says `self` hides the message only for the actor and `everyone` removes it for the channel. `EloquentMessageRepository::transitionMessageDelete` ignores the scope. It always nulls `body` and `content`, sets `deleted_at`, and bumps `revision`. The scope is only copied onto the outbox payload and `MessageDeleted`. A member who holds `DeleteOwnMessage` can pass `scope=everyone` and the row is removed for every member either way, because both scopes take the same write. A per-actor hide would be a new stored row and would change what other members see. Not done.

## Presence seed and Redis publish prefix

Opening a channel does not read who is already online. The client mirrors `presence.changed`, and the server emits that only on a transition, so a room that is already online stays empty until the next heartbeat. Seeding from `GET /channels/{id}/online` adds a request to the open path. Not done.

`RedisBroadcastDriver` publishes through phpredis, which applies `OPT_PREFIX`. Laravel's broadcaster publishes with Lua so the prefix is not applied. A gateway subscribed to the unprefixed Echo name misses the frame; a gateway whose prefix matches `REDIS_PREFIX` receives it. Dropping the prefix moves the channel. Not done.

## Forum search page and taxonomy cycles

`ForumSearchReadRepository::projectCurrent` blanks a hit that fails the second visibility check and leaves the row on the page. `cursorPaginate` and the relevance cap have already taken their limit, so dropping those rows does not pull the next match forward. A visible hit just outside a cap filled by blanked rows never appears. Removing the rows changes the page. Not done.

`ForumTaxonomyGraph::assertParent` reads `parent_id` without a lock. Two updates can both pass and commit a cycle on MySQL and SQLite. PostgreSQL already rejects that cycle in `CycleGuard` with an advisory lock. A PHP lock in front of that trigger was not run on PostgreSQL and can deadlock with it. Not done.

A topic slug race retries with a random suffix. A create that can see the committed row still receives `base`, `base-2`, `base-3`, which `ForumTopicCrudTest` pins.

## Third pass, left unchanged

These were confirmed in the latest read. Each one changes a stored locator, a doctor result, a successful edit, or a page that already returns 200.

- A bigint attachment object key ends in the row id (`AttachmentService` builds `$prefix.'/'.$token` from `getKey()`). On a public disk that name is enumerable. A random segment would change the stored URL of a new upload. Uuid and ulid keys stay unguessable. Not done.
- `displayName()` stores the client filename with no cap. The column is `VARCHAR(255)`. MySQL and PostgreSQL abort a longer name. SQLite stores it and returns 201. Rejecting it changes that SQLite upload.
- `attachments` on send has no `max`. A cap turns a large send that succeeds today into 422.
- A body-only message edit still replaces a document that has a mention, link, or extension. Sending the edited `content` would change what a successful edit stores.
- Recovery still writes `nodes: []` and `viewer_state: null`. Restoring extension state on that path adds work to a successful snapshot and changes what the row renders.
- `useReactions` still starts from an empty local set. Seeding it from the snapshot changes the first click on an emoji the server already stored.
- PostgreSQL booleans read as `"f"` under emulated prepares are `(bool) "f"`, which is true. Accepting only `t` and `1` changes a pooled doctor's clean result. Not done.
- Forum unread still subtracts a frozen visible ordinal from the live visible count. Hiding a post at or before the watermark drops later posts out of the unread number. Counting after a stored message id changes that number.

## Unread total includes a deleted channel

`EloquentChannelRepository::totalUnreadForUser` sums every membership with `left_at` null. It does not join `channels` and does not skip `deleted_at`. Messages in a soft-deleted channel still add to the badge. The per-channel `unreadCount` is only called with a channel `find()` already returned, so that path does not see the tombstone. Excluding deleted channels from the total changes a number the client already displays. Not done.
