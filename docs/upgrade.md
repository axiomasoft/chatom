---
title: Upgrading
description: Upgrading to chatom 1.0 from 0.5, and the upgrade policy within 1.x.
---

# Upgrading

## Optimistic client retries

Optimistic retries retain the complete original input and query space, including rich content, replies,
silent delivery and extra data. An earlier request may already have committed, so retrying its client key
must preserve the same input.

Locally persisted optimistic rows created without exact request metadata remain available for display,
but `retryOptimistic` returns `undefined` for them. Offer an explicit new send with a new client key
instead of rebuilding the old request from its displayed message. A delayed recovery or history response
also stops updating the store after disconnect or an authoritative channel clear.

## Typed HTTP contributions

The executable API route contract lives in `TypedHttpContributionTest` and `HttpContributionNegativeTest`:
typed declarations preserve default names/URIs/actions/middleware, reject collision/closure/context-removal fixtures
and restore the route collection on failure. The OpenAPI contract describes the default enabled core routes;
headless/disabled groups are deployment profiles, not a second set of renamed endpoints.

Use the additive `PluginRegistrar::routeGroup(new Chatom\Http\RouteContribution('acme.badge.api', $packageRoot.'/routes/api.php'))`. The compiler assigns ownership from the manifest. Group IDs start with the owner's plugin ID plus a dot. Supply an absolute real file inside the package root (the parent of its `resourceRoot`); traversal and symlink escapes fail. Optional `uriPrefix`, `namePrefix` and `middleware` extend the existing host API group. `requiresEndpointGroups` declares required installed HTTP adapters; `Chatom\Http\EndpointGroups::CORE_API` is the stable core identity. Owner config settings may implement the new optional `RouteDependencyProfile` contract to explicitly select custom HTTP. No existing Implement signature changes.

Forum and Attachments migrate to `chatom.forum.api` and `chatom.attachments.api`. Existing default URI, names, actions and middleware remain unchanged. Legacy `routes(string)` retains its signature, grouping and existing absolute-file behavior, including hosts without a `resourceRoot`; it does **not** prove filesystem ownership. Prefer typed groups for new declarations. This change schedules no legacy removal or deprecation deadline beyond the existing SemVer policy.

`chatom.route.enabled=false` remains the global master off for core, optional core endpoints and every plugin route. `core_enabled=false` disables only the built-in HTTP adapters, keeping headless operations and feature routes. `disabled_groups=['chatom.forum.api']` disables only that feature's HTTP, retaining its operations and physical data. Entries must name installed declared typed groups; known groups of disabled plugins are legal no-ops. Remove stale entries when uninstalling a package; unknown IDs fail with `HTTP_UNKNOWN_DISABLED_GROUP`.

Forum defaults to `chatom-forum.http.profile=standard-ui`, which requires the core message/read/reaction adapters. `core_enabled=false` with standard UI fails `HTTP_ENDPOINT_DEPENDENCY`; feature routes are never silently removed to hide it. Explicitly select `headless` when the host supplies its own protected post/read adapters. These adapters must derive actor and space from server request context, write through owner operations/domain APIs, and read through viewer-aware public ports. Selecting a profile grants no resource permission.

Mandatory middleware is `chatom.route.middleware` in host order, followed by `chatom.user`, then contribution additions. Place the host tenant initializer/guard in that mandatory list. Core reads the established `TenantContext`; it never chooses a tenant from actor IDs or descriptor input. A tenant-required host must reject missing tenancy before actor lookup and clear host context after every request/job. Alias/group expansion, controller `WithoutMiddleware` attributes, exclusions and Laravel priority sorting cannot remove or reorder required context. Unsafe priority fails `HTTP_CONTEXT_ORDER`; core does not rewrite global priority. Resource authorization remains live, with writes reauthorized under lock.

Route caches predating group metadata are recognized by the historical `chatom.*` name plus `chatom.user` middleware, even after a mount prefix change. They refuse dispatch until rebuilt. If any adapter disable setting is effective, the whole unversioned Chatom surface returns 404 because its per-group ownership cannot be recovered reliably. Otherwise dispatch raises `HTTP_ROUTE_CACHE_STALE`; doctor reports that diagnostic in either case with cache rebuild and worker restart instructions. Host routes outside that historical signature remain available.

Both typed and legacy declaration files use a collecting route gate before merge: duplicate names or intersecting method/domain/URI registrations (including default versus explicit domains), closure actions and context removal fail. A failed file leaves the original route collection intact, without partial routes. Files may declare routes only, not change container/global middleware. Plugins are trusted PHP: atomic route collection merge is **not** a sandbox or rollback of arbitrary PHP side effects.

Route cache contains group generation metadata. Contribution files do not execute during cached boot. The internal dispatch guard runs before route middleware/controllers, checks current **effective compiled config**, returns 404 for disabled groups and refuses stale generations with `HTTP_ROUTE_CACHE_STALE`. Doctor reports this diagnostic with recovery instructions. Deploy by rebuilding Laravel config cache, running `chatom:optimize`, rebuilding `route:cache`, and restarting long-running workers as one release. A process retaining old Laravel config/definitions cannot see changed raw `.env` or config files: flags are build-time configuration, **not a live environment kill switch**. Rebuild definitions after code/descriptor/config changes; rebuild routes after any HTTP change.

The generated API/config manifests and graph fixtures add typed group descriptors, the installed declaration catalogue (including disabled plugins), file hashes and the Forum HTTP settings section/binding; first-party legacy route-file entries move to typed groups. These are the intended semantic snapshot changes. No operation/plugin/schema/event IDs or database schema change.

## Typed contribution identities

Use readonly definitions with the additive registrar methods `configDefinitions`, `schemaDefinition`, `commandDefinitions`, `spaceDefinition`, `rebuilderDefinition`, `healthCheckDefinition`, `prunerDefinition`, `purgeMemberDefinition`, `outboxConsumerDefinition` and `messageContributorDefinition`: `ConfigSectionDefinition`, `SchemaDefinition`, `CommandDefinition`, `SpaceDefinition`, `RebuilderDefinition`, `HealthCheckDefinition`, `PrunerDefinition`, `PurgeMemberDefinition`, `OutboxConsumerDefinition` and `MessageContributorDefinition`. Repair/health/outbox definitions live in their owning module's `Data` namespace; the others live in `Chatom\Plugins\Data`. The registrar supplies the owner. Runtime handlers may retain constructor dependencies; compilation never resolves them to discover an identity. Existing Implement interfaces receive no new required methods.

For example, use `outboxConsumerDefinition(new OutboxConsumerDefinition('host.example.audit', ExampleConsumer::class))`. A repeated claim fails with both owners and locations, including the same owner and identical values. Core health, projection and consumer identities are reserved. Message contributors declare their output fields and cannot overwrite core or another contributor's fields. Runtime registries also reject collisions and descriptor/handler disagreement. Forum uses `chatom.forum.flag-audit`; Poll and Counter retain their named stored-source slices and unchanged `DOC-STORED-001` Info findings.

The original class-string identity methods keep their signatures and remain callable as deprecated host-only compatibility, announced in 1.0. It has no compile-time logical-key proof: identity is checked when materialized. Prefer the corresponding typed definition method. Under the existing SemVer policy, removal cannot precede 2.0 and requires at least one released 1.x minor; this change schedules no removal and moves no deadline. `purgeMember()` retains its existing deprecated model-hook ABI. Legacy `routes(string)` retains its file behavior; typed HTTP group/route-tuple guarantees are a separate migration.

`model()` and `spaceEntity()` now claim the same final `chatom.models` namespace. Both registration orders fail on a duplicate key, even with the same owner or model. Table suffixes have a separate unique namespace. When scaffold and runtime models differ, use the additive fourth argument, for example `spaceEntity('attachment', 'Attachment', Attachment::class, defaultModel: DefaultAttachment::class)`. Explicit host `chatom.models` overrides still win.

A config definition's `key` identifies the section; optional `readKey` selects its existing config subtree. Webhooks storage therefore has identity `chatom-webhooks.storage` while reading the unchanged `chatom-webhooks` root. A space definition may identify its configurable ID through a compiled settings class/property; Forum still follows `chatom-forum.space`. Factories must agree with these declared sources when materialized.

Webhook worker facts move from the merged `DOC-WORKER` slice to `chatom.webhooks.worker`. Update scripts reading webhook-specific worker facts to use that slice; core facts remain under `DOC-WORKER`. No finding codes, severities, tables, operation IDs, stage IDs or event families change.

Health checks that can run without the space database may implement the optional `Chatom\Diagnostics\Contracts\ConnectionIndependentHealthCheck` marker, which extends the unchanged `HealthCheck` interface. Doctor runs these checks after `DOC-CONNECT-001`; other plugin checks receive `status=skipped_connection_failed`. Webhook worker configuration diagnostics opt in and retain their timeout and lease facts when the connection is unavailable.

Compiled graphs include canonical declarative inputs and identity metadata. Cache decode checks every family against these inputs and retains the existing pipeline checks for capabilities, anchors, cycles, owner authorization, unconditional Persist and effect phases. Rebuild definitions caches with `php artisan chatom:optimize` when deploying this change.

## Required effects

Configured broadcast, new-message push, durable agents, external search and enabled audit record a local durable intent before commit. `AfterCommit` and `SpaceTransactions::afterCommit()` only wake work that is already stored. A reason string on an after-commit stage is not recovery. The checked catalogue is `tests/Fixtures/Architecture/effects.json`.

