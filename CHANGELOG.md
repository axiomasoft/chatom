# Changelog

Packages start at `1.0.0` and then use independent [SemVer](docs/reference/semver-policy.md).
Release notes live with each package:

- [core](packages/core/CHANGELOG.md)
- [attachments](packages/attachments/CHANGELOG.md)
- [poll](packages/poll/CHANGELOG.md)
- [voice-message](packages/voice-message/CHANGELOG.md)
- [webhooks](packages/webhooks/CHANGELOG.md)
- [forum](packages/forum/CHANGELOG.md)
- [testkit](packages/testkit/CHANGELOG.md)

## [Unreleased]

- Optimize high-scale workloads across core, add-ons, and JS clients: add append-only V2 composite database indexes, paginate rosters by actor type, eliminate O(N) poll vote recomputation, chunk attachment sweeps and webhook delivery pruning, add Redis SCAN/MGET/Lua presence storage with channel prefix sharding, and add delivery circuit-breaking for consistently failing webhook endpoints.
- Harden JSON validation, payload bounds, soft-deleted channel authorization, tenant cursor isolation, webhook SSRF/redirect bounds, and URL/media sanitization across PHP and TypeScript renderers.
- Improve TypeScript store and client UI performance with binary-search batched history insertion, optional channel history windowing/eviction, bounded deletion tombstones, Shadow DOM focus-trap support, Vue shallow readonly reactivity, and stripped Options API in the CDN widget bundle.

- Keep first pages independent of the host request cursor across core and forum. Preserve newer edits during client reconciliation and propagate the latest channel reload result to all waiting consumers.

- Batch attachment locks, poll reads and message visibility checks. Fix webhook retry exhaustion, short voice waveforms and nested query measurements. Preserve numeric space names in the AgenTools bridge and skip duplicate owner lookups.

- A `mention` node names its actor only by `attrs.actorType` and `attrs.actorId`; the former `userId` attribute is no longer read, and a node without both is rejected (`mention_missing_actor_id`).

- Support only the current Node LTS, 26, for the TypeScript packages and tooling: `engines.node` is `>=26`, `@types/node` follows it and CI runs one Node 26 lane.

- Correct actor-scoped self-deletion, recovery projections, attachment ordering, forum unread cursors and cache-key isolation. Serialize extension actions, reconcile initial presence and finish bounded media-probe cleanup. Repair parallel server CI selection and current Larastan installation; validation evidence and review dispositions are in pull request #24.

- Recheck webhook endpoint authority after DNS/signing IO and before redirect requests. Prepare push dependencies before current membership/message checks. Fence stale JavaScript recovery/history responses and preserve complete optimistic requests across retries, including rich content and delivery options.

- Bring internal PHP 8.4 implementation code into the adopted Rector/Pint rules while preserving existing public contracts and agent refusal diagnostics.

- Add optional AgenTools PLAN2 PostgreSQL intake, assistant mapping, immutable encrypted response/delivery and source-fencing adapters. Verify installed PHP 8.5 / Laravel 13.35 / Opis 2.6 with real owner stores, native Chatom delivery, lease/CAS, restart and lost-ACK replay. The owner integration is committed in the canonical AgenTools `main`; the current transcript handoff records qualified host/cleanup behavior and the remaining Actions, full lifecycle/resource and live voice gates.

- Allow core runtime Opis JSON Schema `^2.4` and later compatible 2.x releases so the AgenTools SDK can coexist; no new runtime package or frozen artifact baseline.

- Harden the candidate AI transcript adapter after independent I1–I5 review: reserve host STT receipt keys, preserve channel-pair ACL grants in mixed batches, and attach cleanup retries to content-free native facts. Recheck broadcast/search leases before transport and serialize webhook purge against every claimable retry state.

- Add candidate AgenTools–Chatom stabilized final transcript writer and content-free delivery evidence boundary;
  keep generated/displayed/played portions separate, with explicit external owner attestation and consumption gates.


- Add candidate AgenTools–Chatom source closure watermarks, ref-only dependency invalidation and durable cleanup receipts through the existing relay. Authorized purge erases captured native proposals and companion payloads, serializes with concurrent edits, and retains content-free dedup/effect evidence. Webhooks honors native message identity in purge vetoes and erases settled payloads. External owner APIs, retention policy and host qualification remain open.

- Add the candidate AgenTools–Chatom consumer in `integrations/agentools-chatom`, with closed citation/artifact/action refs, trusted response identity and owner-authorized viewer projections. Core supplies two additive optional capabilities for shared redaction and edit guards. The text adapter uses one ref-only incoming contribution through the existing relay and strict outgoing message receipts, with current source/fence checks and uncertain delivery recovery. Component evidence uses explicit external owner contract doubles; real AgenTools stores/APIs and host activation remain pending.

- Complete the external acme-badge typed award lifecycle with receipt replay/conflict, immutable facts, registered integration events, common durable delivery and projection repair. Publish executable documentation-boundary controls, immutable-seam/delivery/HTTP limits and formal unreleased host-adapter deprecation migration notes. Existing PHP ABI and shipped identities are retained.

- **core:** Public value paths are checked as container-free. `AuditRecord::forActor` and `AgentTrigger::withInvocation` stay deprecated host adapters. First-party agent dispatch binds invocations through `AgentInvocationFactory`, and `AgentTrigger` accepts an optional precomputed key. `AuditId::generate()` is a deprecated host-only UUID mint; first-party callers use `AuditIdFactory`. Nested mixed payloads are copied before storage. See [upgrade notes](docs/upgrade.md#pure-value-factories).

- **core / forum / attachments:** Add owned typed HTTP groups, atomic collision/context/cache checks, independent core and feature HTTP opt-outs, and explicit Forum standard UI/headless profiles. Existing default routes and the global master flag retain their behavior. See [upgrade notes](docs/upgrade.md#typed-http-contributions).

- **core / companions:** Add typed contribution identities, fail-fast same-owner/cross-owner collisions and a shared model-binding namespace. Cache validation preserves constructor-free compilation. Forum audit and unconditional Persist/effects retain their behavior; webhook worker diagnostics get a separate slice. See [upgrade notes](docs/upgrade.md#typed-contribution-identities).

- **core:** The required-effect catalogue records owner, guarantee, durable intent, recovery, dedup and privacy for stages, consumers, handlers, observers and hooks. Configured broadcast, push, agents, external search and audit stay durable before commit; presence, typing, telemetry and host listeners stay explicit best effort. Webhooks keep their own ledger. See [delivery guarantees](docs/concepts/delivery-guarantees.md) and [upgrade notes](docs/upgrade.md#required-effects).

- **core:** Configured offline push defaults to durable intent, bounded membership-position fanout and current per-recipient authorization/offline checks. Add an optional idempotent driver interface without changing PushDriver or notification ABI. Explicit migration-only legacy mode and strict doctor guard the documented deployment cutover. See [upgrade notes](docs/upgrade.md#durable-offline-push).

- **core:** Opt-in durable agents commit invocation input before the message transaction completes and recover through relay polling. Semantic reply slots and streaming change journals atomically retain the first chosen content and result across retries, receipt pruning and compatible handler upgrades. Legacy host handlers remain deprecated best effort. See [upgrade notes](docs/upgrade.md#durable-agents).

- **core / forum / webhooks:** Required audit commits sanitized immutable local intent with domain mutations and retries default/cross-DB destinations by stable audit ID. Additive `AuditIntents`/`IdempotentAuditSink` preserve the synchronous legacy recorder ABI. Restricted Forum flags produce one audit intent without private notes or a moderator snapshot. See [upgrade notes](docs/upgrade.md#durable-audit).

- **core / forum:** Forum database search now commits synchronously with posts and dirty ranking markers. Explicit external search destinations use durable `core.search` deliveries, a retained Forum projection sequence and additive CAS/tombstone sink contracts; the query-only SearchDriver is unchanged. See [upgrade notes](docs/upgrade.md#durable-forum-search).

- **core / webhooks:** Persistent broadcasts capture durable intent before commit, retry through `core.broadcast` and recheck current visibility. Existing wire IDs and payload fields remain; read watermarks are actor-private. Historical hints are not replayed. See [cutover and transport requirements](docs/upgrade.md#durable-persistent-broadcasts).

- Add the stage-owned extensible integration-event SPI and ten Forum v1 fact families. The existing outbox and delivery ledger retain event identities; restricted subscribers use explicit current recipient policies. No core Forum enum cases or default private notification transport are added. See the owning package changelogs and [upgrade guide](docs/upgrade.md).

- **core:** Extend `chatom:relay` with DB-clock leases, token-fenced settlement/recovery, bounded retries, cancellation and audited same-row redrive. Tenant polling gains explicit context guards, fairness and heartbeat diagnostics; pruning retains required work. See [upgrade notes](docs/upgrade.md#durable-delivery-storage).

- **core:** Add generic durable delivery storage and typed handler declarations without changing existing Implement signatures or duplicating Webhooks deliveries. The new append-only step includes lease, cancellation and nullable fanout-progress storage. Duplicate identities require matching immutable content; legacy callback-only realtime no longer claims durable fanout. See [upgrade notes](docs/upgrade.md#durable-delivery-storage).

- **core / poll / attachments / webhooks:** Finish owner-state, snapshot hydration and purge migration. Poll actions/replays use immutable contexts and owner reads; source diagnostics report separate owner counts. External hosts retain guarded legacy adapters. See [upgrade notes](docs/upgrade.md#owner-state-and-purge-migration).

- **forum / core:** Add public Forum topic/feed/search readers with immutable views and independent host/fake consumers. HTTP shares their visibility and cursor semantics. Bounded channel snapshots supply titles without per-topic SQL. PostgreSQL relevance explicitly honors top-N limits without continuation; use recent search for full traversal.

- **forum:** Migrate runtime reads and writes to owner ports, including viewer-aware history/search/pointers and current channel-first reranking/repair. Scoped cursors reject legacy envelopes without viewer/filter bindings with `CURSOR_SCOPE_UPGRADE`; see the [upgrade guide](docs/upgrade.md#forum-owner-ports-and-pagination).

- **core / forum:** Add transaction-bound channel/message handles, typed status transitions and immutable message pipeline facts. Node-state owners receive authorized action values and replay receipts through read-only projections. See the upgrade guide for phase and lifetime rules.

- **core:** Add immutable read snapshots, bounded SQL listing/viewer/aggregate ports and child-state owner contracts. Host channel view overrides need an explicit listing adapter on channel and mention listings; see the [upgrade guide](docs/upgrade.md#read-ports-and-host-listing-policies).

- Per-package version bump, PHP/non-PHP compatibility baselines and `<slug>/vX.Y.Z` tags replace the shared release version. The generated [upgrade guide](docs/upgrade.md) covers rc → 1.0 package installation and extension contracts.

- Package checks validate each selected Composer manifest, run its suite and check its dependencies. Core dependency analysis runs through `bash scripts/deferred-checks.sh`; its validated ledger deferral expires when Forum is extracted, even if its status remains deferred.
- Signed webhooks now ship as `axiomasoft/chatom-webhooks`, which requires the PHP cURL extension.
- **voice-message:** Extracted into `axiomasoft/chatom-voice-message`; ffprobe execution and MIME detection dependencies are required by the package. Namespaces, activation and stored payloads are unchanged.
- **attachments:** Extracted into `axiomasoft/chatom-attachments`; install it with Composer for attachment upload and storage. Namespaces, routes, commands, configuration and stored locators are unchanged.
- **forum:** Extracted into `axiomasoft/chatom-forum`; install it with Composer for the forum space, topics, votes, moderation and ranking. Namespaces, plugin id, tables, routes, commands, configuration and wire format are unchanged; file attachments in forum posts need a message file provider such as `axiomasoft/chatom-attachments`.

### Added

- **core:** Pipeline effects distinguish bounded pretransaction admission (`Effects::Admission`) from business delivery after the outer commit (`Effects::Dispatch`). First-party declarations use these explicit cases; legacy `External` remains deprecated host compatibility. Required delivery still needs a durable intent before commit.
- **core:** `MessagePipeData::parentId()` exposes the parent id of a send command to pipeline stages before Persist (`null` for a top-level message).
- **core:** `AgentTrigger::withInvocation()` and `invocationKey()` expose a stable key for deduplicating external handler calls across serialized job retries. Enqueue after commit is best-effort; execution after enqueue is at-least-once, with a one-hour queue uniqueness lock.
- **core:** `chatom.route.enabled` (`CHATOM_ROUTES`, default `true`) can disable all core, plugin and optional REST routes while keeping domain operations and Artisan commands available.
- **core:** The schema registry. The new `registry` component (default space, step `2026_10_20_000001_create_schema_registry`)
  owns the `schema_registry` table, one row per applied schema step with the space id, connection, component, step,
  `depends_on` and `tables`. The generated migrations write and delete the rows, `chatom:schema:sync` adds the rows of steps
  applied before the registry existed (the steps a component retired, which old journals keep, included), and
  `chatom:schema:uninstall` and `chatom:schema:repair` keep it in step.
- **core:** `chatom:schema:status` reports the steps of a component whose package is not registered as `unregistered`
  (exit 0), taking space, connection and tables from the registry. `chatom:schema:doctor` warns with
  `SCHEMA_COMPONENT_UNREGISTERED` and no longer reports the kept tables as `unexpected-table`; its `--json` rows gain a
  `severity` (`error` or `warning`) and warnings never change the exit code.
- **core:** `chatom:schema:uninstall` refuses with `SCHEMA_UNINSTALL_DEPENDENT` while another component of the space
  that depends on the target is in the registry, registered or not.

### Removed

- **core:** `Plugins::module()`, `Plugins::activeModules()` and `Plugins::offered()`, the `chatom.modules` config key (and its `MODULE_UNKNOWN` and `MODULE_DISABLED_CONFLICT` compile errors), `Chatom\Plugins\Internal\ModuleActivation` and `PackageTestCase::MODULE_PROVIDERS`. An installed feature package registers itself through `Plugins::add()`; switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`. Replace `chatom.modules` entries in the host config with `composer require axiomasoft/chatom-<name>`.
- **core:** `chatom:install` prints the registered plugins and the `composer require axiomasoft/chatom-<name>` hint; there is no `--modules` option.

### Changed

- **core:** Sole Persist stages cannot have capability, space or channel-type filters. Plugin pretransaction I/O must declare Admission; legacy host External declarations keep their nontransactional behavior. See the pipeline migration notes in [Upgrading](docs/upgrade.md).
- **poll:** Poll is distributed as `axiomasoft/chatom-poll` (`composer require axiomasoft/chatom-poll`) with unchanged namespaces, plugin activation and database schema.

- **core:** The state `installed-inactive` of `chatom:schema:status` is replaced by `unregistered`; it no longer reads the
  `chatom.modules.offered-spaces` container key. Run `chatom:schema:sync` and `migrate` before removing a package.
- **core:** A table override (`chatom.spaces.<space>.tables`) for a logical table no compiled component has no longer
  fails the schema compile; `chatom:schema:doctor` warns with `SPACE_TABLE_OVERRIDE_UNKNOWN` instead.
- **core, webhooks, broadcasting:** **Breaking:** `EventEnvelope` is a `final readonly` value object: its properties are the
  `ENVELOPE_KEYS` and `toArray()` returns the wire array (an empty `data` is still the JSON object `{}`); it no longer reads the
  container. The static `EventEnvelope::wrap()` is removed. The new `#[Spi(kind: SpiKind::Call)]` interface
  `Chatom\Events\Contracts\EventEnvelopeFactory` has `wrap()` with the arguments of the removed method in the same order
  (`$shared` included) and returns the envelope: inject the factory and send `->toArray()`. `EventEnvelope::sharedData()`
  and the bytes on the wire are unchanged.
- **forum:** The stage `forum.mark-rerank` runs in the Project phase of `message.send` (`Effects::Db`): a new post marks its
  topic `needs_rerank` in the transaction that stores the post, so the mark is no longer lost when the process stops after the
  commit. It no longer runs for `message.delete`; the immediate rescore after a delete is the new after-commit stage
  `forum.rescore-deleted` (best effort: `forum.mark-rerank-deleted` has already marked the topic in the transaction). The stage ids
  `forum.mark-rerank`, `forum.mark-rerank-deleted`, `forum.project-search` and `forum.record-audit` are unchanged.
- **core:** The contract of `OutboxConsumer::consume()` is written down: it runs inside the transaction of the space, may only
  write rows of its own tables on the connection of the `Space` it is handed, and starts anything that must leave the
  database from `SpaceTransactions::afterCommit()`. See [Delivery guarantees](docs/concepts/delivery-guarantees.md).

## [1.0.0] - 2026-10-16

The first public release. The `1.0.0-rc.1` build was never tagged and is not covered by the compatibility promise, which
starts at `1.0.0`. Earlier `0.x` tags were never published to Packagist or npm and have no upgrade path; see [UPGRADING.md](UPGRADING.md). Requires PHP 8.4+ and Laravel 13.

### Added

- **webhooks:** Operator commands `chatom:webhooks:register`, `list`, `show`, `rotate` and `disable` manage endpoints
  without host code; they exist only while the `chatom.webhooks` module is enabled, take an explicit `--space`, and
  print a signing secret once, on `register` and `rotate` only.
- **core:** Transport-agnostic chat domain: spaces, channels (direct, group, public, custom types), members with roles
  and grants, messages with versioned documents, mentions, reactions, pins, read state and exact unread counts.
- **core:** Spaces: isolated sets of tables, models, id strategy (`uuid7`, `ulid`, `bigint`), connection and features,
  compiled once and cached (`chatom:optimize`, `chatom:clear`).
- **core:** Operations run as declared pipeline stages in fixed phases (prepare, authorize, validate, lock,
  reauthorize, persist, project, record, after-commit) inside one transaction; side effects run after commit through
  a transactional outbox; idempotent sends by client message id.
- **core:** Schema built from immutable, versioned schema steps per space: `chatom:schema:sync`, `status`, `doctor`,
  `repair` and `uninstall`; drift between the recorded and the configured definitions is a compile error.
- **core:** Archived channels are read-only for content: sends, edits, reactions and pins fail with
  `409 channel_archived` (`ChannelArchivedException`); reading, read receipts, message deletion and unarchive stay open.
- **core:** Plugin SPI: one compiled plugin graph (`Plugins`, `PluginManifest`, `PluginRegistrar`), versioned document
  nodes with codecs and upgraders, plugin operations, capabilities, health checks and `chatom.plugins.disabled`.
- **core:** HTTP API with RFC 9457 `application/problem+json` errors, signed history cursors and
  `GET /messages/{message}` for hydration; generated OpenAPI and AsyncAPI contracts and TypeScript wire types.
- **core:** Realtime and webhook payloads as CloudEvents 1.0 with typed actor roles, stable event identity, revision
  and position attributes.
- **core:** Agents (bots) as channel members, `chatom:doctor`, `chatom:about`, the Laravel `about` section and Laravel
  Boost guidelines.
- **attachments, voice-message, poll, forum, search, presence:** first-party plugins on the public core contracts.
  The forum adds Q&A topics, threaded answers, votes, accepted answers, moderation, subscriptions and read tracking.
- **webhooks:** Standard Webhooks v1 signatures with `whsec_` keys and rotation grace, egress profiles with DNS
  pinning, redirect re-checks and private-network denial, a relay and redrive commands.
- **broadcasting:** Laravel broadcasting driver with a payload budget (`chatom.broadcasting.max_payload_bytes`).
- **testkit:** `PackageTestCase`, test actors, isolated spaces and contract tests for plugin authors.
- **js:** `@axiomasoft/chatom` client and companion npm packages with unknown-event tolerance and gap recovery.

### Changed

- **core, broadcasting, presence, search:** **Breaking (packaging):** `axiomasoft/chatom-broadcasting`,
  `axiomasoft/chatom-presence` and `axiomasoft/chatom-search` are removed; their code lives in `axiomasoft/chatom`
  (`Chatom\Broadcasting\*`, `Chatom\Presence\*`, `Chatom\Search\*`, namespaces and plugin ids unchanged).
  `BroadcastingServiceProvider`, `PresenceServiceProvider` and `SearchServiceProvider` are retired: delete them from
  `bootstrap/providers.php`; `ChatomServiceProvider` registers the echo and redis broadcast drivers, the cache and redis
  presence stores and the database search driver itself, and the host still picks one by name in `chatom.drivers.*`.
  `BroadcastingPlugin`, `PresencePlugin` and `SearchPlugin` moved to `Chatom\<Zone>\Internal\` and are no longer
  public. The adapters are never the default driver: a host that relied on the installed package to select
  `cache` presence or `database` search now sets `CHATOM_PRESENCE=cache` and `CHATOM_SEARCH=database`
  (`chatom.drivers.*`), otherwise presence stays `array` and search `null`. `axiomasoft/chatom-full` no longer requires
  the three packages.
- **core, testkit:** **Breaking (packaging):** the metapackage `axiomasoft/chatom-full` is removed; require
  `axiomasoft/chatom` and list the modules you use in `chatom.modules`. `packages/` holds only `core` and `testkit`;
  `axiomasoft/chatom-testkit` no longer suggests module packages, and its viewer-projection fixtures moved to the
  core and poll test support directories.
- **core, attachments, voice-message, poll, webhooks, forum:** **Upgrade order:** jobs of a module keep only the space
  and a row id, and a job of a module that is not in `chatom.modules` ends without an effect while its state stays in
  the module's table. Before you remove a companion package whose jobs may still be queued, either keep the module
  listed in `chatom.modules` after the upgrade or drain its queue first (`queue:work --stop-when-empty`).
- **core:** **Breaking (routes):** the presence heartbeat and online, typing and search routes (`chatom.presence.*`,
  `chatom.typing.*`, `chatom.channels.search`; URIs and names unchanged) are no longer registered by installing a
  package. List the groups you expose in the new `chatom.route.endpoints` (`presence`, `typing`, `search`; default
  none) and rebuild `route:cache`. An unknown group is a configuration error. Their JSON schemas belong to core now:
  `urn:chatom:schema:presence:json-schema/{online,requests/presence-heartbeat,requests/typing-start,requests/typing-stop}`
  → `urn:chatom:schema:core:json-schema/…` (bodies unchanged); update a client that resolves the old `$id`.
- **core, poll:** **Breaking (packaging):** `axiomasoft/chatom-poll` is removed; its code lives in `axiomasoft/chatom`
  (`Chatom\Poll\*`, plugin id `chatom.poll`, tables, migrations and `PollServiceProvider` unchanged). Remove
  `axiomasoft/chatom-poll` from `composer.json`; the module stays inactive until `chatom.poll` is listed in
  `chatom.modules`. The npm package moves to `@axiomasoft/chatom/poll/*` (see the npm entry below).
- **core, voice-message:** **Breaking (packaging):** `axiomasoft/chatom-voice-message` is removed; its code lives in
  `axiomasoft/chatom` (`Chatom\VoiceMessage\*`, plugin id `chatom.voice-message`, config `chatom-voice-message` and its
  publish tag `chatom-voice-message-config`, and `VoiceMessageServiceProvider` unchanged). Remove
  `axiomasoft/chatom-voice-message` from `composer.json`; the module stays inactive until `chatom.voice-message` is
  listed in `chatom.modules`, and it needs the `symfony/process` and `ext-fileinfo` suggestions of the engine. The npm
  package moves to `@axiomasoft/chatom/voice-message/*` (see the npm entry below).
- **core, attachments:** **Breaking (packaging):** `axiomasoft/chatom-attachments` is removed; its code lives in
  `axiomasoft/chatom` (`Chatom\Attachments\*`, plugin id `chatom.attachments`, table `chatom_attachments`, config
  `chatom-attachments` and its publish tag `chatom-attachments-config`, route `chatom.channels.attachments`, command
  `chatom:attachments:sweep` and `AttachmentsServiceProvider` unchanged). Remove `axiomasoft/chatom-attachments` from
  `composer.json`; the module stays inactive until `chatom.attachments` is listed in `chatom.modules`, and it needs the
  `ext-fileinfo` and `ext-ctype` suggestions of the engine. `axiomasoft/chatom-forum` no longer requires the attachments
  package. The npm package moves to `@axiomasoft/chatom/attachments*` (see the npm entries below).
- **core, webhooks:** **Breaking (packaging):** `axiomasoft/chatom-webhooks` is removed; its code lives in
  `axiomasoft/chatom` (`Chatom\Webhooks\*`, plugin id `chatom.webhooks`, tables `chatom_webhook_endpoints` and
  `chatom_webhook_deliveries`, config `chatom-webhooks` and its publish tag `chatom-webhooks-config`, commands
  `chatom:webhooks:{retry,redrive,egress-profile}` and `WebhooksServiceProvider` unchanged). Remove
  `axiomasoft/chatom-webhooks` from `composer.json`; the module stays inactive until `chatom.webhooks` is listed in
  `chatom.modules`, and it needs the `ext-curl` suggestion of the engine. `axiomasoft/chatom-full` now installs the engine
  alone.
- **core, forum:** **Breaking (packaging):** `axiomasoft/chatom-forum` is removed; its code lives in
  `axiomasoft/chatom` (`Chatom\Forum\*`, plugin id `chatom.forum`, the `forum_*` tables of its own space, config
  `chatom-forum` and its publish tag `chatom-forum-config`, the 18 `chatom.forum.*` routes, the command
  `chatom:forum:rerank` and `ForumServiceProvider` unchanged). Remove `axiomasoft/chatom-forum` from `composer.json`;
  the module stays inactive until `chatom.forum` is listed in `chatom.modules` next to `chatom.attachments`. The npm
  package moves to `@axiomasoft/chatom/forum` (see the npm entry below).
- **core, poll, voice-message, forum, js:** **Breaking (packaging):** `@axiomasoft/chatom-poll`,
  `@axiomasoft/chatom-voice-message` and `@axiomasoft/chatom-forum` are removed; one npm package `@axiomasoft/chatom`
  builds all subpaths. Replace the imports (the exported names, CSS and peer dependencies are unchanged; `vue`, `react`
  and `react-dom` stay optional peers, forum has no React entry):
  `@axiomasoft/chatom-poll/{vue,react}` and their `style.css` → `@axiomasoft/chatom/poll/{vue,react}`;
  `@axiomasoft/chatom-voice-message/{vue,react}` → `@axiomasoft/chatom/voice-message/{vue,react}`;
  `@axiomasoft/chatom-forum` → `@axiomasoft/chatom/forum`, `@axiomasoft/chatom-forum/vue` (and `/vue/style.css`) →
  `@axiomasoft/chatom/forum/vue`. Remove the three packages from `package.json`.
- **core, attachments, js:** **Breaking (packaging):** `@axiomasoft/chatom-attachments` is removed and attachments are
  no longer part of the core UI. `@axiomasoft/chatom-attachments/{vue,react}` and their `style.css` →
  `@axiomasoft/chatom/attachments/{vue,react}` (same `attachments()` factory, `ImageRenderer` and CSS).
  `client.attachments.upload(channelId, file, options)` → `createAttachmentsClient(client).upload(channelId, file,
  options)` from `@axiomasoft/chatom/attachments`; `UploadAttachmentOptions` moves with it and `ChatomClient` gains the
  read-only `context` (transport) that module clients build on. The Vue `useAttachments` composable (with
  `UseAttachments` and `StagedAttachment`) and `MessageAttachments` move to `@axiomasoft/chatom/attachments/vue`; the
  `MessageAttachments` key of `provideComponents` is gone. The core message row and composer render the file list and
  the file picker through two renderer slots (`chatom.attachments.files`, `chatom.attachments.input`) that
  `attachments()` fills: install the factory (`createChatom({ plugins: [attachments()] })`), otherwise the composer is
  text-only and a message shows no file list. `<chatom-widget>` imports no module and takes the explicit list as its
  new JS option `plugins`. Remove `@axiomasoft/chatom-attachments` from `package.json`.
- **core:** **Breaking (config):** `config/chatom-broadcasting.php` and its publish tag `chatom-broadcasting-config` are
  retired; the payload budget is `chatom.broadcasting.max_payload_bytes` (env `CHATOM_BROADCAST_MAX_PAYLOAD_BYTES`
  unchanged). A published `config/chatom-broadcasting.php` is no longer read and not reported: move its value into
  `chatom.broadcasting.max_payload_bytes` (or the env variable), delete the file, then clear `config:cache`. `illuminate/redis` is a `suggest` of the engine.
- **core, js:** `Chatom\Http\Enums\EndpointGroup` and `RouteSettings::$endpoints` added; the generated TypeScript wire
  types of the presence endpoints (`Online`, `PresenceHeartbeatInput`, `TypingStartInput`, `TypingStopInput`) are now
  part of `@axiomasoft/chatom`. The composed OpenAPI components of these endpoints are named `core__*`.
- **core:** **Breaking behavior:** a thread parent (`parent_id`) is accepted only when both the channel type and the
  space enable `threads`; otherwise the send fails with `422 message_rejected`, reason `threads_disabled`. A reply now
  stores `thread_root_id`, the top-level message of its thread; `chatom:repair PRJ-THREAD-ROOT` fills it for replies
  stored before. `reply_to_id` does not depend on threads.
- **core, forum, presence, search, attachments:** **Breaking REST behavior:** a channel the caller may not view — and
  every message, pin, reaction, node action, read state, presence, search, attachment, forum topic, post or flag in
  it — now answers `404` with the same Problem Details body as a resource that does not exist (`channel_not_found`,
  `message_not_found`), also when the id names a channel of another space. A visible channel whose action the caller
  lacks still answers `403`. Clients that branched on `403 not_a_member` for a channel they are not in now get `404`.
  Recovery keeps its `200` `clear` answer; its `reason` is `not_found` for a channel the caller may not view, as for a
  missing one (a former member of a private channel gets `not_found` instead of `not_member`). Listings follow the same
  rule: `GET channels`, `GET mentions`, the forum topic feed and `GET forum/search` list only channels the caller may
  view (an active seat in a channel that is not deleted, narrowed further by a space policy that overrides `view`);
  `GET mentions`, a channel's pins, recovery's pins and channel search omit deleted, pending and hidden messages, as
  history does; recovery keeps such a message only as a tombstone (`visible: false`, no body, content, `extra_data` or
  `client_message_id`). A pending or hidden message answers every message route — edit, delete, reactions, pin, node
  action, forum vote — with the `404 message_not_found` of a missing one, also to its author; forum flag, hide and
  restore still resolve it for a moderator of its channel (a member who cannot moderate restoring a hidden post gets
  `404` instead of `403`). Forum post numbers (`latest_post_number`, `unread_count`, read watermarks) count only posts
  that are not pending or hidden, and a pending or hidden post is refused as a read target or an accepted answer like
  a post of another topic.
  Channel search in a non-default space answers only from that space (the database driver searches the default
  space). Accepting a post of another topic as an answer now answers `404 message_not_found` like an unknown id (was
  `422`).
  The forum topic payload no longer names a post the viewer may not see: `first_message_id` and
  `accepted_message_id` (with `accepted_at` and `accepted_by`) are `null` while that post is deleted, or pending or
  hidden for a viewer who cannot moderate the topic channel (a moderator still sees them; nothing stored changes, so a
  restore brings them back). `top_score` and `hot_score` count only visible posts — the reply count and the vote sum
  skip deleted, pending and hidden posts, and a withheld accepted answer earns no bonus; hiding, restoring and
  deleting a post now rescore the topic at once, in the same operation, so a score never counts a post no reader is
  shown (was: only flagged for the next rerank).
  `GET forum/search?solved=` treats a topic whose accepted post is deleted, pending or hidden as unsolved.
  Every read follows one rule, the new SPI class `Chatom\Messages\MessageVisibility` (`stream()`, `forViewer()`,
  `constrain()`, `shows()`): `GET forum/search` no longer returns a deleted post whose search document remains, the
  moderator flag queue (`GET forum/topics/{slug}/flags`) omits flags of deleted posts, and resolving the flag of a
  pending or hidden post answers a caller who cannot moderate its channel with the `404` of a missing flag (was `403`).
  `ResolvesChatomHttp::visibleMessageOrFail()` takes `bool $moderation` instead of a `?Closure $seesWithheld`; a
  moderator is a member granted `delete_any_message` on the channel.
  `Chatom\Testkit\Contracts\HandlerContractTestCase::test_unauthorized_writes_nothing()` expects `403` for a refused
  caller who can view the channel and `404` for one who cannot (`unauthorizedCallerCanViewChannel()`, default `true`).
- **core:** **Breaking behavior:** a pending or hidden message is no target of a content operation through any entry
  point, the PHP API included: `Messages::edit()` fails with `MessageNotFoundException`, `Reactions::add()`/`remove()`,
  `Pins::pin()`/`unpin()` and `Documents::act()` are refused, so no body, reaction or node state of a withheld
  message fans out to the channel or the outbox. The check is repeated on the locked row, so a hide committed while a
  request is in flight holds. Deleting a withheld message stays possible.
- **core:** **Breaking behavior:** a new reply or thread parent must name a message the sender is shown: a deleted
  message (for everyone) and a pending or hidden one (for everyone but a moderator of the channel) are refused with
  `422 message_rejected`, reason `reply_to_invalid` / `parent_invalid`, exactly like a missing id (was: accepted, which
  told a member that a withheld message with a guessed id exists). Replies already stored keep their links.
- **core, forum:** Operations may run inside a transaction the host opened. Reauthorize and an idempotent replay
  decide on rows read as committed now (a locking read of the seat, the message and the channel), never on an older
  snapshot of that transaction (MySQL `REPEATABLE READ`): a revoke, mute, demotion, hide or delete committed after the
  host's first read is honoured. A node action replay of a message hidden or deleted since answers like a missing
  node. Forum flag resolution re-reads the post under lock: the flag of a post deleted since answers like a missing
  flag. Marking a channel read takes the channel row shared before the member's seat and the target message, so a
  member's read mark and an edit, delete or reaction on the same message cannot deadlock.
- **search:** A channel search page is filled from visible hits even when an external index ranks more withheld hits
  than `pagination.max_limit` first: the driver is asked again for more until it has no more (up to eight times the
  maximum per request).
- **forum, core:** **Breaking:** the forum space no longer declares a file model or the `attachments` feature, and
  `Chatom\Forum\Internal\Models\ForumAttachment` is gone. A forum with files now binds a per-space model of its own:
  `php artisan chatom:make-space forum --entities-only` scaffolds the missing models, `chatom-forum.models`
  (`['attachment' => App\Chatom\Models\ForumAttachment::class]`) binds it and `chatom-forum.features`
  (`['attachments' => true]`) switches files on; files switched on without a model fail at compile time
  (`CAP-ATT-001`). Rows in `chatom_forum_attachments` are not touched, but until a model is bound a forum post that still
  has such rows cannot be purged (`attachment_purge_blocked`) and `chatom:attachments:sweep` skips the forum space. New config keys `chatom-forum.models` and
  `chatom-forum.features`; new option `chatom:make-space --entities-only`.
- **core, attachments:** **Breaking:** the files of a message are core vocabulary. `Chatom\Storage\Enums\MediaKind`
  (`image`, `document`, `voice`, `video`; the stored `attachments.type` values are unchanged) replaces
  `Chatom\Attachments\Enums\AttachmentType`, `Chatom\Storage\Data\FileReference` and
  `Chatom\Storage\Contracts\MessageFileSource` are new, `Capability::Attachments` is a core case, and
  `PluginRegistrar::messageFiles()` registers the one provider of message files (a second one is a compile error).
  `MessageView::$attachments` is `list<FileReference>|null` (`null` while the capability is off or no plugin provides
  files); the attachments module provides it with `AttachmentFileSource`. The dynamic relation `Message::attachments`
  is gone: read files from `MessageView::$attachments` (it replaces `MessageView::$contributions['attachments']`), or query the space's attachment model. The wire `attachments` items keep
  `type`, `url`, `size_bytes`, `name`, `meta` and gain `index`. A message with `attachments` and no provider fails with
  `CapabilityAbsentException` (capability `attachments`).
- **core, attachments, voice-message, testkit:** **Breaking:** upload probing is per kind. `Chatom\Storage\Contracts\MediaProbe`
  and `MediaProbeResult` are new and `PluginRegistrar::mediaProbe(MediaKind, class)` registers the one probe of a kind
  (a second one is a compile error, the last never wins). `Chatom\Attachments\Contracts\AttachmentProbe` and
  `NullAttachmentProbe` are removed; `AttachmentData::$type` is a `MediaKind`. voice-message registers
  `FfprobeMediaProbe` for `MediaKind::Voice` (was `FfprobeAttachmentProbe`; `Testing\FakeAttachmentProbe` is now
  `Testing\FakeMediaProbe`) and no longer requires the attachments plugin. `Chatom\Testkit\StagedAttachment` moved to
  `Chatom\Attachments\Testing\StagedAttachment`; testkit no longer suggests the attachments package.
- **core:** **Breaking:** `#[Spi]` takes a `Chatom\Attributes\SpiKind` (`Call`, `Implement`); the string constants
  `Spi::CALL` and `Spi::IMPLEMENT` are removed. The wire values (`call`, `implement`) are unchanged. `SpiKind` itself is
  `#[Api]`.
- **core, all packages:** **Breaking:** `PluginManifest(id, resourceRoot, databases)` replaces `(id, package, requires, optional,
  databases)`. A plugin names no other plugin (what it needs from a sibling it asks as a capability), the plugins of a graph
  are ordered by id, and the codes `PLUGIN_REQUIRES_MISSING`, `PLUGIN_REQUIRES_DISABLED`, `PLUGIN_CYCLE`,
  `PLUGIN_INVALID_PACKAGE`, `PLUGIN_SELF_REFERENCE` and `PLUGIN_REQUIRES_OPTIONAL` are gone; a relative or `..` resource root is
  `PLUGIN_INVALID_RESOURCE_ROOT`. Contracts, schemas and event schemas are found through `resourceRoot`, never through the
  Composer package name (`InstalledVersions::getInstallPath()` is no longer used). `mariadb` is no longer an accepted
  `databases` value.
- **core, broadcasting, presence, search, attachments, testkit:** **Breaking:** drivers are registered by kind.
  `PluginRegistrar::driver(Chatom\Plugins\Enums\DriverKind $kind, ...)` replaces the string type;
  `Chatom\Storage\Contracts\DriverFactory` moved to `Chatom\Plugins\Contracts\DriverFactory` and
  `make(Container, DriverKind, string $name)` receives the kind. The same kind and name from two plugins, or twice from one, is
  a compile error; a factory that returns the port of another kind fails with `StorageDriverUnavailableException`.
- **core, attachments, poll, webhooks, forum:** **Breaking:** `Chatom\Support\Models\Concerns\HasChatomKey` and
  `ResolvesConfiguredModel` moved to `Chatom\Spaces\Models\Concerns` (no alias).
- **core, attachments, voice-message, poll, forum, webhooks, testkit:** **Breaking:** the distribution modules are explicit.
  A module runs only when its plugin id is in `chatom.modules` (default `[]`): `Plugins::module($app, $plugin)` replaces
  `Plugins::add()` in the providers of attachments, voice-message, poll, forum and webhooks, and an unlisted module
  registers no config, binding, route, command, listener, migration path or publish. `MODULE_UNKNOWN` and
  `MODULE_DISABLED_CONFLICT` are compile errors. `chatom-webhooks.enabled` is retired (leave the module out of
  `chatom.modules`), webhooks gain the per-space capability `webhooks` (on by default), and `SchemaSpace::feature(string)` is the
  space feature a component reads in `appliesTo()`. The steps of an installed module that is not enabled show as
  `installed-inactive` in `chatom:schema:status`, are never dropped, and fail with `SchemaStateException::componentUnavailable()`
  when run. `PackageTestCase` lists the modules of its providers in `chatom.modules`.
- **core, attachments, forum, webhooks, testkit:** **Breaking:** message rejections are typed.
  `new MessageRejectedException(RejectionReason $reason, string $message = '')` replaces the free string and `reason()` returns
  the `Chatom\Messages\Contracts\RejectionReason`; read the machine string with `reason()->code()`. The core reasons are the
  cases of `Chatom\Messages\Enums\RejectionCode`, spelled exactly as before (the `reason` of a `422 message_rejected` body is
  unchanged, `content_invalid:<detail>` included). A plugin declares its own string-backed enum implementing `RejectionReason`
  whose codes start with its plugin id (`acme.badge.empty`); a code without the prefix of an enabled plugin, or one equal to a
  core reason, is a `PipelineViolationException` (`REJECTION_REASON_UNREGISTERED`) in a stage and a `500 internal_error`
  elsewhere, never a rejection.
- **core, forum:** operation locks follow one order: rows shared by many channels (forum categories and tags), the channel
  row, the operation's target rows, seats last; `LockOrderTest` checks it for every registered operation. Reauthorize and a
  receipt replay run in a decision frame: every seat read there — by a stage, a space policy or the `Authorizer` — locks the
  seat once and decides on it as committed now (unchanged behavior, now explicit; a locked seat read outside a frame is a
  `LogicException`). A plugin operation on a channel locks the channel row in its Reauthorize stage before it asks the
  `Authorizer`. Forum hide and restore rescore the topic from vote stats read with a lock, so a vote committed after a host
  transaction began is no longer left out of the stored score.
- **core, forum:** `core.lock-message` (edit, delete) also puts the public fact `Chatom\Operations\Data\MessageTransition` with the
  rows it locked, so a module's Project stage knows the target channel and message inside the transaction. Forum marks the
  topic of a deleted post `needs_rerank` in the delete's own transaction (`forum.mark-rerank-deleted`); the rescore after the
  commit stays and clears the mark, and a rescore that fails leaves the topic for the next `chatom:forum:rerank`.
- **core:** **Breaking:** `CompileContext::$unsafePipelineReplacements` is removed (chatom's own test overrides are an internal
  compile input), and `OutboxWriter::completeLocked()` is `@internal` (the core outbox relay calls it).
- **core, search, forum, attachments:** **Breaking:** `MessageContributor` loses `eagerLoads()`, `viewFields()` and `resourceFields()` and
  gains `hydrate(Space, list<Message>)`: core calls it once per space and page with the messages whose content is shown, and the
  contributor returns `messageId => its fields` (no relation on a core model; a field named like a core field is refused, and a
  contributor `key()` that is one fails the plugin graph compile). `SearchDriver` loses `indexMessage()` and `deleteMessage()`;
  `search(SearchQuery): SearchResult` takes a `SpaceId`, a channel id, the text, a limit and a cursor and returns ids with the
  next cursor (`SearchQuery` and `SearchResult` are `#[Spi(kind: SpiKind::Call)]`: drivers and their callers use them, hosts
  do not). Core reads the ids back in the space of the channel and shows only what `MessageVisibility::forViewer()` allows (a
  moderator also finds withheld messages, nobody a deleted one), so an id of another space or a stale index entry reveals
  nothing; one search examines at most 8 times the maximum page size, past it the page is shorter. Forum search shows a
  moderator the withheld posts of the topic channels they moderate.
- **core, webhooks, forum, broadcasting:** **Breaking:** event privacy is a property of the family schema. `EventFamily` loses `bool $webhook` and
  gains `viewerFields` (and `shared()`); `EventEnvelope::VIEWER_KEYS` is removed and `EventEnvelope::sharedData(EventFamily, array)` drops the
  viewer fields of the family from a shared copy. A shared envelope that still carries one fails closed instead of being stripped. Webhook
  endpoints subscribe only to shared families: `WebhookEvent` lists the shared core families and `RegisterWebhookEndpoint::$events` also takes
  the wire key of a shared plugin family from the event catalog. New shared core facts `message.hidden` and `message.restored` (ids, status,
  revision and position, no content, no actor) are published to the channel and to webhooks when forum hides or restores a post. A message
  the stream withholds at send (pending) is not staged for webhooks, not published, does not notify offline members and triggers no agent.
- **core, attachments, forum, voice-message:** **Breaking wire:** a message carries `thread_root_id` (the top-level message of its thread, `null` outside
  one) in `MessageView::$threadRoot`, `MessageResource`, the `message` schema and the TypeScript `Message`. The error-code schema of core lists only core
  codes; `attachments.*`, `forum.space_misconfigured` and `voice_message.probe_unavailable` are declared by their owner packages and
  `composer generate:error-codes` composes `docs/reference/contracts/error-codes.json`; `Problem.code` accepts either. A deleted, pending or hidden row of a
  recovery snapshot is a tombstone: its sender, kind, type, edit time, silence and references are `null` (as its content already was). A channel's
  `last_message_id`/`last_message_at` are the latest message the stream shows: hiding, restoring or deleting a message recomputes them in the same transaction.
- **core, testkit, js:** **Breaking:** one target — an `ActorRef` — everywhere an actor is named. Members are added by `member: {type, id}` (`channels.members.store`) and
  `members` (`channels.store`); `user_id`, `member_ids` and a bare `{member}` in the path stay as the shorthand of the default actor type `user`, `type:id` names any
  other. A `mention` node carries `attrs.actorType` and `attrs.actorId`; a node with `userId` alone is read as a mention of a `user` (never of a configured default
  type) and is not rewritten. `MentionTrigger` triggers on the structured mention of the agent instead of matching `@type:id` in the text; the text match is the
  explicit opt-in `Agents\Triggers\TextMentionTrigger` (whole token, not in code or a quote). The mention callbacks of Vue and React (`mention-click`,
  `onMentionClick`) pass the `ActorRef`, `MentionResolver::idFor` is `actorFor` returning an `ActorRef`, and `mentionActor(attrs)` resolves a node in the same way as the server.
- **core, broadcasting, presence, js:** **Breaking:** realtime is addressed within its space. `BroadcastDriver::toChannel()` and `toPresence()` take the
  `SpaceId` first, `toUser()` takes an `ActorRef`; `PushDriver::send(ActorRef, …)` and `sendBulk(list<ActorRef>, …)` keep the actor type of each recipient.
  Channel names come from the new replaceable `Realtime\Contracts\ChannelNamer`: the default space keeps `chatom.channel.{id}` and
  `chatom.user.{type}:{id}` byte for byte, any other space publishes on `chatom.space.{space}.channel.{id}` (presence alike), so channel `1` of two spaces
  no longer shares a realtime channel — authorize the new pattern in `routes/channels.php`. A name segment outside `[A-Za-z0-9_:@-]` is written as `~` +
  unpadded base64url (Laravel matches a channel parameter as `[^.]+`); uuid7, ulid, bigint ids and `type:id` are unchanged. JS mirrors the namer:
  `channelName(channelId, space?)`, `userChannelName(actor)`, and a chat created with `space` subscribes to the channels of that space. Offline push
  now checks the same `online:{type}:{id}` heartbeat as presence.
- **core, webhooks, js:** **Breaking:** tenancy-neutral seams. `chatom.tenancy.context` binds a `Spaces\Contracts\TenantContext` that reports the tenant the
  host's tenancy library (stancl, spatie or its own) has initialized (`Spaces\Data\TenantKey`, default `NullTenantContext`: no tenancy), and
  `chatom.http.space_selector` a `Spaces\Contracts\SpaceSelector` that picks the space of a request (default `InputSpaceSelector`: the `space` input; an
  unknown id still answers `404 unknown_space`). Inside a tenant, cache, lock and rate-limit keys become `chatom:{ns}:{tenant}:{digest}:{space}:…`
  (`central` outside one) and the online heartbeat `chatom:online:{tenant}:{type}:{id}`, so typing, slow mode and presence state reset once on upgrade;
  realtime channel names gain the prefix `chatom.tenant.{tenant}.` (unchanged without tenancy; JS `channelName(channelId, space?, tenant?)`,
  `userChannelName(actor, tenant?)`, `createChatomChat({ tenant })`). Queued chatom jobs keep the tenant they were dispatched in (`Spaces\Concerns\CapturesTenantContext`, usable by
  plugin jobs) and fail with `Spaces\Exceptions\TenantContextMismatchException` (`stale_scope`) before reading anything when they run in another tenant
  or without theirs; `DeliverWebhook` no longer uses `SerializesModels`. `chatom:about` and `chatom:doctor` show the current tenant. Recipes:
  [Tenancy](docs/advanced/tenancy.md).
- **core, webhooks:** **Breaking:** webhook secrets and the outbox drain are scoped to the space and owned by core.
  `WebhookSecretStore::current/previous/rotate` take `(SpaceId, WebhookEndpointId, …)`, so an endpoint id that two spaces share can no longer
  resolve to the secret of the other one (an unknown pair throws `UnknownWebhookEndpointException`); `DeliverWebhook` carries a `SpaceId`.
  `EndpointAudience::create`, `disable` and `revoke` run in the space transaction with an audit record (`disable` and `revoke` now bump the endpoint
  revision, like every other lifecycle change), and an arch test closes the registry of model writers. `Chatom\Outbox\OutboxRelay` is no longer
  supported API (it moved to `Outbox\Internal`). `chatom:relay` is a core command that only drains the outbox and completes open intents —
  a host without webhooks no longer leaves intents open; schedule it and `chatom:webhooks:retry` (re-dispatches due delivery retries, `--limit`).
  `chatom:redrive` is now `chatom:webhooks:redrive` (same options).
- **core:** `chatom:repair <projection> --scan [--limit] [--cursor]` lists one bounded, write-free page of the ids a projection covers
  (keyset order, pinned to the high-water mark of the first page, at most 500 per page) with the manifest and digest of a dry run; apply
  stays an explicit `--id` list with that digest and `--scan --apply` is refused. New optional rebuilder capability
  `Repair\Contracts\EnumeratesProjectionTargets::scan(Space, RepairScope, int, ?string): Repair\Data\ScanPage` (`PRJ-THREAD-ROOT` implements
  it); a rebuilder without it answers the new error code `repair_scan_unsupported`.
- **core:** **Breaking:** the stored source pointer of an extension node is a morph alias. `ExtensionChildWriter` (nodes with the `reference` or `both` policy) and
  the `extension-node` schema accept only `source.type` matching `^[a-z][a-z0-9_.:-]{0,63}$`; a class name is refused with `validation_failed` and nothing is
  written. Rows stored with a class name keep reading, an edit that carries the stored value unchanged is accepted, they are never rewritten, and
  `chatom:doctor` counts them in the new `DOC-STORED` slice (`DOC-STORED-001`). The architecture gate for `MessageVisibility` now also catches a relation read as a
  property (`$pin->message`), raw SQL on a messages table and a lookup through a property of another name; the testkit gets a green `HandlerContractTestCase`
  fixture for a refusal in a channel the caller can view (403).

### Fixed

- **core:** The `axiomasoft/chatom` archive no longer ships the modules' tests and JS sources (`modules/*/tests`,
  `modules/*/js`), `vite.aliases.ts`, `infection.json5` or the BC-check config; every module's `src`, `config`,
  `database`, `routes` and `resources` still ship.
- **core:** `php artisan optimize` (and `chatom:optimize`) on a host whose config is already cached compiles the
  definitions cache in a fresh application, as `config:cache` and `route:cache` do: after a change of `chatom.modules`
  the cache was written for the previous config, never matched its fingerprint and was recompiled at every boot.
- **core:** The outbox row key follows the id strategy of the space: a send in a `bigint` space no longer fails on a
  uuid written into the auto-increment `outbox.id`, and a `ulid` space gets a ulid. `event_id` stays the identity of
  the event.
- **attachments:** A space with tables of its own that binds no attachment model of its own no longer stores its files
  in the default space's `chatom_attachments`: the `attachments` capability is absent there and a send with files is
  refused with `attachments.disabled`. Bind a per-space model with `chatom:make-space <space> --entities-only` to keep
  files in the space.
- **attachments:** Files can be sent in a `bigint` space: the staged upload's channel and message ids are compared as
  strings, so an integer column no longer rejects every file with `attachment_not_validated`.
- **core:** Reading or sending a message with nodes in a `bigint` space no longer fails with a type error on the
  integer message key (`MessageExtensionResolver`, `ViewerProjection`).
- **webhooks:** Endpoints and deliveries follow the id strategy of their space: a `bigint` space stores deliveries under
  auto-increment ids and finds its endpoints' signing secrets; a delivery job queued while the module ran ends without
  an effect when `chatom.webhooks` is no longer in `chatom.modules`, and the delivery stays pending for the retry.

### Security

- Lookups by channel, message, forum flag, forum category and tag, and webhook endpoint id accept only the canonical
  spelling of a key of the space's id strategy, so `01` or `1abc` never resolve to row `1`, an uppercase uuid or a
  lowercase ulid is a miss on every driver, and a malformed id is a miss instead of a PostgreSQL type error.
- Member management follows the role ranks owner > moderator > member > guest: nobody raises their own role, the
  `add_members` grant seats at most a member, and a non-owner changes, removes or mutes only seats ranked below its own.
- A reply or thread parent must be a message of the same channel that the sender is shown (`reply_to_invalid`,
  `parent_invalid`).
- **forum:** On MySQL, a taxonomy category or tag cannot be its own parent: `BEFORE INSERT`/`UPDATE` triggers restore
  the guard the pre-V1 migrations had (PostgreSQL keeps its `CHECK` constraint and cycle trigger).
- Attachment uploads require the `SendMessage` grant before any staging row or file is written; voice probing reads
  only regular files from the upload or system temporary directory.
- Webhook egress denies private, NAT64 (`64:ff9b::/96`, `64:ff9b:1::/48`) and 6to4 (`2002::/16`) targets unless a
  configured egress profile allows them.
- **Breaking default:** webhook deliveries no longer follow redirects. `chatom-webhooks.max_redirects`
  (`CHATOM_WEBHOOK_MAX_REDIRECTS`) now defaults to `0` instead of `3`; a `301`, `302` or `303` is never followed, so a
  signed body is not replayed elsewhere. A value above `0` follows only `307` and `308` to the same origin (scheme,
  host and port, no `https` to `http` downgrade), each hop through the egress and DNS-pin check; the delivery is
  suppressed as `redirect_denied` or `redirect_limit` otherwise. Hosts that relied on redirects point the endpoint at
  the final URL or opt in with a limit above `0`.