Webhooks keep `webhook_deliveries` as their only ledger. Core handlers do not stage a second webhook row. Presence, typing, telemetry and host domain listeners are best effort and may be lost; their catalogue rows say so. Push membership cutoff, parent/child continuation, the rollout fence and notification-preference timing are in [Durable offline push](#durable-offline-push). Per-family SQL bounds are in `tests/Fixtures/Architecture/effect-budgets.json`: a send with the optional integrations disabled adds no delivery SQL; one configured channel broadcast adds at most one bulk delivery write and one identity-conflict read, however many subscribers it has.

## Durable offline push

Keep the existing scheduling command; there is no separate badge or push worker:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('chatom:relay --central')->everyMinute()->withoutOverlapping();
```

For a tenant host, initialize the tenant before invoking
`php artisan chatom:relay --expect-tenant=<tenant-id>` for each tenant instead of `--central`.
Both flags validate the already established context; they do not choose or initialize a tenant.
Rebuild definitions with `php artisan chatom:optimize`, rebuild config caches and restart serving
processes at the cutover below. Keep polling committed durable rows even during a temporary legacy interval.

`chatom.push.delivery_mode` defaults to `durable` (`CHATOM_PUSH_DELIVERY_MODE`).
The only other value, `legacy_after_commit`, is migration-only best effort and
cannot qualify configured push. The transport still comes from `chatom.drivers.push`
or the space override; `null` stays disabled. An invalid mode or required driver
fails explicitly. Durable mode never detects missing schema and falls back to legacy.

For a NEW accepted, published, non-silent `message.send`, Record commits one
body-free `core.push.fanout` row after `core.record-outbox`, in the same transaction
as the message/event. Both stages are terminal; contributed Record work precedes
the pair.
Other operations close Record with `core.record-outbox` alone. Move host Record
contributions anchored after that closer to `before(CoreStages::RECORD_OUTBOX)`;
compilation rejects contributions between or after the send pair.
The optional wake is recovered by the already required tenant-aware
periodic `chatom:relay` poll. Replay/no-op, withheld messages, silent sends,
edits/deletes/restores and presence/typing do not create push obligations. There is
no historical private-message replay. Already committed durable work remains owed
if NEW operations temporarily use migration mode.

The append-only core step `2026_10_24_000020_add_notification_join_position`
adds a non-null unsigned bigint member watermark defaulting to zero. Initial
seats and actual rejoins capture the current `channels.next_message_position`
under the same channel lock used by sends. A message at position p qualifies only
a seat with watermark < p. Timestamp precision, role revision and host clock do
not establish this order. Active no-op adds, role/preference changes and posting
mute preserve the watermark. Counter repair must never decrease the channel
position counter; deleting messages does not reset it. Inactive migrated rows
receive a new watermark when rejoined.
Two incarnations may share a watermark when no message occurred between them;
there is no intervening event with different eligibility. This boundary does not
reconstruct complete membership history.

Fanout selects up to 101 raw cutoff rows by native primary key, processes at most
100, and commits children and cursor atomically. It advances even when all rows
are inactive, preference-off or the sender; only raw cohort exhaustion finishes
it. Successful pages reset that parent's failure budget, so more than twelve
pages do not exhaust maxAttempts=12. Failures since the last committed page remain
bounded; audited redrive resumes the same parent/cursor. No second delivery ledger,
recipient roster snapshot or membership history is introduced.
Future joins/rejoins record a watermark >= p and cannot enter the old cohort,
including UUID keys inserted below its cursor. The cutoff cohort is finite and
can only shrink; preference/presence fluctuations do not change raw traversal.

Active membership and `notifications=true` are checked during expansion and again
at dispatch. Turning notifications on after a skipped page does not create a
retroactive notification. Each dispatch checks the captured seat incarnation,
current message visibility/authorization and current offline presence. A failed
presence lookup retries. Posting mute is not a notification opt-out. Visibility
and presence are conditions at authorization for dispatch; an in-flight external
call cannot be retracted by a later revocation. Preview comes from the current
authorized message, never from a stored body snapshot.

`PushDriver::send(ActorRef, PushNotificationData)` and `sendBulk(array,
PushNotificationData)` retain their exact signatures. Durable delivery calls
`send` for one recipient, or optional
`IdempotentPushDriver::sendIdempotent(ActorRef, PushNotificationData, string)`.
`PushNotificationData(title, body, data=[])` is unchanged: `channel_id`,
`message_id`, `event_id` and `delivery_id` are keys inside `data`. A legacy provider
may repeat an external push after acceptance but before acknowledgement; durable
means at-least-once, not exactly-once. An idempotent provider must retain keys for
at least the delivery redrive horizon (currently thirty days).

The selected driver key and `chatom.push.destination_revisions[driverKey]`
(default revision `1`) are captured with the mode once per operation. Change the
revision whenever semantic destination configuration changes; keep credentials
out of it. Rotate credentials through the driver's authorized secret store without
changing destination identity. A changed/disabled destination parks the existing
row as dead with `PUSH_DESTINATION_CHANGED`; restore the pinned destination and
explicitly redrive. Operational config and delivery mode are not compatibility
fingerprints. Neither configuration reloads nor a host-owned outer transaction
can make one operation both stage durable work and execute the legacy bulk path.

The rollout fence is an operator protocol, with these ordered steps:

1. Before rolling any new binary, set shared `CHATOM_PUSH_DELIVERY_MODE=legacy_after_commit`
   and rebuild config caches. Old binaries ignore the new key; new binaries use
   the existing bulk path. Record this interval as nonconformant legacy behavior.
2. Apply the delivery-ledger step `2026_10_24_000001_create_outbox_deliveries`
   (including progress/cancellation fields) and member-watermark step `000020`
   before starting new membership writers. Deploy watermark-aware code in legacy mode.
3. Drain/stop every pre-upgrade web, queue, scheduled, CLI and long-running writer
   and its open transactions. Verify inventory contains only the new artifact SHA.
4. Set durable, rebuild config/definitions caches, restart long-running processes
   and drain remaining NEW-code requests that captured legacy mode. The guarantee
   begins per operation that captured durable; no wall-clock boundary includes a
   still-running legacy request.
5. Once all serving processes report the new SHA and durable mode, run
   `chatom:doctor --require-durable-push --json` and an acceptance probe with a
   configured non-null test transport. Record the cutover receipt: artifact SHA,
   modes, schema IDs, strict doctor JSON, probe event/delivery IDs, inventory and
   old-writer graceful-drain receipt. Null-driver and legacy-only passes do not qualify.

Doctor reports `DOC-PUSH-LEGACY` as an ordinary warning and as an Error/exit 1
with the strict option. Missing durable prerequisites are `DOC-PUSH-NOT-READY`,
Error/exit 1. Ready configured push reports `configured_durable_ready=true`;
null reports `push_disabled` without a transport obligation. These are checks of
the current process. `writer_fleet_verified=false` explicitly requires external
inventory/drain evidence; database inspection does not discover old workers.
Core collects no fleet inventory and starts no coordination service.

New installations use durable after the normal schema install. Rolling back to a
binary without watermark writes requires stopping new durable sends, draining
new operations, and retaining compatible durable relay code for committed rows;
it is not a transparent mixed-binary rollback.
Membership writers must remain watermark-aware while those rows are owed. If the
old artifact cannot do that, freeze membership writes until the debts drain or are
explicitly cancelled; stopping only new durable sends does not protect old intents
from new default-zero seats.

The repository's `PushActivationModeTest` controls actual PHP writer processes
through a host RPC fixture (the host owns SQLite :memory: or the disposable server
connection). It proves graceful drain and rejects premature activation in that
fixture, and writes `var/quality/p3-9/qualification-<engine>.json`. This is controlled
qualification evidence, not a production fleet receipt. Real server send/join
transactions and locks are checked separately with competing connections;
SQLite verifies serial-writer lock-error recovery without claiming row locks.

Destination identities use byte-length framing, then lowercase SHA256: pack a
network-order uint32 field count, followed by each uint32 byte length and exact
field bytes. Parent fields are `[chatom.push.fanout, 1, channelId, driverKey]`;
recipient fields are `[chatom.push.recipient, 1, driverKey, actor.type, actor.id,
canonicalDecimalJoinPosition]`. No trimming, Unicode normalization, implicit
delimiters or actor-ID numeric coercion occurs. Domain/version framing prevents
preimage reuse; cryptographic collision resistance is the remaining hash assumption.

## Durable agents

Durability is an explicit opt-in. Existing `AgentHandler::key/handle` and
`AgentReply` signatures stay callable for host compatibility; both are deprecated
in 1.0. Their queued after-commit execution remains best effort. `ShouldBeUnique`
and its cache TTL only reduce concurrent work. Under the existing SemVer policy,
removal requires at least one released 1.x minor and cannot precede 2.0; this
change sets no removal date. Legacy handlers are never silently treated as durable.

Implement `DurableAgentHandler::handle(AgentInvocation $invocation, DurableAgentReply $reply): void`
and opt in through the existing registrar:

```php
$registrar->agent(new \Chatom\Agents\Data\AgentDefinition(
    actorType: 'assistant',
    handler: App\Agents\AnswerHandler::class,
    trigger: \Chatom\Agents\Triggers\MentionTrigger::class,
    durable: true,
    handlerKey: 'answer',
    version: 1,
    supportedVersions: [1],
));
```

The agent actor's `handlerKey()` must match the descriptor. A legacy-only handler
in durable mode fails compilation with `DURABLE_AGENT_HANDLER_REQUIRED`, before
domain writes. The accepted message transaction captures only the selected
recipient, stable handler key, invocation version, tenant/space/channel and a
minimal message snapshot. No model, credentials or container is serialized.
The existing tenant/space/message/agent/handler invocation hash is unchanged;
the ledger destination prefixes it with the actor type for version-aware claims.
Handler versions describe payload semantics, not class names or builds.

After updating, run `chatom:schema:sync`, migrate and rebuild optimized definitions.
Two append-only core steps follow delivery ledger `000001`:
`2026_10_24_000010_create_agent_reply_slots` and
`2026_10_24_000011_create_agent_reply_changes`. Reserved member watermark `000020`
stays later. Deploy periodic tenant-aware `chatom:relay` polling as described
below: recovery does not depend on a queue wake. Existing legacy queue jobs and
historical messages are not automatically replayed as durable invocations.

Reply with explicit semantic keys, using `MessageDocument` content:

```php
$draft = $reply->draft('draft', $initialDocument);
$reply->revise('draft', 'checkpoint:1', $firstCheckpointDocument);
$reply->revise('draft', 'checkpoint:2', $nextCheckpointDocument);
$answer = $reply->send('answer', $finalDocument);
$completed = $reply->completed('answer'); // ?MessageId; no body is returned
```

Keys are 1–128 ASCII bytes: an alphanumeric first character followed by
alphanumerics, `.`, `_`, `:`, or `-`. Use semantic slots/checkpoints stable across
retries, not call numbers or raw nondeterministic stream chunks. Each successful
slot/change transaction stores its first chosen document and outcome with the
message operation and receipt. Repeating a committed key with different LLM text
returns its stored message ID and does not resend or overwrite it. The general
message receipt fingerprint guard remains strict. A rolled-back attempt chooses
again on retry. A new draft checkpoint compares the last agent-authored revision;
a manual/third-party change fails `AGENT_REPLY_EDIT_CONFLICT`, leaving the invocation
dead for operator review. Replayed committed checkpoints do not undo manual edits.

For rolling upgrades, deploy workers supporting `[1, 2]` before producing v2.
Compatible replacement classes resume v1 using its captured version and existing
slot/change keys, even when their current producer version is 2. Unsupported rows
remain unclaimed without consuming attempts, including when another actor type
supports that version. The existing sweeper/doctor diagnose and park unsupported
work after the compatibility grace. Restore compatible support and explicitly
redrive the same row; changing versions does not rename old slots or outcomes.

Execution and every new reply check current tenant, agent identity, membership
and trigger visibility. Revocation cancels unsafe work with a durable reason.
Completed reply IDs remain reusable internally after the reply is hidden/deleted
or its send receipt is pruned; its content is never republished by replay.
Keep both journals for at least the delivery redrive horizon (default 30 days)
and while invocations remain pending, leased, dead or otherwise redrivable.
They contain protected trigger/generated message content: apply message content
retention/access controls to ledger/journals, with no content telemetry. Do not
prune outcomes while an invocation can be redriven; the existing operator horizon
rejects expired redrives. No automatic journal pruning is introduced.

External invocation remains at-least-once. Use `$invocation->idempotencyKey`, plus
a stable semantic subkey for distinct external effects, at a receiver that
atomically deduplicates and retains outcomes through the redrive horizon. A lost
response may repeat an LLM/API call. Core guarantees atomic local reply outcomes;
arbitrary handler side effects require the receiver contract. Core agent delivery
uses the existing 60-second execution timeout within a 120-second lease, with no
unbounded renewal. Expired/stale workers cannot start or commit new journal work.

## Durable audit

`chatom.audit.enabled` defaults to `true`, preserving first-party audit coverage. Set it to `false` to create no new audit obligations. `chatom.audit.destination` defaults to `core.database`: the configured `chatom.operations.audit_recorder` must also implement the new `IdempotentAuditSink`. Required legacy-only configurations fail with `IDEMPOTENT_AUDIT_SINK_REQUIRED` before domain writes. Register another explicit destination with `PluginRegistrar::auditSink(new AuditSinkDefinition('host.audit', HostSink::class, 1))` and select that ID. Adapters resolve at delivery, not compilation. Changing a destination never silently reroutes captured work; restore the captured destination and explicitly redrive parked rows.

`Audits::record` and `AuditRecorder::record/recorded` retain their synchronous signatures and custom/fake behavior, including nullable legacy IDs. Their host-only required-effect usage is deprecated in 1.0 in favor of `AuditIntents`/`IdempotentAuditSink`. Under the existing SemVer policy, removal can occur no earlier than 2.0 after at least one released 1.x minor; this change schedules no removal and moves no existing deadline. They remain host compatibility conveniences without the required delivery guarantee. To keep a legacy-only host recorder, disable required audit or select a separate explicit idempotent destination. Required first-party producers use `AuditIntents::record(AuditIntent): AuditId`; the return value promises durable local intent, not advancement of a remote recorder's `recorded()` result.

Core role/remove/delete, Forum moderation, repair, endpoint lifecycle and DLQ mutations capture audit inside the owning transaction. Repair apply records each local item with its checkpoint, so earlier committed items retain audit when a later item fails. Repair dry-run/refusal use short local audit transactions; scan remains write-free. Endpoint mutations and the existing default-webhook-ledger redrive entry point do not claim cross-DB atomicity. The known built-in database sink inserts synchronously only on the exact source connection; otherwise the local `core.audit` delivery retries after commit. Lost wakes recover through periodic tenant-aware `chatom:relay`.

Non-operation producers allocate ID/time once per invocation before transaction retries. Explicit command replay derives an ID from its receipt/command key and action ordinal; operation Record uses stable run identity (these audited operations have no receipt key) and action ordinal. `AuditId::derive` uses fixed UUIDv5 namespace `4f24e6e8-fb38-5d40-bbd7-4d35ada6340c`, framing each component as byte-length plus colon plus value: tenant (`central` or `tenant:<key>`), originating space, source event/receipt ID, consumer/action key. Forum uses source event ID plus `chatom.forum.flag-audit`. Delivery never regenerates IDs. Destinations atomically enforce unique ID, return AlreadyPresent only for equal canonical sanitized content, and throw `AuditContentConflict` for a mismatch. PostgreSQL duplicates require conflict-safe SQL/savepoints; catching a plain failed INSERT is insufficient. The built-in adapter compares stored content. Exceptions retry; conflicts retain dead intent for operator recovery.

Forum flags use `outboxConsumer(ForumFlagAuditConsumer::class)` and existing `key()`. The additive `RestrictedOutboxConsumer` declares exact families for local transactional participation, grants no external audience and introduces no consumer descriptor. Fresh/reopened/resolved facts map to `AuditAction::Moderate`; open refresh/no-op adds no audit. Target contains only flag/topic/message IDs, status and optional reopened. Actor, tenant and originating space come from authenticated staging metadata; missing actor fails staging. Historical audit is authorized by the configured system sink and survives later role revocation.

The [audit payload schema](../packages/core/resources/contracts/audit-intent.json) lists protected actor/target/provenance/tenant fields, target allowlist, access and retention. Ledger payload access belongs to tenant-scoped relay, configured system sinks and explicitly authorized operators. No reason, private note, body, viewer projection, credentials or live moderator list is copied from transient events. Keep destination deduplication for at least the configured redrive horizon (default 30 days) and while any redrivable intent remains. Keep local nonterminal/dead work until explicit recovery, cancellation or audited expiry. Historical retention and destination access remain host policy. Delivery is at-least-once with deterministic deduplication; remote insertion is eventual.

## Pure value factories

`AuditRecord::forActor` and `AgentTrigger::withInvocation` remain callable and keep their parameter lists. Both are deprecated host-only adapters in 1.0: each reads the container (the actor directory, or the current tenant) and then builds a pure value. Under the existing SemVer policy, removal can occur no earlier than 2.0 after at least one released 1.x minor; this change schedules no removal and moves no existing deadline.

First-party code does not call them. Inject `AuditRecordFactory` when a host actor must become an `ActorRef`, and `AgentInvocationFactory` when a trigger needs its invocation digest. Those factories read the directory or the tenant and pass finished values into the value constructors. `AgentTrigger` gains an optional trailing `string $invocationKey = ''`. Omitting it preserves the previous constructor call. An empty key still means the invocation is not bound. The key is an immutable string, not an `ArrayObject`.

`AuditId::generate()` keeps `generate(): self` and is deprecated host-only in 1.0. It reads the clock and the global UUID callback (`Str::uuid7()`). Inject `AuditIdFactory` and pass `new AuditId($uuid)` or `AuditId::derive()` when the id is already known; those paths do not call the callback. Under the existing SemVer policy, removal can occur no earlier than 2.0 after at least one released 1.x minor; this change schedules no removal and moves no existing deadline. Channel refusal audits, repair, webhook endpoint lifecycle, and DLQ redrive mint through the factory. A fixed UUID string passed to `new AuditId` is unchanged.

Scanned value payloads typed as bare `array`, `mixed`, or `array<string, mixed>` are copied through `ImmutableJson` before they are stored. A nested `ArrayObject` is rejected at construction. `MessageDocument` and `EventEnvelope` already copied their JSON. `SendMessage` contribution groups must be readonly objects; JSON `extraData` is copied. This does not sandbox arbitrary reflection.

Queued `RunAgentHandler` jobs from an older binary stored that binding as an `ArrayObject` inside the serialized trigger. Drain those jobs before restarting workers. A job serialized by this version keeps the digest without asking the worker for the tenant.

This page covers the upgrade to `1.0` from `0.5.0`, the last pre-1.0 release, and from `1.0.0-rc.1`, the interim
build of the main branch that was never tagged. Releases before `0.5.0` were internal and are not covered. The full list of changes is in the [CHANGELOG](https://github.com/axiomasoft/chatom/blob/main/CHANGELOG.md).

## Within 1.x

### Host-only model compatibility announcements

The `1.0.0` core changelog is **Unreleased**. Its PHP `@deprecated 1.0` markers and the
following entries stage the announcement; they do not assert that a release has shipped.
Removal is **not scheduled**. The existing policy still requires a released 1.x minor
announcement and removal no earlier than `2.0.0`, with at least one minor separating them.
No deadline is moved by this documentation.

| Retained callable surface | Successor |
| --- | --- |
| `MessageLookup` | `MessageSnapshotReader` for trusted bounded state; `ViewerMessageReader` for viewer reads |
| `ChannelLookup` | `ChannelSnapshotReader` or `Channels` |
| `MessageVisibility` | `ViewerMessageReader` / `MessageListingScope` |
| `ViewerProjection` | `MessageViewerProjection` |
| `MessageContributor::hydrate` | Separate `MessageViewContributor::hydrate(SpaceId, array<MessageSnapshot>)` |
| `ResolvesChatomHttp::viewableChannelIds` | `ChannelListingScope` with an explicit `ChannelListingPolicy` |

No required Implement method changes. Keep the old host adapter callable while migrating
the host; feature packages use the separate immutable SPI. For a custom view policy, migrate
the listing predicate as shown in [the listing policy example](#transaction-handles-and-message-pipeline-facts);
missing SQL adapters fail closed with `CHANNEL_LISTING_POLICY_REQUIRED`.

A minor or patch release needs no code, config, schema or wire change. After every update of any chatom package:

```bash
php artisan chatom:schema:sync   # writes migration files for your non-default spaces, if any
php artisan migrate
php artisan chatom:optimize      # or php artisan optimize
```

A cache written by another package version is ignored and recompiled on every boot until you run
`chatom:optimize`. Packages start at `1.0.0` and then follow independent SemVer. Keep dependency constraints
compatible (`^1.0` for Composer, `^1.0.0` for npm peers); each package uses its own `<slug>/vX.Y.Z` monorepo tag. Deprecations follow the [deprecation policy](/reference/semver-policy#deprecation-policy).

## Durable delivery storage

### Durable Forum search

Forum database search now writes in `forum.project-search` during Project on the same
space connection as the post. A failed local upsert/delete rolls back the operation.
Search results keep Forum's current viewer checks and read repository; configuring a
core SearchDriver is unnecessary. The legacy query-only SearchDriver interface and
existing wire IDs are unchanged.

External indexing is a separate opt-in. Register a concrete sink in a plugin:

```php
$registrar->searchProjection(new \Chatom\Search\Data\SearchProjectionDefinition(
    destinationId: 'app.forum-search',
    handler: App\Search\ForumProjectionSink::class,
    schemaVersion: 1,
));
```

Select `chatom.search_projection.destination = app.forum-search` and
`chatom.search_projection.generation = 1`. The default destination is null.
Missing descriptors and reader-only handlers fail with `SEARCH_PROJECTION_SINK_REQUIRED`
before domain writes. The legacy read driver does not opt a host into writes. The new
SearchProjectionSink is an additive Implement SPI: existing host read fixtures need no
methods or migration. Its `apply(SearchProjectionMutation): ProjectionWriteResult`
returns Applied, AlreadyApplied or Superseded.

The sink must atomically fence retired **index generations**, compare document revisions
and retain a delete tombstone for at least the delivery redrive horizon (default 30 days).
Fence the generation even for documents absent from the new index. An equal
generation/document/revision with different `contentHash()` throws ProjectionContentConflict;
delivery idempotency keys are stable across retries and are excluded from the content hash.
A read followed by an unconditional write cannot satisfy this contract. Implement the CAS
in the destination's transaction/conditional-write API. No vendor engine adapter is shipped;
the independent-worker SQLite test sink is executable contract evidence.

Apply the append-only Forum schema step `2026_10_27_000416_create_search_projection_state`
using the schema sync/migrate sequence above, then rebuild definitions caches. Retain its
source sequence/tombstones; message revision alone does not order votes or accepted-answer
changes. Document identity includes tenant, originating space and message; source revision
is monotonic per document/destination. An internal body-free `search.projection.changed`
outbox fact backs each changed projection, with no new public event or transport family.
The immutable `core.search` v1 delivery contains only the selected body/channel/category,
accepted flag and shared score, or an empty delete. No moderation notes or viewer fields
are indexed. Existing documents are not replayed automatically: explicitly run bounded
PRJ-FORUM-SEARCH repair from authoritative rows for the desired scope after cutover.

Schedule tenant-aware `chatom:relay` polling. The sink is constructed and called outside
the producer transaction; lost wakes and acknowledgements recover through the same durable
delivery. Before dispatch the handler checks the current source revision/stream visibility,
channel policy and tenant again. Hidden, deleted or newly private sources cancel unsafe
old upserts; their current projection is a separately versioned, body-free tombstone.
Repair never republishes hidden/private bodies and an unchanged repeat stages no new debt.
Visibility changes after a destination request begins cannot recall that request; apply
the subsequent tombstone and retain current authorization on the application's read path.

Destination ID/schema remain pinned to the pending row. Removing or incompatibly changing
the descriptor parks that work with SEARCH_PROJECTION_DESTINATION_UNAVAILABLE; restore a
compatible descriptor and redrive the same delivery. A class-only compatible replacement
does not invalidate pending work. Increment generation for a new index incarnation, never
decrease or reuse it. A delayed old upsert cannot overwrite a newer tombstone or generation.
Do not truncate source watermarks during repair or clear a destination generation fence.

Send/vote persist `needs_rerank` synchronously and leave expensive work to
`chatom:forum:rerank`; schedule that command as well. A failed score transaction retains the
marker for another sweep. Hide/restore keep their existing atomic moderation rescoring;
delete retains its existing in-transaction privacy rescore savepoint, whose failure leaves
the dirty marker and committed deletion for recovery.
The old `forum.rescore-deleted` contribution ID is retained as a no-op.

### Durable persistent broadcasts

Configured persistent changes now capture a version-1 `core.broadcast` delivery in the same
space transaction as their outbox fact. Message create/edit/delete/hide/restore, channel
create/update/archive, membership add/remove/role, reactions, pins and extension updates
participate. Null transport, silent new messages, withheld full-message snapshots, receipt
replays and no-op transitions create no broadcast obligation. Presence and typing remain
best effort, recovered through their TTL and current reads.

The existing broadcast stage IDs now provide a bounded, optional relay wakeup. Schedule
tenant-aware `chatom:relay` polling as described below; losing a callback or restarting a
worker does not lose captured work. Delivery is at least once. An acknowledgement lost
after transport can repeat the identical wire envelope: clients must deduplicate its
unchanged event ID and reconcile resource revisions/positions through the existing read API.
The selected driver name, originating space and immutable envelope are pinned; changing
the configured driver parks the old debt with `BROADCAST_DESTINATION_CHANGED` instead of
redirecting it. Restore that destination and redrive the same row explicitly.

The transaction's private `__broadcast` snapshot is the cutover watermark, rather than a
wall-clock guess. Only operations recorded by the new producer receive this guarantee.
Historical open/settled/fanned hints without a snapshot are never reconstructed or replayed,
including old private content. Quiesce writers for the cutover, apply the existing delivery
schema, deploy compatible producers and workers, rebuild definitions caches, and resume
writes only after every active worker supports `core.broadcast` version 1. No new schema
step or Implement method is introduced by this change.

Wire types, event IDs, message content/partial-budget behavior and viewer extension payloads
are retained; JSON object key order is canonicalized by durable storage. The selected
contract deliberately narrows read notifications: `read.mark` sends the existing
`chatom.viewer.read` payload only to the reader, with the same viewer event ID, and emits no
shared `chatom.message.read` roster broadcast. Repeated watermarks create no new delivery.
Self-only deletion likewise uses the actor channel. Viewer state and internal delivery
snapshots never enter shared webhook data.

Before each attempt, core rechecks the current channel policy, message stream visibility,
feature availability and the active membership/view permission of an actor recipient.
A changed channel type/settings/grant policy cancels the captured snapshot conservatively;
hidden/deleted full-message and extension/reaction/pin snapshots are cancelled with
`BROADCAST_VISIBILITY_NARROWED`. Metadata-only hide/delete facts retain their own IDs and
never reuse an older creation ID as a tombstone. Existing private channel transport adapters
continue to own authorization of channel subscribers, including revocation of stale
subscriptions; host authorization must apply the current audience at transport time.
Forum's separate versioned public facts require explicit authorized `EventSubscription`
registration; private/moderation families never inherit generic channel broadcasting.

Custom `BroadcastDriver` implementations keep their existing signatures. Persistent
`toChannel`/`toUser` calls must return after transport acceptance and propagate failure so
the ledger can retry. The built-in Echo adapter now uses synchronous broadcast dispatch for
those calls even with an asynchronous Laravel queue; `toPresence` retains its old best-effort
queue behavior. The existing host/private-channel authorization setup remains required.

### Extensible integration facts and Forum v1

New package producers register an EventFamily with explicit wireType, an owner-prefixed
family/wire/schema key, schema version and EventRecipientPolicy. The JSON Schema is a
closed object under the owner's resources/contracts/events; it is compiled with definitions
and validated before recording. Core now requires opis/json-schema at runtime.
The optional metadataTombstone family flag identifies metadata-only withdrawals that remain
safe after content becomes invisible; every withdrawal still has its own event identity.
Use IntegrationEvents::record from the owning Record stage with an immutable IntegrationEvent.
The active space transaction, tenant, schema, privacy, revision and unique per-operation
occurrence key are enforced; audience and recipients are derived from the registered family.
The legacy OutboundEventSink Implement signature and OutboxEvent cases are unchanged.
New producers use the additive SPI without adding core enum cases or dispatching arbitrary
Forum facts through that legacy host compatibility path. No removal date changes.

Register an EventSubscription through PluginRegistrar::eventSubscription to opt into
durable consumption of exact families, with its matching Channel, Actor or Moderators
recipient policy and an IntegrationEventHandler. Handler construction and transport happen
outside the producer transaction. Each recipient is authorized immediately before its send;
handlers must use the stable per-recipient idempotency key because delivery is at least once.
Rows use the existing outbox_deliveries table and relay scheduler described below.

Forum's ten new types are listed in the
[package catalogue](https://github.com/axiomasoft/chatom/blob/main/packages/forum/resources/contracts/events/README.md).
For these families the full chatom.forum.* string is also the outbox/subscription key.
Version 1 has no .v1 suffix; a breaking v2 has .v2 and version 2 in its dataschema.
Existing core names keep their legacy prefix behavior. Shared facts omit actor, content,
moderation notes and viewer state; clients fetch the authoritative current view and reconcile
resource revisions where present. Events without revisions promise no aggregate ordering.
Flag/subscription/read facts retain EventAudience::Process and require explicit restricted
subscribers. Generic broadcast/webhook paths reject them. Subscription/read have no built-in
UI notification transport, and registering a subscriber does not replay historical facts.

Repeated accepted pointers, identical subscription levels, nonadvancing watermarks, receipt
replay and unchanged open flags produce no new Forum integration facts. Restoring a previously
pending post preserves Pending and emits no shared restore event. Restoring visible statuses
publishes their actual status. EventEnvelope keeps its wire shape and now copies JSON data;
hosts supply scalar/array JSON. Mutable PHP objects are rejected and array references
are detached during construction.

`chatom:relay` now drains generic deliveries as well as unfinished event intents; the existing command
and `--limit` remain. Each tick bounds event rows and delivery attempts independently by that limit,
rotates storage owners and alias audiences, and claims one delivery at a time in a short transaction.
Transport runs after commit. Leases fence bookkeeping with a random token on success, retry, dead,
cancellation, recovery and renewal. PostgreSQL/MySQL workers use `SKIP LOCKED` and retry claim deadlocks;
SQLite serializes writes. An empty batch does not imply an empty queue or FIFO ordering.

Schedule `chatom:relay --central` every minute in a non-tenant installation. For tenancy, the HOST
enumerates and initializes tenants with its own library, resets scoped definitions/connections as that
library requires, invokes `chatom:relay --expect-tenant=<TenantKey>`, and clears tenancy/scoped state in
`finally`, including failed callbacks. Core only verifies the initialized context before application
queries; it never discovers tenants or opens a tenant database from a delivery fingerprint. The two
options are mutually exclusive. Omitted mode remains compatible for a one-shot invocation in the current
context; it does not qualify a scheduler deployment. A host adapter follows this shape:

```php
foreach ($hostTenancy->tenantIdentities() as $tenant) {
    try {
        $hostTenancy->initialize($tenant); // Includes the host library's scoped/connection reset.
        Artisan::call('chatom:relay', ['--expect-tenant' => $tenant->key()]);
    } finally {
        $hostTenancy->end(); // Clears tenancy, scoped services and tenant DB connections.
    }
}
```

`DOC-RELAY` reports per-tenant/per-space polling coverage, oldest required work and unsupported payloads.
Use a persistent host cache for rotation and heartbeats; an array cache cannot prove polling across
processes. A central heartbeat cannot qualify a tenant. The worker requires PHP's `pcntl` alarm support;
configure transport socket deadlines within the descriptor's timeout, at least ten seconds below its
lease. Lease expiry and timeouts cannot retract an in-flight external effect. A crash after acceptance
and before acknowledgement may send again with the same stable key: receiver deduplication must retain
identities for at least the default thirty-day redrive horizon. Broadcast delivery remains at-least-once.

Retries use DB UTC seconds with exponential bounded backoff and jitter; successful pages of the reserved
internal `core.push.fanout` protocol reset only that parent's failure budget after a strict native-key
checkpoint advance. Ordinary retries retain attempts. Page children and checkpoint must commit together
under the current live lease. A crash after checkpoint commit preserves progress through lease recovery.
`continued()` without such progress is a retryable diagnostic, eventually dead. Push producer mode
controls new operations only; existing durable rows keep draining even in a legacy producer mode.

Workers claim only declared `supportedVersions`. During a rolling deployment, deploy readers supporting
`[1,2]` before producing v2. An old worker leaves v2 claimable without consuming attempts. After a one-hour
grace, a bounded sweeper records unsupported/removed-handler rows as dead if no compatible worker has
advertised support recently in the shared cache (at least five minutes, extended for longer leases);
doctor exposes them immediately. Keep that cache shared across active workers during a rolling deploy.
Restore compatible support and explicitly redrive the SAME row. Current class names and operational
policy do not invalidate captured payloads. Removing support requires draining all pending and redrivable
versions or an explicit retention/migration decision. No payload, content hash, destination or idempotency
identity is rewritten by redrive, and no replacement business event is emitted.

Operator cancellation conditionally checks status/version. A leased cancellation records a request while
retaining its token; dispatch rechecks it before transport. If sending may have started, settlement/recovery
records `cancel_requested_after_dispatch_possible`; it cannot claim that a network request was undone.
Internal operator actions retain actor/reason/time in a same-connection operational audit journal in the
existing outbox (`internal.delivery.operator`, already settled, never fanned out as a business event).
Redrive is limited to thirty days from initial creation, preserves progress and identity, and resets only
the explicit attempt budget. Required source events remain protected from pruning while referenced by
pending, leased or dead deliveries. Transport handlers must recheck current recipient authorization,
resource visibility and pinned destination policy on every attempt. Cancel obsolete private deliveries;
an actual hide/delete fact has its own event identity, never a rewritten old creation payload.

Apply the additive core step `2026_10_24_000001_create_outbox_deliveries` on every owning space connection
with the normal schema sync and migration commands above, then rebuild definitions caches. Existing core
component/step IDs, event identities, wire keys and the Webhooks ledger retain their identities. This step
creates nullable `progress`, `cancel_requested_at` and `cancel_reason` immediately. Later reserved core steps
`2026_10_24_000010_create_agent_reply_slots`, `000011_create_agent_reply_changes` and
`000020_add_notification_join_position` belong to their effect modules and are not registered until implemented.

Plugins declare `DeliveryDefinition(key, handler, version, supportedVersions, maxAttempts: 12,
leaseSeconds: 120, timeoutSeconds: 60)` through `PluginRegistrar::delivery()`. The compiler captures ownership;
keys start with the declaring plugin ID and cannot use the reserved `core.broadcast`, `core.agent`, `core.audit`,
`core.search`, `core.push` or `core.push.fanout` keys. Handler classes implement the new `DeliveryHandler` SPI
and are constructed only at delivery time. `supportedVersions` is a nonempty unique list containing the producer
version; the lease must exceed the timeout by at least ten seconds. No methods were added to an existing Implement SPI.

Inside the active owning-space transaction, call `DeliveryWriter::stage(SpaceId, DeliverySource, consumerKey,
destinationKey, payload)`. It never starts an independent transaction. `DeliverySource::event(eventId)` preserves
event provenance; `DeliverySource::audit(auditId)` needs no fabricated event. Payload is a JSON object containing
integer `version`, nonempty semantic `destination_revision` and `audience_policy` strings (at most 191 bytes each),
and the handler's required input. An example is
`['version' => 1, 'destination_revision' => 'endpoint-v1', 'audience_policy' => 'channel-private-v1', 'data' => ['message_id' => 'm1']]`.
Never put credentials, requests, models or service objects in it. Common credential keys are rejected recursively;
the producer must still sanitize its application data. Keep secret lookup in the runtime handler using the stable
destination ID/revision. Secret rotation does not change a destination's semantic identity.

The unique identity is `(source_kind, source_id, consumer_key, destination_key)`, independent of payload version.
Reusing an `OutboxWriter::stage()` event ID with another originating space, event, topic or canonical payload
now fails with `OUTBOX_INTENT_CONFLICT` before additional fanout; the stored event fact remains immutable.
Canonical JSON ignores object-key order and preserves list order and scalar values. A duplicate returns the original
`DeliveryId` only when its immutable content hash matches; altered payload, version, originating space, tenant,
destination revision or audience policy raises `DeliveryIntentConflict`. Operational handler policy and unrelated
configuration/definitions digests do not enter this hash or the semantic compatibility fingerprint. Pin destination
revision and audience policy at staging; never substitute a new destination when delivering an old row.
`DeliveryRecord::idempotencyKey` is `chatom.delivery:<deliveryId>` and survives retry/redrive. At-least-once delivery
requires destination deduplication where repeat business effects must be suppressed; it does not promise exactly once.

The nullable `progress` checkpoint is excluded from immutable payload/content hash. Its internal writer permits
only a live `core.push.fanout` lease, using status, current lease token, owning DB clock and cancellation checks.
The page owner must verify strict native-key advancement and commit children plus checkpoint together.
`DeliveryResult::continued(availableAt)` requires that advancing checkpoint to have committed under the current
lease; the settlement implementation must reject missing advancement with `DELIVERY_CONTINUATION_WITHOUT_PROGRESS`.
The relay enforces continuation settlement; the push effect module owns pagination. Ordinary retry budgets never reset.

`OutboxConsumer::key/consume` retain their signatures. Return `true` only after a durable destination row exists
on the event's connection, including an identical staged duplicate. A queue push or after-commit callback alone
does not qualify. The legacy realtime hint now returns `false`; its existing best-effort publication still runs.
Historical callback-only `fanned` rows do not prove delivery and cannot be used as a replay backlog. Record a
deployment cutover watermark when enabling each required producer; never automatically replay old private content.
This storage/SPI addition alone does not claim the later relay or required-effect families are implemented.

## Owner state and purge migration

First-party child-state nodes now register `NodeDefinition::stateStore()` and implement the existing additive
`NodeStateStore` and `ExtensionHandlerV2` contracts. Core supplies immutable message/state snapshots, the original
JSON action value and a live channel lock scope through its authorized dispatcher. Persist seeds a new row;
an edit preserves accumulated state and updates version/source metadata. Reconciliation receives the complete
retained set, including empty. Receipt replay calls `projectAction` with current locked owner state and never
repeats `handle`. Poll configuration comes from its message snapshot's node instance; page reads batch owner
state and sparse viewer overlays by message plus instance identity.
Mutation tally reads traverse ballots in locked 500-row chunks under the existing channel lock; their query count
grows with ballot batches, while page state reads remain bounded by owner/reference batches.

`ExtensionHandler`, `ProjectsActionState`, `NodeDefinition::stateModel` and `MessagePurgeMember` remain deprecated
external-host compatibility contracts under the existing SemVer removal policy. Their required signatures do
not change. Legacy child-state descriptors must belong to a compiled external owner and that owner's schema
component on the same space/connection. A core model binding or external-looking class name does not grant child
table access. First-party legacy descriptors are compile errors. New hosts should use owner stores and
`MessagePurgeParticipant`, registered with `purgeParticipant()`; every participant veto runs before cleanup and
cleanup receives `SpaceId`/`MessageSnapshot` in the core purge transaction.
Legacy graphs without compiled owner-class metadata fail closed; rebuild the configuration cache with
`php artisan chatom:optimize` after updating.

Attachment hydration and upload controllers use immutable ports. `StagedAttachment::forChannel()` accepts a
`ChannelId`; `forSend(Channel)` remains a deprecated host adapter. Existing model relation declarations remain
host-only. No storage locator, media validation, upload authorization, egress policy, route, production schema
or response-key migration is required. Image/Voice nodes remain External+Snapshot and gain no child-state tables.

Doctor reports owner counts separately: Poll uses `chatom.poll.stored-sources`, the Counter test fixture uses
`chatom.testkit.stored-sources`, and `DOC-STORED` covers validated legacy host tables only. Each may emit
`DOC-STORED-001` at Info severity with `legacy_source_types` and `status` facts. A missing schema reports
`skipped_schema_unavailable`; a failed connection reports `skipped_connection_failed`. These are not clean zero
counts. Checks never rewrite stored values; migrate a legacy source type explicitly to its valid morph alias.

## Forum owner ports and pagination

Hosts can resolve `Chatom\Forum\Contracts\ForumTopicReader`, `ForumFeedReader` and `ForumSearch` directly;
see `examples/forum/php/ForumBoard.php`. Their readonly criteria carry the configured Forum space and exact viewer
ActorRef. `bySlug` returns null for both missing and inaccessible topics; HTTP maps both to 404. Feed/search return
`Chatom\Support\Data\Page` with immutable views and no totals. Unknown category/tag slugs produce an empty page.
Port limits are strict 1..min(100, `PaginationLimits.maxLimit`), default 20; invalid criteria raise
`InvalidArgumentException`, which HTTP maps to its validation response. HTTP keeps its unknown-sort fallback and
configured pagination input validation, capped at 100 for these bounded reads. Actor authors remain type plus ID;
the legacy HTTP author-ID filter continues to mean a user actor. Viewer state is private to that viewer and must not
be placed in a shared cache. `ChannelSnapshotReader::findMany` supplies at most 100 titles in one batch and does not
authorize display; public Forum readers apply the owner authorization ports first.

Feature readers can inject `Chatom\Support\Contracts\ScopedCursorCodec` to reuse the existing HMAC envelope:
`encode(scope, seek)` and `decode(input, scope)`. The caller supplies the complete viewer/space/endpoint/filter scope
and validates the decoded endpoint seek format. Null or empty input starts pagination; invalid integrity, version,
size or scope keeps the existing HTTP cursor validation exception/response. The envelope authenticates readable
data and provides no encryption. Do not put secrets or skipped/hidden resource identities in scope or seek.

PostgreSQL `Relevance` is a bounded top-N, ordered by rank DESC, created_at DESC, message_id DESC. It respects the
requested limit and returns `nextCursor=null` even when more matches exist; a supplied correctly scoped cursor is
rejected with `invalid_cursor`. This preserves the selected bounded search behavior, rather than adding an unstable
computed-rank cursor. Increase the limit (up to the maximum) or use `Recent` for complete traversal. Non-PostgreSQL
`Relevance` falls back to recent ordering with continuation. Search returns current visible snippets/authors and
excludes stale index rows whose Forum topic no longer exists; indexing is not a content/authorization authority.

Forum runtime code now consumes core snapshot, listing, viewer and aggregate ports. Its configured per-space model
subclasses remain host bindings; they do not authorize feature-owned ORM queries. The remaining first-party migration
inventory belongs to the other packages and is not an exception for new Forum code. Legacy model-valued core ports
remain deprecated host compatibility under the existing deprecation policy; no removal deadline changes here.

Custom channel view policies need an equivalent `ChannelListingPolicy` for Forum feeds and searches. A custom
authorizer changing moderator visibility needs a `MessageListingPolicy`; missing adapters fail closed with
`CHANNEL_LISTING_POLICY_REQUIRED` or `MESSAGE_LISTING_POLICY_REQUIRED`. Detail access still uses the configured
policy. History is ordered by `created_at DESC, id DESC`; ordinary core history retains its position ordering.
Feed sorts retain rank-key/date columns with channel-ID tie-breaks, and search retains created-at/message-ID ordering.
Hidden/deleted rows are excluded in SQL before paging; moderators retain their configured withheld visibility.

New cursors bind the viewer ActorRef, space/storage fingerprint, endpoint, normalized filters and sort. Old signed
Forum envelopes that lack these bindings fail with `CURSOR_SCOPE_UPGRADE`: discard the cursor and restart the listing.
There is no silent cross-viewer reuse. HMAC authenticates integrity and scope; it does not encrypt the payload.
Base64-decoded scope/seek values are readable and contain the last visible row key and nonsecret scope/filter values,
never a skipped hidden-row key. Cursor bytes are deliberately different. Forum history uses the owner `Page` contract
for forward pagination (`next_cursor`); its existing envelope keys remain, with `prev_cursor` null.
Fixed data traverses deterministically. Concurrent inserts keep keyset behavior, while mutable rankings or membership
can move rows between pages; a query is not a frozen traversal snapshot and exposes no total count.

`chatom:forum:rerank --chunk=200` retains its CLI. Candidate discovery takes no locks, then each transaction locks
channels in canonical ID order, rechecks locked topic rows against captured current channel metadata, reads current
aggregates, and persists recomputed live rows. Explicitly dirty topics whose channels are soft-deleted are also
discovered: `MessageReadLocks::forMaintenanceTransaction()` locks those channel tombstones before topic rows.
`deletedChannels(scope, space)` returns only their IDs under the live transaction/frame, never deleted snapshots or
aggregate authority. Forum settles their dirty marks without changing stored scores, rank keys or score timestamps;
they do not count as rescored topics. Settlement commits with the chunk, and failure rolls it back. Missing channel
rows fail explicitly and retain dirty marks; no absent parent is treated as locked. Ordinary `forTransaction()` still
rejects deleted channels, and maintenance scopes cannot be acquired inside operations.
Larger chunks are split at the 500-channel scope bound. Two workers may
discover the same candidates and wait; this replaces SKIP LOCKED claiming and makes no FIFO/throughput promise.
A skipped clean recheck does not prove the queue empty; later dirty marks remain for the next sweep. Rank-key repair
still restores keys from stored scores, rather than rescoring. Operation rescoring uses `fromOperation` exclusively.
Delete rescoring is attempted in a savepoint under its existing channel lock; failure leaves the durable dirty mark
for the sweep while preserving deletion. Hide/restore scores and moderation rows remain in the status transaction.

## Transaction handles and message pipeline facts

`AuthorizedChannel` and the `NodeStateWrite` input for `NodeStateStore` are classified as Call SPI data, since
their declared fields include the host action and reference-policy SPI contracts. Their constructors and properties
are unchanged; this corrects the API classification and manifest without changing host Implement signatures.

Operation stages lock through `ChannelAccess::lock($context, $channelId)` in Lock, then
`MessageTransitionsV2::lock($context, $lockedChannel, $messageId)`. Core acquires channel, actor seat and message
in that order. Reauthorize calls `ChannelAccess::reauthorize` for the exact nullable action and Read/Write intent.
Null action still requires active membership and the configured view policy, while allowing muted read access.
Write intent rejects archived channels, including Forum hide/restore. `MessageAccess::requireVisible` checks Stream
or viewer visibility from that locked authority; snapshots alone never authorize a mutation.

Persist passes both `AuthorizedChannel` and `LockedMessage` plus `TransitionMessageStatus` to
`MessageTransitionsV2::transition`. This supports moderation hide and restore, checks the current revision and
status, and stages core intents in the operation transaction. Arbitrary attribute writes are not part of this port.
Core records these intents even when a plugin owns the operation. Owner rows and core changes roll back together.

Handles cannot be constructed, cloned or serialized through the public API. They expire on operation exit,
commit, rollback, loss of the connection, or rollback of their acquisition/authorization savepoint frame.
Nested operations receive separate authority. Retaining a handle across requests, retries or worker jobs fails.
Use `MessageReadLocks::fromOperation` with existing channel handles for current owner reads; `forTransaction`
is reserved for non-operation transactions and rejects calls during an operation. It locks at most 500 deduplicated
channels using separate statements in canonical string-ID order before subordinate reads. Scopes cannot be extended.

Project consumers of message.send use `PersistedMessage::message` (`MessageSnapshot`); AfterCommit consumers use
`CompletedMessage::message` (`MessageView`), captured after Project. Receipt replay restores both facts without
rerunning Project or AfterCommit. The exact-class write-once blackboard rule still applies. `SentMessage` and the
old model-returning `MessageTransitions` stay callable for deprecated host adapters; this change sets no new removal
version and adds no mandatory methods to existing Implement interfaces.

New `NodeStateStore` owners receive persistence/reconciliation only from the core document Project lifecycle.
`ExtensionHandlerV2::handle` receives the server actor, immutable current message/state, stable action ID and exact
validated JSON value. Committed action receipts call `readMany(CurrentLocked)` and `projectAction`, with no new
mutation or integration event. Constructible action DTOs do not grant authority. Existing host handlers remain on
the legacy path; production Poll migration is separate from this operation wiring.

## Read ports and host listing policies

Use `MessageSnapshotReader` and `ChannelSnapshotReader` for trusted, immutable state; a snapshot does **not**
authorize display. Use `ViewerMessageReader` for viewer history and pointer classification, and
`MessageViewerProjection` for sparse viewer state. History filters deleted/withheld rows before keyset pagination;
moderator eligibility comes from the configured authorizer. Its explicit order defaults to created-at descending,
while the existing `Messages::history` position order and ABI stay unchanged.

`GET {api-prefix}/channels` and `GET {api-prefix}/mentions` now apply the owner listing predicate before paging.
`Channels::query` uses the same channel-owner query and listing policy adapter.
A host that overrides `ChannelPolicy::view()` must implement
`Chatom\Authorization\Contracts\ChannelListingPolicy` on that policy, or bind an equivalent adapter in its container.
Without one these listings fail closed with the diagnostic `CHANNEL_LISTING_POLICY_REQUIRED`, before reading a broad
channel set. Detail routes still call the original view policy. The old `viewableChannelIds` helper remains callable
as deprecated host-only compatibility; first-party core listings do not invoke its unbounded PHP fallback.
The diagnostic uses the existing `invalid_configuration` wire error code.
New channel/mention cursors also bind the typed viewer, storage fingerprint and normalized listing filters.
An authenticated old cursor lacking those constraints is rejected with `CURSOR_SCOPE_UPGRADE`; restart pagination.
Cursor keys, ordering and HTTP response shapes are unchanged.

For example, a host policy that allows only public channels can pair its detail and listing rules:

```php
final readonly class PublicChannelPolicy extends \Chatom\Authorization\Policies\ChannelPolicy
    implements \Chatom\Authorization\Contracts\ChannelListingPolicy
{
    public function view(\Chatom\Actors\Contracts\Actor $actor, \Chatom\Channels\Models\Channel $channel): bool
    {
        return $channel->name === 'public';
    }

    public function constrain(
        \Illuminate\Database\Query\Builder $coreChannelIds,
        \Chatom\Spaces\Data\SpaceId $space,
        \Chatom\Actors\Data\ActorRef $viewer,
    ): void {
        $coreChannelIds->where('name', 'public');
    }
}
```

The adapter replaces the default active-seat predicate, so public/moderator access may legitimately require no seat.
Core retains the matching space/connection and undeleted-channel envelope. Add only a nested WHERE predicate: changes
to FROM, SELECT, joins, ordering, limit, bindings outside WHERE or connection fail `LISTING_POLICY_QUERY_MUTATION`.
Installed PHP is trusted; this structural check is not a sandbox. Prove both directions of list/detail parity,
including active-seat denials. The executable example is
`tests/Fixtures/Composition/PublicListingPolicy.php`, covered by
`ForumListingScopeContractTest` and `CoreListingPolicyCompatibilityTest`.
Custom cross-channel moderator grants require a `MessageListingPolicy` adapter too, otherwise
`MESSAGE_LISTING_POLICY_REQUIRED`; it controls only the withheld branch within core channel/deleted-row restrictions.

New snapshot batches are bounded to 500 IDs/references (pointer classification: 200); missing values are omitted and
message snapshot results follow deduplicated caller order. New viewer-history cursors authenticate viewer, originating
space/storage, channel and order. An incompatible legacy cursor must restart pagination; it is never reinterpreted for
another viewer. HMAC provides integrity, not confidentiality: the payload contains readable nonsecret scope identifiers
and the last **returned visible** row's seek key. Concurrent ranking/membership edits retain keyset semantics rather
than a dataset snapshot guarantee.

`MessageViewContributor` is additive; the old `MessageContributor` methods are unchanged. Register either through
`PluginRegistrar::messageContributor()`; send rules still belong to the legacy send contribution contract.
Snapshot hydration runs once per contributor/page and rejects foreign message IDs, reserved core keys (including
`nodes`) and field collisions.

`NodeStateStore` has exactly `persist/reconcile/exists/readMany`; `NodeDefinition::stateStore()` registers its owner
and schema component. Shared reads batch across that store's slugs using composite message/slug/instance identities.
The write/action DTOs and `ExtensionHandlerV2` declare the owner ABI; operation authorization, dispatcher phase binding,
receipt replay and first-party state-owner migration are follow-up work. Constructing a DTO grants no authority.
Existing legacy stateModel registrations and host Implement signatures continue to load during that migration.

`MessageReadLocks::forTransaction()` requires an existing matching transaction and locks channels in canonical order
before subordinate rows. `assertValid()` and `channelSnapshots()` add no SQL or locks. CurrentLocked aggregates read
actual rows in deterministic chunks of at most 500, retaining locks until the caller transaction ends; query count
grows with row chunks, while memory is bounded. Scope identity includes the connection object, transaction generation
and monotonic savepoint frame. Commit/rollback or a rolled-back frame invalidates it; re-entering the same depth never
revives it. Operation handles and `fromOperation` are not supplied by these non-operation contracts.

## Pipeline ownership and effect declarations

Every operation has exactly one unconditional Persist owned by its operation owner. Remove `requires()`,
`onlyFor(space: ...)` and `onlyFor(channelType: ...)` from Persist declarations; reject unavailable operations in
unconditional owner Authorize/Validate instead. Plugin operations still require their owner's unconditional Authorize
and Reauthorize stages; Reauthorize must use current/locked reads. Zero, two or foreign Persist stages fail compilation.

New stages must distinguish two kinds of I/O:

- `Effects::Admission` runs only in Prepare, Authorize or Validate, before the operation transaction. It may probe
  media or charge a rate-limit budget to accept/reject or normalize a command. Bound the number of calls, input sizes
  and driver connect/read/process timeouts. Admission never sends business notifications, publishes events, queues
  business jobs or promises durable work. Core slow-mode charging makes a fixed number of cache calls; configure
  finite timeouts on the host cache driver. A failed command may still consume admission budget.
- `Effects::Dispatch` runs only in AfterCommit, after the outer transaction commits. Use it for network, queue,
  filesystem and broadcast delivery, including synchronous domain-event dispatch. For required delivery, record a
  durable intent in the transaction and use stable deduplication keys; after-commit dispatch alone supplies neither
  retry nor exactly-once delivery. Existing delivery/recovery guarantees are unchanged by this metadata migration.

No declared admission or delivery I/O is allowed from Lock through Record. Domain database writes belong to the
owner's Persist, Project or Record; contributed Lock writes remain forbidden. The enum checks declarations, and is
not a security sandbox against PHP handlers that misstate their effects.

`Effects::External` and its `external` backing value remain available for compatibility. It is deprecated for new
code, with no removal release added here. Legacy host stages (registered through host configuration/space stages,
without a plugin owner) retain their nontransactional phase behavior and must themselves avoid business delivery
before commit. Plugin-owned contributions cannot use External before commit: replace bounded admission with
Admission or move business delivery to AfterCommit with Dispatch. Existing plugin External stages in AfterCommit
still compile. First-party stages have migrated to explicit metadata, including core rate limiting, offline push,
broadcasts, agents, event dispatch and forum rerank/search/audit. No existing Implement method or stage id changes;
there is no database schema, route, wire-key or payload-format change. Rebuild compiled definitions with
`php artisan chatom:optimize` after updating.

## From 1.0.0-rc.1 to 1.0

The `1.0.0-rc.1` build is the only documented starting point other than `0.5`. The compatibility promise starts at
`1.0.0`; this is the one documented transition from that build.

<!-- generated:upgrade-map:start -->

### Changes from `1.0.0-rc.1`

This section is generated from the API transition map. It lists every supported type, member, package, configuration key, command and wire surface that differs between `1.0.0-rc.1` and `1.0`; internal types are not listed.

#### Added types

| Type |
| --- |
| `Chatom\Agents\Contracts\AgentReplyPruner` |
| `Chatom\Agents\Contracts\DurableAgentHandler` |
| `Chatom\Agents\Contracts\DurableAgentReply` |
| `Chatom\Agents\Data\AgentInvocation` |
| `Chatom\Agents\Data\AgentMessageSnapshot` |
| `Chatom\Agents\Data\AgentReplyPruneResult` |
| `Chatom\Agents\Triggers\TextMentionTrigger` |
| `Chatom\Attachments\Configuration\AttachmentsOptions` |
| `Chatom\Audit\AuditIntents` |
| `Chatom\Audit\Contracts\AuditIds` |
| `Chatom\Audit\Contracts\IdempotentAuditSink` |
| `Chatom\Audit\Data\AuditId` |
| `Chatom\Audit\Data\AuditIntent` |
| `Chatom\Audit\Data\AuditSinkDefinition` |
| `Chatom\Audit\Enums\AuditAppendResult` |
| `Chatom\Audit\Exceptions\AuditContentConflict` |
| `Chatom\Authorization\Contracts\ChannelAccess` |
| `Chatom\Authorization\Contracts\ChannelListingPolicy` |
| `Chatom\Authorization\Contracts\MessageAccess` |
| `Chatom\Authorization\Contracts\MessageListingPolicy` |
| `Chatom\Authorization\Data\AccessDecision` |
| `Chatom\Authorization\Data\AuthorizedChannel` |
| `Chatom\Authorization\Data\LockedChannel` |
| `Chatom\Authorization\Enums\ChannelAccessIntent` |
| `Chatom\Channels\Contracts\ChannelListingScope` |
| `Chatom\Channels\Contracts\ChannelSnapshotReader` |
| `Chatom\Channels\Data\ChannelReference` |
| `Chatom\Channels\Data\ChannelSnapshot` |
| `Chatom\Channels\Data\OwnedTimestampReference` |
| `Chatom\Configuration\ChatomOptions` |
| `Chatom\Configuration\Data\PushSettings` |
| `Chatom\Diagnostics\Contracts\ConnectionIndependentHealthCheck` |
| `Chatom\Diagnostics\Data\HealthCheckDefinition` |
| `Chatom\Documents\Contracts\ExtensionHandlerV2` |
| `Chatom\Documents\Contracts\NodeStateStore` |
| `Chatom\Documents\Contracts\ProjectsPublicNode` |
| `Chatom\Documents\Data\ExtensionActionResult` |
| `Chatom\Documents\Data\NodeActionContext` |
| `Chatom\Documents\Data\NodeActionProjection` |
| `Chatom\Documents\Data\NodeActionReadContext` |
| `Chatom\Documents\Data\NodeStateKey` |
| `Chatom\Documents\Data\NodeStateReadBatch` |
| `Chatom\Documents\Data\NodeStateReconciliation` |
| `Chatom\Documents\Data\NodeStateReference` |
| `Chatom\Documents\Data\NodeStateSnapshot` |
| `Chatom\Documents\Data\NodeStateWrite` |
| `Chatom\Documents\Testing\DocumentTesting` |
| `Chatom\Documents\Testing\NodeRegistryView` |
| `Chatom\Errors\Enums\ChatomErrorCode` |
| `Chatom\Events\Contracts\EventEnvelopeFactory` |
| `Chatom\Events\Contracts\IntegrationEventHandler` |
| `Chatom\Events\Contracts\IntegrationEvents` |
| `Chatom\Events\Enums\EventRecipientPolicy` |
| `Chatom\Events\EventDelivery` |
| `Chatom\Events\EventId` |
| `Chatom\Events\EventSubscription` |
| `Chatom\Events\IntegrationEvent` |
| `Chatom\Forum\Configuration\ForumOptions` |
| `Chatom\Forum\Contracts\ForumFeedReader` |
| `Chatom\Forum\Contracts\ForumSearch` |
| `Chatom\Forum\Contracts\ForumTopicReader` |
| `Chatom\Forum\Data\ForumFeedQuery` |
| `Chatom\Forum\Data\ForumSearchHitView` |
| `Chatom\Forum\Data\ForumSearchQuery` |
| `Chatom\Forum\Data\ForumTopicQuery` |
| `Chatom\Forum\Data\ForumTopicView` |
| `Chatom\Forum\Data\ForumTopicViewerState` |
| `Chatom\Forum\Enums\ForumFeedOrder` |
| `Chatom\Forum\Enums\ForumSearchOrder` |
| `Chatom\Http\EndpointGroups` |
| `Chatom\Http\Enums\EndpointGroup` |
| `Chatom\Http\RouteContribution` |
| `Chatom\Http\RouteDependencyProfile` |
| `Chatom\Messages\Contracts\MessageContentData` |
| `Chatom\Messages\Contracts\MessageListingScope` |
| `Chatom\Messages\Contracts\MessagePurge` |
| `Chatom\Messages\Contracts\MessagePurgeMemberV2` |
| `Chatom\Messages\Contracts\MessageReadLocks` |
| `Chatom\Messages\Contracts\MessageSnapshotReader` |
| `Chatom\Messages\Contracts\MessageStreamAggregates` |
| `Chatom\Messages\Contracts\MessageTransitionsV2` |
| `Chatom\Messages\Contracts\MessageViewContributor` |
| `Chatom\Messages\Contracts\MessageViewerProjection` |
| `Chatom\Messages\Contracts\RejectionReason` |
| `Chatom\Messages\Contracts\ViewerMessageReader` |
| `Chatom\Messages\Data\LockedMessage` |
| `Chatom\Messages\Data\MessageReadLockScope` |
| `Chatom\Messages\Data\MessageReference` |
| `Chatom\Messages\Data\MessageReferenceId` |
| `Chatom\Messages\Data\MessageSnapshot` |
| `Chatom\Messages\Data\MessageStreamCursor` |
| `Chatom\Messages\Data\MessageTransitionResult` |
| `Chatom\Messages\Data\OwnedMessageMetric` |
| `Chatom\Messages\Data\PurgeMessage` |
| `Chatom\Messages\Data\SearchQuery` |
| `Chatom\Messages\Data\SearchResult` |
| `Chatom\Messages\Data\TransitionMessageStatus` |
| `Chatom\Messages\Data\ViewerMessageHistory` |
| `Chatom\Messages\Data\ViewerMessageState` |
| `Chatom\Messages\Enums\MessageHistoryOrder` |
| `Chatom\Messages\Enums\MessageMatch` |
| `Chatom\Messages\Enums\MessageReadConsistency` |
| `Chatom\Messages\Enums\MessageReadVisibility` |
| `Chatom\Messages\Enums\MessageVisibilityRequirement` |
| `Chatom\Messages\Enums\RejectionCode` |
| `Chatom\Messages\Pipeline\CompletedMessage` |
| `Chatom\Messages\Pipeline\PersistedMessage` |
| `Chatom\Notifications\Contracts\IdempotentPushDriver` |
| `Chatom\Notifications\Enums\PushDeliveryMode` |
| `Chatom\Operations\Pipeline\CoreStages` |
| `Chatom\Outbox\Contracts\DeliveryHandler` |
| `Chatom\Outbox\Contracts\RestrictedOutboxConsumer` |
| `Chatom\Outbox\Data\DeliveryDefinition` |
| `Chatom\Outbox\Data\DeliveryId` |
| `Chatom\Outbox\Data\DeliveryRecord` |
| `Chatom\Outbox\Data\DeliveryResult` |
| `Chatom\Outbox\Data\DeliverySource` |
| `Chatom\Outbox\Data\OutboxConsumerDefinition` |
| `Chatom\Outbox\DeliveryWriter` |
| `Chatom\Outbox\Enums\DeliveryOutcome` |
| `Chatom\Outbox\Enums\DeliverySourceKind` |
| `Chatom\Outbox\Exceptions\DeliveryIntentConflict` |
| `Chatom\Plugins\ChatomCorePlugin` |
| `Chatom\Plugins\Contracts\ChatomExtension` |
| `Chatom\Plugins\Contracts\GraphView` |
| `Chatom\Plugins\Data\CommandDefinition` |
| `Chatom\Plugins\Data\ConfigSectionDefinition` |
| `Chatom\Plugins\Data\MessageContributorDefinition` |
| `Chatom\Plugins\Data\PrunerDefinition` |
| `Chatom\Plugins\Data\PurgeMemberDefinition` |
| `Chatom\Plugins\Data\SchemaDefinition` |
| `Chatom\Plugins\Data\SpaceDefinition` |
| `Chatom\Plugins\Enums\DriverKind` |
| `Chatom\Plugins\Testing\PluginTesting` |
| `Chatom\Poll\Enums\PollErrorCode` |
| `Chatom\Poll\Exceptions\InvalidPollException` |
| `Chatom\Realtime\Contracts\ChannelNamer` |
| `Chatom\Repair\Contracts\EnumeratesProjectionTargets` |
| `Chatom\Repair\Data\RebuilderDefinition` |
| `Chatom\Repair\Data\ScanPage` |
| `Chatom\Schema\Testing\SchemaTesting` |
| `Chatom\Search\Contracts\SearchProjectionSink` |
| `Chatom\Search\Data\SearchProjectionDefinition` |
| `Chatom\Search\Data\SearchProjectionMutation` |
| `Chatom\Search\Enums\ProjectionMutationKind` |
| `Chatom\Search\Enums\ProjectionWriteResult` |
| `Chatom\Search\Exceptions\ProjectionContentConflict` |
| `Chatom\Search\SearchProjectionSource` |
| `Chatom\Search\SearchProjectionWriter` |
| `Chatom\Spaces\Concerns\CapturesTenantContext` |
| `Chatom\Spaces\Contracts\SpaceSelector` |
| `Chatom\Spaces\Contracts\TenantContext` |
| `Chatom\Spaces\Data\TenantKey` |
| `Chatom\Spaces\Exceptions\TenantContextMismatchException` |
| `Chatom\Spaces\PackmanTenantContext` |
| `Chatom\Spaces\Testing\SpaceRegistryView` |
| `Chatom\Spaces\Testing\SpaceTesting` |
| `Chatom\Storage\Contracts\MediaProbe` |
| `Chatom\Storage\Contracts\MessageFileSource` |
| `Chatom\Storage\Data\FileReference` |
| `Chatom\Storage\Data\MediaProbeResult` |
| `Chatom\Storage\Enums\MediaKind` |
| `Chatom\Support\Contracts\ScopedCursorCodec` |
| `Chatom\VoiceMessage\Configuration\VoiceMessageOptions` |
| `Chatom\VoiceMessage\Enums\VoiceMessageProblemCode` |
| `Chatom\Webhooks\Configuration\WebhooksOptions` |
| `Chatom\Webhooks\Enums\WebhooksErrorCode` |

#### Changed types

| Type |
| --- |
| `Chatom\Agents\Triggers\MentionTrigger` |
| `Chatom\Attachments\AttachmentsServiceProvider` |
| `Chatom\Attachments\Data\AttachmentData` |
| `Chatom\Capabilities\Enums\Capability` |
| `Chatom\Documents\Data\MessageDocument` |
| `Chatom\Events\EventEnvelope` |
| `Chatom\Events\EventFamily` |
| `Chatom\Forum\ForumPlugin` |
| `Chatom\Forum\ForumServiceProvider` |
| `Chatom\Forum\ForumSpaceProvider` |
| `Chatom\Messages\Contracts\MessageContributor` |
| `Chatom\Messages\Contracts\SearchDriver` |
| `Chatom\Messages\Exceptions\MessageRejectedException` |
| `Chatom\Notifications\Contracts\PushDriver` |
| `Chatom\Operations\Pipeline\OperationContext` |
| `Chatom\Outbox\OutboxWriter` |
| `Chatom\Plugins\PluginManifest` |
| `Chatom\Plugins\PluginRegistrar` |
| `Chatom\Poll\PollServiceProvider` |
| `Chatom\Realtime\Contracts\BroadcastDriver` |
| `Chatom\VoiceMessage\Exceptions\MediaProbeUnavailableException` |
| `Chatom\VoiceMessage\VoiceMessagePlugin` |
| `Chatom\VoiceMessage\VoiceMessageServiceProvider` |
| `Chatom\Webhooks\Contracts\WebhookSecretStore` |
| `Chatom\Webhooks\Enums\WebhookEvent` |
| `Chatom\Webhooks\WebhooksServiceProvider` |

#### Moved or renamed types

| Type |
| --- |
| `Chatom\Storage\Contracts\DriverFactory` → `Chatom\Plugins\Contracts\DriverFactory` |
| `Chatom\Support\Models\Concerns\HasChatomKey` → `Chatom\Spaces\Models\Concerns\HasChatomKey` |
| `Chatom\Support\Models\Concerns\ResolvesConfiguredModel` → `Chatom\Spaces\Models\Concerns\ResolvesConfiguredModel` |
| `Chatom\Testkit\StagedAttachment` → `Chatom\Attachments\Testing\StagedAttachment` |
| `Chatom\VoiceMessage\Testing\FakeAttachmentProbe` → `Chatom\VoiceMessage\Testing\FakeMediaProbe` |

#### Closed or removed types

| Type |
| --- |
| `Chatom\Agents\Contracts\AgentHandler` → removed |
| `Chatom\Agents\Contracts\AgentReply` → removed |
| `Chatom\Attachments\Contracts\AttachmentProbe` → removed |
| `Chatom\Attachments\Enums\AttachmentType` → removed |
| `Chatom\Attributes\Api` → removed |
| `Chatom\Attributes\Spi` → removed |
| `Chatom\Audit\Audits` → removed |
| `Chatom\Audit\Contracts\AuditRecorder` → removed |
| `Chatom\Broadcasting\BroadcastingPlugin` → closed (internal) |
| `Chatom\Broadcasting\BroadcastingServiceProvider` → removed |
| `Chatom\Channels\Contracts\ChannelLookup` → removed |
| `Chatom\Configuration\Contracts\ConfigReader` → removed |
| `Chatom\Configuration\Contracts\ConfigSection` → removed |
| `Chatom\Configuration\Contracts\SettingsLookup` → removed |
| `Chatom\Configuration\Data\CompileContext` → removed |
| `Chatom\Documents\Contracts\ExtensionHandler` → removed |
| `Chatom\Documents\Contracts\ProjectsActionState` → removed |
| `Chatom\Documents\Exceptions\InvalidExtensionDefinitionException` → removed |
| `Chatom\Messages\Contracts\MessageLookup` → removed |
| `Chatom\Messages\Contracts\MessagePurgeMember` → removed |
| `Chatom\Messages\Contracts\MessageTransitions` → removed |
| `Chatom\Messages\Pipeline\SentMessage` → removed |
| `Chatom\Messages\ViewerProjection` → removed |
| `Chatom\Operations\Data\MessageTransition` → removed |
| `Chatom\Operations\Data\MessageTransitionOutcome` → removed |
| `Chatom\Outbox\OutboxRelay` → closed (internal) |
| `Chatom\Plugins\Contracts\Plugin` → removed |
| `Chatom\Presence\PresencePlugin` → closed (internal) |
| `Chatom\Presence\PresenceServiceProvider` → removed |
| `Chatom\Search\SearchPlugin` → closed (internal) |
| `Chatom\Search\SearchServiceProvider` → removed |

#### Members

| Type | Member | Change |
| --- | --- | --- |
| `Chatom\Actors\Data\ActorRef` | `constants.TYPE_PATTERN` | added |
| `Chatom\Actors\Exceptions\ActorNotFoundException` | `@implements` | changed |
| `Chatom\Actors\Exceptions\UnknownActorTypeException` | `@implements` | changed |
| `Chatom\Agents\Contracts\AgentTrigger` | `methods.__construct` | changed |
| `Chatom\Agents\Contracts\AgentTrigger` | `methods.invocationKey` | added |
| `Chatom\Agents\Data\AgentDefinition` | `methods.__construct` | changed |
| `Chatom\Agents\Data\AgentDefinition` | `properties.handlerKey` | added |
| `Chatom\Agents\Data\AgentDefinition` | `properties.supportedVersions` | added |
| `Chatom\Agents\Data\AgentDefinition` | `properties.version` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `@implements` | changed |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.configRoot` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.configSectionClass` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.contribute` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.defaultConfigPath` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.definedCapabilities` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.definedSlots` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.healthChecks` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.manifest` | changed |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.migrationPath` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.optionsClass` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.panelProviders` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.problemProviders` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.providedCapabilities` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.register` | changed |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.schemaComponents` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.schemaSetProviders` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.slotContributions` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.tableNouns` | added |
| `Chatom\Attachments\AttachmentsPlugin` | `methods.tablePrefix` | added |
| `Chatom\Attachments\Enums\AttachmentsErrorCode` | `@implements` | changed |
| `Chatom\Attachments\Enums\AttachmentsErrorCode` | `methods.httpStatus` | added |
| `Chatom\Attachments\Enums\AttachmentsErrorCode` | `methods.problemCategory` | added |
| `Chatom\Attachments\Enums\AttachmentsErrorCode` | `methods.title` | added |
| `Chatom\Attachments\Enums\AttachmentsErrorCode` | `methods.value` | added |
| `Chatom\Attachments\Exceptions\AttachmentTooLargeException` | `@implements` | changed |
| `Chatom\Attachments\Exceptions\AttachmentTooLargeException` | `methods.errorDescriptor` | added |
| `Chatom\Attachments\Exceptions\AttachmentsDisabledException` | `@implements` | changed |
| `Chatom\Attachments\Exceptions\AttachmentsDisabledException` | `methods.errorDescriptor` | added |
| `Chatom\Attachments\Models\Attachment` | `methods.message` | removed |
| `Chatom\Audit\Data\AuditRecord` | `methods.forActor` | removed |
| `Chatom\Authorization\Exceptions\ActionNotAllowedException` | `@implements` | changed |
| `Chatom\Capabilities\Exceptions\CapabilityAbsentException` | `@implements` | changed |
| `Chatom\Channels\Data\ChannelTypeDefinition` | `methods.fromReader` | changed |
| `Chatom\Channels\Exceptions\ChannelArchivedException` | `@implements` | changed |
| `Chatom\Channels\Exceptions\ChannelNotFoundException` | `@implements` | changed |
| `Chatom\Channels\Exceptions\ChannelTransitionException` | `@implements` | changed |
| `Chatom\Channels\Exceptions\DirectChannelsUnsupportedException` | `@implements` | changed |
| `Chatom\Channels\Exceptions\InvalidChannelTypeException` | `@implements` | changed |
| `Chatom\ChatomServiceProvider` | `constants.CONFIG_SECTIONS` | changed |
| `Chatom\Configuration\Data\RouteSettings` | `methods.__construct` | changed |
| `Chatom\Configuration\Data\RouteSettings` | `properties.coreEnabled` | added |
| `Chatom\Configuration\Data\RouteSettings` | `properties.disabledGroups` | added |
| `Chatom\Configuration\Data\RouteSettings` | `properties.enabled` | added |
| `Chatom\Configuration\Data\RouteSettings` | `properties.endpoints` | added |
| `Chatom\Configuration\Exceptions\FrozenDefinitionException` | `@implements` | changed |
| `Chatom\Configuration\Exceptions\InvalidConfigurationException` | `@implements` | changed |
| `Chatom\Configuration\Testing\ChatomConfig` | `methods.actorProviders` | added |
| `Chatom\Configuration\Testing\ChatomConfig` | `methods.compileFixture` | added |
| `Chatom\Configuration\Testing\ChatomConfig` | `methods.decodeFixture` | added |
| `Chatom\Configuration\Testing\ChatomConfig` | `methods.encodeFixture` | added |
| `Chatom\Configuration\Testing\ChatomConfig` | `methods.resetFixtures` | added |
| `Chatom\Documents\Exceptions\DuplicateExtensionException` | `@implements` | changed |
| `Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException` | `@implements` | changed |
| `Chatom\Documents\Exceptions\ExtensionNotInteractiveException` | `@implements` | changed |
| `Chatom\Documents\Exceptions\UnknownExtensionException` | `@implements` | changed |
| `Chatom\Documents\NodeDefinition` | `methods.__construct` | changed |
| `Chatom\Documents\NodeDefinition` | `methods.stateStore` | added |
| `Chatom\Documents\NodeDefinition` | `methods.storage` | changed |
| `Chatom\Documents\NodeDefinition` | `properties.stateModel` | removed |
| `Chatom\Documents\NodeDefinition` | `properties.stateStore` | added |
| `Chatom\Errors\Enums\ErrorCode` | `cases.RepairScanUnsupported` | added |
| `Chatom\Errors\Exceptions\ChatomException` | `@extends` | changed |
| `Chatom\Errors\Exceptions\ChatomException` | `@implements` | changed |
| `Chatom\Errors\Exceptions\ChatomException` | `methods.errorDescriptor` | added |
| `Chatom\Errors\Exceptions\InvalidCommandException` | `@implements` | changed |
| `Chatom\Events\Exceptions\UnknownEventException` | `@implements` | changed |
| `Chatom\Forum\Enums\ForumErrorCode` | `@implements` | changed |
| `Chatom\Forum\Enums\ForumErrorCode` | `methods.httpStatus` | added |
| `Chatom\Forum\Enums\ForumErrorCode` | `methods.problemCategory` | added |
| `Chatom\Forum\Enums\ForumErrorCode` | `methods.title` | added |
| `Chatom\Forum\Enums\ForumErrorCode` | `methods.value` | added |
| `Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException` | `@implements` | changed |
| `Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException` | `methods.errorDescriptor` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.listingCursor` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.mayView` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.visibleChannelOrFail` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.visibleMessageOrFail` | added |
| `Chatom\Http\Concerns\ResolvesChatomHttp` | `methods.visibleOrFail` | added |
| `Chatom\Members\Exceptions\MembershipTransitionException` | `@implements` | changed |
| `Chatom\Members\Exceptions\NotAMemberException` | `@implements` | changed |
| `Chatom\Messages\Contracts\MessagePipeData` | `methods.parentId` | added |
| `Chatom\Messages\Contracts\Messages` | `methods.purge` | added |
| `Chatom\Messages\Data\MessageView` | `methods.__construct` | changed |
| `Chatom\Messages\Data\MessageView` | `properties.attachments` | added |
| `Chatom\Messages\Data\MessageView` | `properties.threadRoot` | added |
| `Chatom\Messages\Exceptions\MessageNotFoundException` | `@implements` | changed |
| `Chatom\Messages\Exceptions\MessageTransitionException` | `@implements` | changed |
| `Chatom\Messages\Exceptions\RateLimitExceededException` | `@implements` | changed |
| `Chatom\Operations\Exceptions\InvalidPipelineException` | `@implements` | changed |
| `Chatom\Operations\Exceptions\PipelineViolationException` | `@implements` | changed |
| `Chatom\Operations\Exceptions\ReceiptConflictException` | `@implements` | changed |
| `Chatom\Operations\Exceptions\ReceiptContentionException` | `@implements` | changed |
| `Chatom\Operations\Exceptions\ReceiptIntentException` | `@implements` | changed |
| `Chatom\Operations\Exceptions\ReceiptIsolationException` | `@implements` | changed |
| `Chatom\Operations\Exceptions\UnknownFingerprintVersionException` | `@implements` | changed |
| `Chatom\Operations\Pipeline\Effects` | `cases.Admission` | added |
| `Chatom\Operations\Pipeline\Effects` | `cases.Dispatch` | added |
| `Chatom\Operations\Pipeline\Effects` | `cases.External` | removed |
| `Chatom\Outbox\Enums\OutboxEvent` | `cases.MessageHidden` | added |
| `Chatom\Outbox\Enums\OutboxEvent` | `cases.MessageRestored` | added |
| `Chatom\Outbox\OutboxWriter` | `methods.pendingAgeSeconds` | added |
| `Chatom\Pins\Exceptions\PinTransitionException` | `@implements` | changed |
| `Chatom\Plugins\Exceptions\InvalidPluginException` | `@implements` | changed |
| `Chatom\Plugins\Exceptions\InvalidPluginGraphException` | `@implements` | changed |
| `Chatom\Poll\PollPlugin` | `@implements` | changed |
| `Chatom\Poll\PollPlugin` | `methods.contribute` | added |
| `Chatom\Poll\PollPlugin` | `methods.healthChecks` | added |
| `Chatom\Poll\PollPlugin` | `methods.manifest` | changed |
| `Chatom\Poll\PollPlugin` | `methods.migrationPath` | added |
| `Chatom\Poll\PollPlugin` | `methods.panelProviders` | added |
| `Chatom\Poll\PollPlugin` | `methods.problemProviders` | added |
| `Chatom\Poll\PollPlugin` | `methods.register` | changed |
| `Chatom\Poll\PollPlugin` | `methods.schemaComponents` | added |
| `Chatom\Poll\PollPlugin` | `methods.schemaSetProviders` | added |
| `Chatom\Poll\PollPlugin` | `methods.tableNouns` | added |
| `Chatom\Poll\PollPlugin` | `methods.tablePrefix` | added |
| `Chatom\Reactions\Exceptions\ReactionNotAllowedException` | `@implements` | changed |
| `Chatom\Reactions\Exceptions\ReactionTransitionException` | `@implements` | changed |
| `Chatom\Repair\Exceptions\RepairRefusedException` | `@implements` | changed |
| `Chatom\Schema\Data\SchemaSpace` | `methods.__construct` | changed |
| `Chatom\Schema\Data\SchemaSpace` | `methods.feature` | added |
| `Chatom\Schema\Data\SchemaSpace` | `properties.features` | added |
| `Chatom\Schema\Exceptions\InvalidSchemaException` | `@implements` | changed |
| `Chatom\Schema\Exceptions\SchemaStateException` | `@implements` | changed |
| `Chatom\Schema\Exceptions\SchemaStateException` | `methods.componentUnavailable` | added |
| `Chatom\Spaces\ChatSpaceProvider` | `methods.resolve` | changed |
| `Chatom\Spaces\ChatSpaceProvider` | `methods.settings` | changed |
| `Chatom\Spaces\Exceptions\MixedConnectionException` | `@implements` | changed |
| `Chatom\Spaces\Exceptions\SharedStorageException` | `@implements` | changed |
| `Chatom\Spaces\Exceptions\StaleScopeException` | `@implements` | changed |
| `Chatom\Spaces\Exceptions\UnknownSpaceConnectionException` | `@implements` | changed |
| `Chatom\Spaces\Exceptions\UnknownSpaceException` | `@implements` | changed |
| `Chatom\Spaces\Space` | `methods.materialize` | changed |
| `Chatom\Storage\Exceptions\StorageDriverUnavailableException` | `@implements` | changed |
| `Chatom\Telemetry\Enums\ProjectionCode` | `cases.ThreadRoot` | added |
| `Chatom\Telemetry\Enums\SignalName` | `cases.DeliveryState` | added |
| `Chatom\Telemetry\Enums\SignalName` | `cases.Operation` | added |
| `Chatom\Telemetry\Signals` | `methods.deliveryState` | added |
| `Chatom\Telemetry\Signals` | `methods.operation` | added |
| `Chatom\Testkit\Contracts\HandlerContractTestCase` | `methods.unauthorizedCallerCanViewChannel` | added |
| `Chatom\Testkit\Contracts\PluginContractTestCase` | `methods.dependencyPluginClasses` | added |
| `Chatom\Testkit\Contracts\PluginContractTestCase` | `methods.graph` | changed |
| `Chatom\Testkit\Exceptions\UnsafeTestDatabaseException` | `@extends` | changed |
| `Chatom\Testkit\Exceptions\UnsafeTestDatabaseException` | `@implements` | changed |
| `Chatom\Testkit\Exceptions\UnsafeTestDatabaseException` | `methods.errorDescriptor` | added |
| `Chatom\Testkit\PackageTestCase` | `@extends` | changed |
| `Chatom\Testkit\PackageTestCase` | `methods.tearDownInteractsWithMigrations` | added |
| `Chatom\Testkit\Scenarios\AgentScenario` | `methods.a_text_mention_triggers_only_by_explicit_opt_in_and_only_as_a_whole_token` | added |
| `Chatom\Testkit\Scenarios\AgentScenario` | `methods.an_unmentioned_bot_stays_silent_and_a_mention_is_an_actor_ref_not_an_id_or_text` | added |
| `Chatom\Testkit\Scenarios\AgentScenario` | `methods.an_unmentioned_bot_stays_silent_and_typed_ids_do_not_prefix_match` | removed |
| `Chatom\Testkit\Scenarios\AgentScenario` | `methods.mention` | added |
| `Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException` | `@extends` | changed |
| `Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException` | `@implements` | changed |
| `Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException` | `methods.__construct` | changed |
| `Chatom\Webhooks\Exceptions\UnknownWebhookEndpointException` | `methods.errorDescriptor` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `@implements` | changed |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.configRoot` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.configSectionClass` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.contribute` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.defaultConfigPath` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.definedSlots` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.healthChecks` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.manifest` | changed |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.migrationPath` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.optionsClass` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.panelProviders` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.problemProviders` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.register` | changed |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.schemaComponents` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.schemaSetProviders` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.slotContributions` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.tableNouns` | added |
| `Chatom\Webhooks\WebhooksPlugin` | `methods.tablePrefix` | added |

#### Composer packages and providers

| Owner | Key | Change | Value in 1.0 |
| --- | --- | --- | --- |
| `broadcasting` | `composer` | removed |  |
| `broadcasting` | `providers` | removed |  |
| `broadcasting` | `publishTags` | removed |  |
| `core` | `route:GET channels/{channel}/online` | added | `chatom.presence.online` |
| `core` | `route:GET channels/{channel}/search` | added | `chatom.channels.search` |
| `core` | `route:POST channels/{channel}/typing/start` | added | `chatom.typing.start` |
| `core` | `route:POST channels/{channel}/typing/stop` | added | `chatom.typing.stop` |
| `core` | `route:POST messages/{message}/nodes/{instance}/actions/replay` | added | `chatom.nodes.actions.replay` |
| `core` | `route:POST presence/heartbeat` | added | `chatom.presence.heartbeat` |
| `presence` | `composer` | removed |  |
| `presence` | `providers` | removed |  |
| `presence` | `route:GET channels/{channel}/online` | removed |  |
| `presence` | `route:POST channels/{channel}/typing/start` | removed |  |
| `presence` | `route:POST channels/{channel}/typing/stop` | removed |  |
| `presence` | `route:POST presence/heartbeat` | removed |  |
| `search` | `composer` | removed |  |
| `search` | `providers` | removed |  |
| `search` | `route:GET channels/{channel}/search` | removed |  |

#### Configuration

| Owner | Key | Change | Value in 1.0 |
| --- | --- | --- | --- |
| `broadcasting` | `chatom-broadcasting.max_payload_bytes` | removed |  |
| `core` | `chatom.audit.destination` | added | `core.database` |
| `core` | `chatom.audit.enabled` | added | `1` |
| `core` | `chatom.broadcasting.max_payload_bytes` | added | `8192` |
| `core` | `chatom.http.space_selector` | added | `null` |
| `core` | `chatom.push.delivery_mode` | added | `durable` |
| `core` | `chatom.push.destination_revisions` | added |  |
| `core` | `chatom.route.core_enabled` | added | `1` |
| `core` | `chatom.route.disabled_groups` | added |  |
| `core` | `chatom.route.enabled` | added | `1` |
| `core` | `chatom.route.endpoints` | added |  |
| `core` | `chatom.search_projection.destination` | added | `null` |
| `core` | `chatom.search_projection.generation` | added | `1` |
| `core` | `chatom.tenancy.context` | added | `null` |
| `forum` | `chatom-forum.features` | added |  |
| `forum` | `chatom-forum.http.profile` | added | `standard-ui` |
| `forum` | `chatom-forum.models` | added |  |
| `forum` | `chatom-forum.moderation.new_member_trust_level` | removed |  |
| `webhooks` | `chatom-webhooks.enabled` | removed |  |
| `webhooks` | `chatom-webhooks.max_redirects` | changed | `0` |

#### Commands

| Owner | Key | Change | Value in 1.0 |
| --- | --- | --- | --- |
| `core` | `chatom:outbox` | added | `chatom:outbox [options] [--] <action>` |
| `core` | `chatom:pipelines` | changed | `chatom:pipelines [options] [--] [<operation>]` |
| `core` | `chatom:relay` | added | `chatom:relay [options]` |
| `webhooks` | `chatom:redrive` | removed |  |
| `webhooks` | `chatom:relay` | removed |  |
| `webhooks` | `chatom:webhooks:disable` | added | `chatom:webhooks:disable [options] [--] <endpoint>` |
| `webhooks` | `chatom:webhooks:list` | added | `chatom:webhooks:list [options]` |
| `webhooks` | `chatom:webhooks:redrive` | added | `chatom:webhooks:redrive [options]` |
| `webhooks` | `chatom:webhooks:register` | added | `chatom:webhooks:register [options] [--] <url> <events>...` |
| `webhooks` | `chatom:webhooks:retry` | added | `chatom:webhooks:retry [options]` |
| `webhooks` | `chatom:webhooks:rotate` | added | `chatom:webhooks:rotate [options] [--] <endpoint>` |
| `webhooks` | `chatom:webhooks:show` | added | `chatom:webhooks:show [options] [--] <endpoint>` |

#### REST

- invisible private resource 403 -> 404; visible forbidden action stays 403
- thread_root_id in message view/resource/schema/TS
- member targeting ActorRef {type,id}; shorthand = default actor type
- unknown body fields of presence heartbeat/typing/forum flag resolve -> 422
- module error codes in owner schemas, composed by the generator
- message.attachments = core FileReference[] (type,url,size_bytes,name,meta + index)
- presence/typing/search routes load by chatom.route.endpoints (names and URIs unchanged)
- json-schema $id of the presence endpoints urn:chatom:schema:presence:* -> urn:chatom:schema:core:* (bodies unchanged)

#### Events

- realtime chatom.space.{space}.channel.{id} outside default; chatom.tenant.{tenant}. prefix
- message.hidden / message.restored shared families
- webhook 3xx: redirects off; opt-in same-origin 307/308 only

#### JavaScript clients

- mention click callback (actor: ActorRef)
- channelName(channelId, space?, tenant?), userChannelName(actor, tenant?); tenant option/attribute
- UserId aliases -> ActorRef
- @axiomasoft/chatom/attachments/{vue,react} -> @axiomasoft/chatom-attachments/{vue,react}; CSS -> @axiomasoft/chatom-attachments/{vue,react}/style.css
- @axiomasoft/chatom/poll/* -> @axiomasoft/chatom-poll/*
- @axiomasoft/chatom/voice-message/* -> @axiomasoft/chatom-voice-message/*
- @axiomasoft/chatom/forum (/vue, /vue/style.css) -> @axiomasoft/chatom-forum (/vue, /vue/style.css)
- client.attachments.upload() -> createAttachmentsClient(client) from @axiomasoft/chatom-attachments
- Vue useAttachments (core ./vue) -> @axiomasoft/chatom-attachments/vue
- `pnpm add @axiomasoft/chatom@^1.0.0` installs core, Vue, React and widget; add `@axiomasoft/chatom-attachments@^1.0.0`, `@axiomasoft/chatom-poll@^1.0.0`, `@axiomasoft/chatom-voice-message@^1.0.0` or `@axiomasoft/chatom-forum@^1.0.0` for the features used. Testing: `pnpm add -D @axiomasoft/chatom-testkit@^1.0.0`. Companion packages peer on core `^1.0.0`; PHP webhooks has no npm package

#### Composer

- Install optional packages separately: axiomasoft/chatom-{attachments,poll,voice-message,webhooks,forum}; axiomasoft/chatom-broadcasting, axiomasoft/chatom-presence, axiomasoft/chatom-search and axiomasoft/chatom-full retire into core
- `composer require axiomasoft/chatom:^1.0` installs core; package versions evolve independently after the shared 1.0.0 start
- `composer require axiomasoft/chatom-attachments:^1.0` installs attachments; package versions evolve independently after the shared 1.0.0 start
- `composer require axiomasoft/chatom-poll:^1.0` installs poll; package versions evolve independently after the shared 1.0.0 start
- `composer require axiomasoft/chatom-voice-message:^1.0` installs voice-message; package versions evolve independently after the shared 1.0.0 start
- `composer require axiomasoft/chatom-webhooks:^1.0` installs webhooks; package versions evolve independently after the shared 1.0.0 start
- `composer require axiomasoft/chatom-forum:^1.0` installs forum; package versions evolve independently after the shared 1.0.0 start
- `composer require --dev axiomasoft/chatom-testkit:^1.0` installs testkit; package versions evolve independently after the shared 1.0.0 start

#### Configuration

- Broadcasting/Presence/Search ServiceProvider lines leave bootstrap/providers.php
- config/chatom-broadcasting.php -> chatom.broadcasting.max_payload_bytes (env unchanged)
- Remove `chatom.modules` and calls to `Plugins::module()`; installed package providers call `Plugins::add()`. Disable discovery with `extra.laravel.dont-discover` or disable a plugin with `chatom.plugins.disabled`
- `chatom.route.enabled` (`CHATOM_ROUTES`, default true) disables REST routes for headless hosts while domain operations and commands remain available
- Enabling attachments requires a registered `MessageFileSource` (the attachments package or a custom provider); compilation otherwise reports `CAP-FILES-002` with wire error code `invalid_configuration`

#### Commands

- chatom:repair + --scan --limit --cursor (fixed cap)
- removing a module with a non-empty queue: drain it first; a job of an inactive module ends without effect
- Remove `--modules` from `php artisan chatom:install`; install each optional Composer package explicitly, then run `php artisan chatom:schema:sync` and `php artisan migrate`

#### Extension contracts

- `EventEnvelopeFactory` builds core event envelopes for packages; use `CoreStages` anchors with `StageDefinition::before()` / `after()` instead of core pipeline implementation classes
- `AgentTrigger::withInvocation()` binds the stable handler invocation key before dispatch; `MessagePipeData::parentId()` exposes the parent id before Persist (null for a top-level message)

#### Schema registry and package removal

- The schema registry records applied steps, space, connection and tables. Run `chatom:schema:sync` then migrate to adopt existing installations. Removing a package preserves its tables; `chatom:schema:status` reports them as `unregistered`. Drain its queues before removing it

<!-- generated:upgrade-map:end -->

## From 0.5 to 1.0

### Data: start from a fresh database

`1.0` replaces every earlier migration with a new schema baseline built from immutable schema steps. There is no
in-place migration of a `0.5` database. Install `1.0` into a new database (or new tables) and move the data you
need with your own export and import; the [data model](/reference/data-model) lists every table and column.

Choose the id strategy, the table prefix and the table map before the first `migrate`. They are recorded per
space, and a later change is rejected as definition drift.

### Composer packages

| 0.5 | 1.0 |
| --- | --- |
| `axiomasoft/chatom` | `axiomasoft/chatom`, plus optional feature packages `axiomasoft/chatom-{attachments,poll,voice-message,webhooks,forum}` |
| `axiomasoft/chatom-full` | Removed. Its engine is `axiomasoft/chatom` |
| `axiomasoft/chatom-delivery` | `axiomasoft/chatom-webhooks`; broadcasting is part of the core |
| `axiomasoft/chatom-attachments` | `axiomasoft/chatom-attachments` |
| `axiomasoft/chatom-presence`, `-search` | Part of `axiomasoft/chatom`; list the `presence`, `typing` and `search` groups in `chatom.route.endpoints` to expose their routes |
| `axiomasoft/chatom-push` | Removed. The core keeps the push driver contract and a null driver |
| `chatom/forum`, `chatom/poll`, `chatom/voice` | `axiomasoft/chatom-forum`, `axiomasoft/chatom-poll` and `axiomasoft/chatom-voice-message` |
| Test doubles | `axiomasoft/chatom-testkit`, a separate development package |
| npm `@chatom/vue` and siblings | `@axiomasoft/chatom` with `./vue`, `./react` and `./widget`; standalone `@axiomasoft/chatom-attachments`, `@axiomasoft/chatom-poll`, `@axiomasoft/chatom-voice-message` and `@axiomasoft/chatom-forum`; `@axiomasoft/chatom-testkit` for tests |

The platform floor is PHP 8.4 and Laravel 13.

### Names

| 0.5 | 1.0 |
| --- | --- |
| `Chatom\Contracts\Chatable` | `Chatom\Actors\Contracts\Actor` (same three methods) |
| `Chatom\Contracts\UserResolver`, config `user.resolver` / `user.model` | `Chatom\Actors\Contracts\ActorProvider`, config `actors.providers` / `actors.user_model` |
| `Chatom\Contracts\ChatAgent` | `Chatom\Agents\Contracts\Agent` and `AgentHandler`; see [Building a bot](/advanced/agents) |
| Panels: config `panels`, `default_panel`, `chatom:make-panel`, `chatom:panel:migrations` | Spaces: `spaces`, `default_space`, `chatom:make-space`, `chatom:schema:sync` |
| Participants | Members |
| `Chatom\Contracts\<Area>\…`, `Chatom\Models\…`, `Chatom\Services\…` | Module namespaces `Chatom\<Module>\{Contracts,Data,Enums,Events,Exceptions,Models}`; everything else is `Internal` |
| Config `extensions` (extension types) | Plugin nodes, declared with `PluginRegistrar::node()`; see [Writing a plugin](/advanced/plugins) |
| Config `webhooks` in `chatom.php` | `config/chatom-webhooks.php` of the webhooks package |
| Config `idempotency` | Removed. Sends deduplicate on `client_message_id`; plugin operations use receipts |

Messages and channels are written through the module interfaces (`Chatom::messages()->send(...)`); see the
[quick start](/getting-started/quick-start) for every call.

### Configuration

Republish the config (`php artisan vendor:publish --tag=chatom-config --force`) and carry your values over.
Unknown keys and out-of-range values now fail at boot, `0` no longer disables a limit, and only explicit
`unsafe_unbounded` flags lift limits.

### Behavior

- An archived channel is read-only: sends, edits, reactions and pins fail with `ChannelArchivedException`
  (REST `409 channel_archived`) until `unarchive()`. Reading, read receipts and message deletion still work.
- Role changes follow the rank owner > moderator > member > guest: a member can only lower its own role, a moderator
  acts only on lower ranks, and only an owner removes, mutes or demotes another owner.
- Mentions come only from `mention` nodes in the message document; `@name` text no longer creates a mention.
- Ids are looked up only in the spelling chatom generates (`1`, not `01`; lowercase uuid; uppercase ulid). Any other
  spelling is "not found".
- REST write endpoints reject unknown body fields with `422 validation_failed` instead of ignoring them.

### Wire formats

REST errors are RFC 9457 `application/problem+json`. Realtime and webhook payloads use CloudEvents 1.0. Webhooks
are signed with Standard Webhooks v1 headers and `whsec_` keys. History accepts only the signed `next_cursor` and
`prev_cursor`. Update clients and webhook receivers together; see [Wire versioning](/reference/wire-versioning).
