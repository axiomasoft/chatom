# Changelog

All notable changes to `axiomasoft/chatom` are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to [Semantic Versioning](https://semver.org/).

## [1.0.0] - Unreleased

- Added the optional `PackmanTenantContext` adapter. Outbox and search use one tenant fingerprint encoder with the existing wire format.

- Optimize high-scale hot paths and workers: add append-only V2 composite indexes (`2026_12_12_000001_add_high_scale_core_indexes`), paginate rosters by actor type, guard slow-mode checks before idempotent lookups, chunk mention inserts, shard cache/Redis presence stores with SCAN/MGET/Lua atomic TTL scripts, coalesce typing heartbeats, batch delivery relay queries, cache route policy fingerprints per runtime definitions, and stream batched pruning.
- Harden boundary isolation and request safety: bind history cursors to tenant scope, reject future/malformed recovery checkpoints and overflowing/multi-value ETags, enforce JSON unknown-field rejection and payload size/depth caps, verify soft-deleted channels in `MemberAuthorizer` and `RunAgentHandler`, block replies to hidden messages, and sort canonical JSON keys with `SORT_STRING`.
- Optimize TypeScript client store and UI bindings: batch history insertion with binary-search ordering, add optional `maxMessagesPerChannel` windowing/eviction and bounded deletion tombstones, harden link/media URL sanitization, fix Shadow DOM `useFocusTrap`, use `shallowReadonly` for large Vue collections, add `Object.is` snapshot checks in React `useSignal`, clear removed HTML attributes in `<chatom-widget>`, and disable Vue Options API in widget builds.

- Keep channel, member, message, pin and mention pages independent of the host request cursor. Skip noncanonical IDs in snapshot and stream reads. Group message references by channel for visibility checks and stream aggregates while preserving input order.

- Reject malformed document blocks with the standard content error and apply the same byte limit to edits and sends. Deduplicate ranked search hits within a page, stop cursor cycles and count repeats against the scan limit.

- Reuse the compiled stage order for each operation phase. Keep transaction, idempotency and after-commit behavior unchanged.

- In TypeScript, preserve newer message revisions when history or send responses arrive late. Invalidate stale reads on actor changes and share the latest channel reload outcome across waiting consumers. React and Vue expose the current loading and error state.

- Require Packman packages `^0.1.2` for application-scoped registration, shared diagnostic slots and composition of Chatom and host activation policies.

- Verify PostgreSQL 16 catalog definitions with the same index, constraint, trigger, and function checks used on 17/18; unknown catalog versions remain unverified.

- Adopt Packman kernel foundations (`axiomasoft/packman`, `axiomasoft/packman-panels`, `axiomasoft/packman-plugins`, `axiomasoft/packman-schema`) for attributes, coded error registry integration, configuration compilation/sections (including explicit `chatom.audit` and `chatom.search_projection` published defaults), plugin dependency/activation parity, schema sets (including configured spaces), headless panel descriptors (`ChatomPanelProvider`), diagnostics (`Packman\Doctor\Contracts\HealthCheck`), and Laravel package registrars (`ChatomOptions`, `ChatomCorePlugin`, `ChatomProblemDefinitions`, `ChatomSchemaSets`, `ChatomDoctorCheck`).

- Add the receipt-only `POST messages/{message}/nodes/{instance}/actions/replay` route (`chatom.nodes.actions.replay`). It requires a client key, never runs domain work, and returns the current actor projection only for an existing committed receipt of the same actor and target. Action and replay responses gain an optional `event_id` with the committed outbox event, `null` for an unchanged action; older servers may omit it.

- Preserve space isolation for cache-key escape prefixes. Serialize concurrent extension actions while retaining pending optimistic changes, and merge presence transitions into initial online snapshots.

- Store delete-for-self as a private actor tombstone; preserve shared message content, revision and receipt retention. Apply the same visibility to history, lookup, search, recovery, pins, mentions, unread and idempotent replay. Add the append-only V2 `create_message_hides` step; V1 DDL is unchanged. Purge locks the channel before message and delivery rows.
- Restore resolved nodes and viewer overlays in recovery, expose signed search continuation, register the existing direct-channel operation's grant preset, make indefinite mute distinct from unmute, advance membership revisions across leave/rejoin, and omit deleted channels from total unread. Aliases inherit their owner's complete materialized storage map.
- Add owner-local cursor/count ports for durable forum unread and an outbox pending-age aggregate for webhook diagnostics. Existing Implement contracts stay unchanged; necessity and compatibility are recorded in ADR 0013.

- Prepare presence, sender-directory and push-driver dependencies before reading current recipient membership, preferences and message visibility. Keep the final delivery lease/cancellation fence immediately before provider dispatch.

- Fence delayed JavaScript recovery/history responses across disconnect, reconnect and authoritative channel clearing. Preserve the complete original optimistic send input and space when retrying the same client message key.

- Older persisted optimistic rows without an exact request remain visible but return `undefined` from `retryOptimistic`. Applications can offer an explicit new send; reconstructing a retry from display fields would change the payload associated with the existing client key.

- Allow compatible Opis JSON Schema 2.x releases from 2.4 onward so consumers can install the AgenTools SDK alongside core.

- Expose the send client key through the unreleased optional `MessageContentData` Call capability so owner plugins can reserve trusted key namespaces. Recheck broadcast and search delivery claims at the final transport boundary after handler preflight; preserve possible earlier effects after cancellation.

- Authorized message purge locks the current source before erasing captured message events, native invocation/reply proposals and delivery companions, including companions whose parent outbox was pruned. Keep content-free hashes/outcomes/receipts and fence stale work without claiming that a possible destination effect never happened. Existing purge SPI signatures, semantic reply slots and schema steps are unchanged.

- Add optional `ProjectsPublicNode` and read-only `MessageContentData` capabilities for consumer-owned references. Shared message content, resolved nodes, realtime message bodies and push previews use the codec projection; `disclosure: owner` protects unknown/disabled reference nodes without rewriting canonical storage. Existing codec and pipeline Implement signatures and schema steps are unchanged.

- Accept fully qualified plugin-owned operation IDs (for example `acme.badge.award`) alongside existing short owner IDs (`badge.award`); preserve all existing operation IDs and reject foreign owner prefixes.

- Add `chatom:outbox` (`status` and `redrive`) for delivery diagnosis and explicit same-id redrive. Status is read-only. Redrive is a dry-run until `--apply`, and apply requires stable delivery ids. `chatom:doctor` reports compiled handler versions, pending and dead counts, lease expiry and stale scope. `chatom:pipelines --json` prints owner and handler. Operation and delivery telemetry use closed labels; tenant, user and message ids stay in redacted traces. No existing command, Implement signature or schema id changes.

- Configuration resets in tests and tooling discard cached route controllers so subsequent HTTP operations use the current definitions and operation authority registry.

- Refuse schema rollback when the physical space state belongs to a different space ID. Restore the original configured ID before operating on a populated space; changing configuration does not rename or authorize dropping its objects. Existing schema IDs, fingerprints and public signatures are unchanged.

- Check public value paths as container-free, including nested `MessageDocument` and `ResolvedExtension` values. `AuditRecord::forActor` and `AgentTrigger::withInvocation` stay exact deprecated host adapters and are not first-party call sites. `AgentTrigger` accepts an optional precomputed `invocationKey`. `AuditRecordFactory` and `AgentInvocationFactory` resolve the actor or tenant and pass finished values into the pure constructors. Drain queued agent jobs serialized by an older binary before restarting workers. No removal is scheduled.
- `AuditId::generate()` stays the same signature and is now a deprecated host-only mint: it reads the clock and the global UUID callback. First-party channel, repair, and webhook audit ids use injectable `AuditIdFactory`. `AuditId::derive()` and `new AuditId($uuid)` stay pure. Nested `array`/`mixed` payloads on scanned values are copied through `ImmutableJson` before storage, so a nested `ArrayObject` cannot be mutated after construction. Contributor object lists on `SendMessage` must be readonly values. No removal is scheduled.

- Add `RouteContribution`, `PluginRegistrar::routeGroup()`, `EndpointGroups::CORE_API` and optional `RouteDependencyProfile` without changing existing Implement signatures. `RouteSettings` appends defaulted `coreEnabled`/`disabledGroups`; config adds `core_enabled=true` and `disabled_groups=[]`. Legacy `routes(string)` keeps its grouping and host-only filesystem compatibility. Both registration paths now reject route collisions, closure actions and mandatory context removal before atomic merge. Resolved aliases, controller exclusions and effective middleware priority are checked, including cached dispatch. Existing names, URI, actions and default middleware are unchanged.
- Route cache stores group generation metadata; current effective definitions deny disabled routes and refuse stale fingerprints with `HTTP_ROUTE_CACHE_STALE`. Pre-metadata Chatom caches also refuse dispatch and receive the doctor recovery diagnostic. Rebuild config/definitions/routes and restart workers; raw environment/file changes do not alter cached or running config. Initialize tenant context in host mandatory middleware before actor lookup. Register the HTTP error renderer even when the framework handler was resolved before the provider.

- Add declarative config, schema, command, space, repair, health, retention, purge, outbox and message-contributor identities. Separate typed registration methods preserve existing Implement and class-string registrar signatures; the original identity methods are deprecated host-only in 1.0. Same-owner and cross-owner collisions include both declarations. Model/space-entity bindings share one namespace; optional `spaceEntity(..., defaultModel:)` preserves differing scaffold/runtime models. Cache validation reuses the family compilers without constructing runtime handlers. See the typed contribution upgrade notes.
- Add optional `ConnectionIndependentHealthCheck` so explicitly independent plugin diagnostics still run after a space connection failure. The existing `HealthCheck` methods and database-dependent skip behavior are unchanged.

- Record the required-effect guarantee matrix in the checked catalogue: configured broadcast, push, durable agents, external search and audit have local intent before commit. After-commit stages only wake that work, except the named migration-only legacy push path. Presence, typing, telemetry and host listeners are explicit best effort. No public Implement signature changes.

- Configured new published non-silent messages now commit one `core.push.fanout` intent before commit. The existing ledger expands raw pages of at most 100 members and retains strict cursor/failure-budget progress even when a page stages no children. Recipient deliveries recheck current membership, notification preference, message visibility and presence outside transactions; stable event/delivery IDs live in the existing notification data array.
- Append member watermark step `2026_10_24_000020_add_notification_join_position`. Every fresh seat and actual rejoin captures the locked channel counter, independently of timestamps. Existing rows backfill zero; old events are never replayed. Keep the original `PushDriver::send/sendBulk` and `PushNotificationData` signatures; optional `IdempotentPushDriver::sendIdempotent` supports stable provider deduplication. Legacy providers remain at-least-once and may duplicate after lost acknowledgement.
- Isolated schema fixtures use the existing Laravel migration journal on their own connection, so appended ALTER steps resume without running twice. Production schema history remains append-only.
- Add typed `chatom.push.delivery_mode` (`CHATOM_PUSH_DELIVERY_MODE`), default `durable`; `legacy_after_commit` preserves the exact best-effort bulk path solely for migration. An immutable operation policy makes Record/AfterCommit mutually exclusive through outer transactions and configuration changes. Pin semantic destination revisions through `chatom.push.destination_revisions`; mode and unrelated settings never retarget committed work. `chatom:doctor --require-durable-push` checks this process's prerequisites and explicitly requires external fleet/drain evidence. Follow the upgrade fence before mixed-binary rollout.

- Add opt-in `DurableAgentHandler`, `DurableAgentReply`, immutable `AgentInvocation` and minimal `AgentMessageSnapshot`. `AgentDefinition` gains optional durable/key/version/support metadata without changing existing Implement signatures. Required legacy handlers fail `DURABLE_AGENT_HANDLER_REQUIRED`; legacy `AgentHandler`/`AgentReply` remain deprecated host-only compatibility under the existing SemVer policy.
- Configured durable agents record selected invocation input in the local delivery ledger before commit. Tenant, handler identity, membership and visibility are rechecked before execution; polling recovers lost wakes. Handler-specific payload version filtering preserves pending work during rolling deployments, including mixed agent types.
- Add exactly two core tables and append-only steps: `agent_reply_slots` (`000010`) and `agent_reply_changes` (`000011`), after delivery ledger `000001`. Slots also retain the last authored revision for manual-edit conflict detection. No dependencies, commands or existing schema IDs change. First successful slot/change transactions choose nondeterministic content atomically with message/receipt outcomes; replay returns committed IDs even after receipt pruning. External handler execution remains at-least-once with a stable receiver idempotency contract.

- Add `AuditIntents`, immutable `AuditIntent`/`AuditId`, typed `AuditSinkDefinition` registration and `IdempotentAuditSink::append`. Required audit captures sanitized input in the owning transaction, including repair and core channel/member operations; default/cross-DB stores deliver eventually through `core.audit`. The database adapter verifies canonical duplicate content without poisoning PostgreSQL transactions. Configured legacy-only required recorders fail before writes. `Audits::record` and `AuditRecorder` stay synchronous with unchanged signatures and custom/fake behavior.
- Add exact-family transactional `RestrictedOutboxConsumer` opt-in through the existing class-only registrar; runtime rejects duplicate consumer keys. This grants local staging participation and no transport audience. The audit payload schema declares protected fields, access and retention.

- Add opt-in `SearchProjectionSink`, `SearchProjectionDefinition`, immutable mutations and closed write results, plus `PluginRegistrar::searchProjection`. Configure a separate `chatom.search_projection.destination` and monotonic index `generation`; missing or reader-only descriptors fail before writes. The `core.search` v1 relay rechecks current visibility/tenant and pinned destination schema, retries lost acknowledgements with stable identity and reports content conflicts as dead deliveries. Destinations must atomically fence retired generations and document revisions and retain tombstones through the redrive horizon. SearchDriver retains its single read method. `SearchProjectionSource` supplies current channel-before-message locked repair snapshots, and `SearchProjectionWriter` stages local intent without constructing adapters. No existing Implement method or wire event is changed.

- Capture configured persistent broadcasts in the owning transaction and deliver through `core.broadcast` with stable wire IDs, bounded retries and current visibility/capability checks. Existing broadcast stage IDs now only wake the relay. Preserve message, member, reaction and extension payloads; read watermarks go only to the reader's `viewer.read` channel. Echo's persistent sends run synchronously inside the relay instead of handing success to another queue. Historical outbox hints are excluded by a captured snapshot cutover marker; presence/typing stay best effort. No Implement signatures, routes or schema steps change. See the durable broadcast upgrade notes.

- Add IntegrationEvents::record, immutable IntegrationEvent/EventId, explicit EventFamily::wireType, recipient policy and metadata-only tombstone marker, plus EventSubscription, EventDelivery, IntegrationEventHandler and PluginRegistrar::eventSubscription. Recording requires the live owning Record stage and space transaction; registered schemas, JSON privacy, tenant/space, revision and occurrence identity fail closed. Exact subscriptions stage through the existing delivery ledger, rechecking current recipients before each send. No inbox or new ledger is added.
- Preserve OutboundEventSink/OutboxEvent Implement ABI and all legacy wire types. EventFamily gains optional trailing arguments only. EventEnvelope retains its constructor, fields and wire shape and now defensively copies JSON data. Opis JSON Schema moves from development to runtime dependency for producer validation. Restricted new facts never fan out through legacy generic consumers.

- Extend the existing `chatom:relay --limit` with additive `--expect-tenant`/`--central` guards before application queries, fair owner/alias polling, generic delivery claims and recovery. DB-clock leases use token CAS for every worker transition; bounded retry/dead/cancel and thirty-day audited same-row redrive preserve immutable identity. Internal push fanout continuation requires advancing atomic checkpoints and retains a failure budget across unsuccessful pages. Pruning protects referenced pending/leased/dead work; doctor reports tenant-specific polling coverage and unsupported versions. Reusing an event identity with changed canonical facts fails `OUTBOX_INTENT_CONFLICT` before fanout. External effects remain at-least-once; handlers reauthorize each attempt and receivers retain stable-key deduplication. No existing Implement signature changes.

- Add the owning-space `outbox_deliveries` ledger and typed `DeliveryDefinition`, `DeliveryHandler`, `DeliverySource`, `DeliveryId`, `DeliveryRecord`, `DeliveryResult` and `DeliveryWriter` SPI through additive `PluginRegistrar::delivery()`. New step `2026_10_24_000001_create_outbox_deliveries` includes nullable progress and cancellation fields; earlier schema IDs and Webhooks storage stay intact. Staging requires a matching active transaction, canonical secret-free JSON and identical immutable content on duplicate identity. Core's logical-table budget grows by one.
- `OutboxConsumer` methods are unchanged: `true` means a durable row exists. The legacy realtime after-commit hint now returns `false` because it creates no delivery row; `fanned` describes durable staging, never transport completion. No historical private events are replayed. See the delivery-storage upgrade notes.

- Add `MessagePurgeParticipant` and `PluginRegistrar::purgeParticipant()` without changing `MessagePurgeMember`. Core runs every veto before cleanup and passes immutable snapshots inside its transaction.
- Restrict legacy node models/handlers to compiled external-host owners with their own schema, matching space/connection and exact guarded adapters. First-party descriptors require owner stores. `DocumentTesting::registered()` exposes the existing immutable registry view for owner fixtures.

- Add `ScopedCursorCodec` Call SPI so feature readers can reuse the existing HMAC envelope through a public core boundary. Integrity, scope, version, size and HTTP validation behavior remain; payloads are readable and callers validate their endpoint seek shape. No host Implement interface changes.

- Add `ChannelSnapshotReader::findMany` Call SPI for bounded Forum title hydration: at most 100 typed channel IDs, one SQL batch, input order with duplicates removed and missing/deleted rows omitted. Returns detached immutable snapshots; this is a trusted read, not display authorization. No host Implement interface changes.

- Add `MessageReadLocks::forMaintenanceTransaction` and `deletedChannels(scope, space)` for transaction-bound tombstone disposition. Maintenance locks existing channels in canonical order; deleted IDs grant no snapshot or aggregate authority. Ordinary `forTransaction` still rejects deleted channels, missing parents fail, and operations must reuse their existing handles.

- Classify `AuthorizedChannel` and `NodeStateWrite` as Call SPI data: they carry the host-implementable `GrantableAction` and the document reference-policy SPI respectively. Constructors, properties and host Implement signatures are unchanged; the PHP API manifest records this classification correction.

- `ChannelAccess::view` reuses current channel locking reads inside the exact actor/space receipt-replay frame, preserving policy checks when a Forum create receipt resolves an existing channel after Lock. The frame cannot authorize a nested operation and is cleared in `finally`; public Implement signatures are unchanged.

- Add `ChannelAccess::lock/reauthorize`, `MessageAccess`, `MessageTransitionsV2`, opaque channel/message authorization handles and `MessageReadLocks::fromOperation`. Handles bind the dispatcher, connection, transaction generation and savepoint frame; serializing, forging or reusing them after completion fails closed. Non-operation read scopes lock each sorted channel key separately, independent of optimizer row order.
- Add immutable `PersistedMessage` (after Persist) and `CompletedMessage` (after Project) facts. First-party stages use them; model-backed `SentMessage` and `MessageTransitions` remain deprecated host-only compatibility without a new removal deadline.
- Wire `NodeStateStore` persistence through core Project and `ExtensionHandlerV2` actions through current locked authorization. Receipt replay reads current owner state and calls only `projectAction`; it creates no mutation or new event. Core stages typed-transition intents atomically with plugin owner writes.

- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `core/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- Published Composer archives include a package license and exclude development files. Package dependencies use stable `^1.0` constraints without development stability settings.
- An architecture snapshot records the core runtime requirements, discovery providers, logical schema tables, commands and configuration roots; intentional budget changes require a snapshot update and an Unreleased changelog entry.

- Forum JavaScript and CSS exports now belong to `@axiomasoft/chatom-forum`; the former core forum subpaths and module build runner have been removed.

- Attachment, poll and voice-message JavaScript and CSS exports now belong to `@axiomasoft/chatom-attachments`, `@axiomasoft/chatom-poll` and `@axiomasoft/chatom-voice-message`; their former core subpaths have been removed.

- Signed webhooks now ship as `axiomasoft/chatom-webhooks`, which requires the PHP cURL extension.
- Voice messages now ship as `axiomasoft/chatom-voice-message`, which requires its own process execution and MIME detection dependencies.
- Attachment upload and storage now ship as `axiomasoft/chatom-attachments`; core can be installed without the attachments package.
- The forum now ships as `axiomasoft/chatom-forum`; core can be installed without the forum package.

### Deprecated

- Formalize the unreleased 1.0 host-only announcements: `MessageLookup` → `MessageSnapshotReader`/`ViewerMessageReader`; `ChannelLookup` → `ChannelSnapshotReader`/`Channels`; `MessageVisibility` → `ViewerMessageReader`/`MessageListingScope`; `ViewerProjection` → `MessageViewerProjection`; `MessageContributor::hydrate` → `MessageViewContributor::hydrate`; `ResolvesChatomHttp::viewableChannelIds` → `ChannelListingScope` with `ChannelListingPolicy`. Callable signatures are retained. These entries do not establish a released minor: removal is unscheduled, cannot precede 2.0 and requires at least one released 1.x minor announcement under the SemVer policy. See the upgrade guide.

- Host-only `Audits`/`AuditRecorder` required-effect usage is deprecated in 1.0 in favor of `AuditIntents`/`IdempotentAuditSink`. Synchronous host calls and fake implementations keep their ABI and behavior. Removal is release-owned, no earlier than 2.0 and after at least one released 1.x minor; no removal is scheduled here.
- Host-only `AuditRecord::forActor` and `AgentTrigger::withInvocation` are deprecated in 1.0. They keep their parameter lists and container behavior. First-party code uses `AuditRecordFactory` and `AgentInvocationFactory`. Removal is not scheduled and cannot precede 2.0 after at least one released 1.x minor.
- Host-only `AuditId::generate()` is deprecated in 1.0. The signature is unchanged and it still mints through `Str::uuid7()`. First-party code uses `AuditIdFactory`. Removal is not scheduled and cannot precede 2.0 after at least one released 1.x minor.

### Added

- Immutable trusted message/channel snapshots and bounded viewer history, visibility, projection, listing and stream aggregate ports. SQL listing predicates run before pagination; CurrentLocked aggregates require an existing transaction and a channel-first read scope, traverse locked rows in batches of at most 500, and invalidate scopes when their transaction/savepoint frame ends.
- Additive snapshot-based `MessageViewContributor`, `NodeStateStore` (persist/reconcile/exists/readMany), immutable child-state/action DTOs and `ExtensionHandlerV2`. Owner-state page reads batch by store and composite message/slug/instance identity. Operation dispatch/replay and first-party owner migration are separate follow-ups; these declarations do not grant operation authority.

### Changed

- **Listing compatibility tightening:** `GET channels` and `GET mentions` require an explicit `ChannelListingPolicy` when a host overrides channel `view()`. Unsupported listings fail closed with `CHANNEL_LISTING_POLICY_REQUIRED` before a broad read. Equivalent adapters can allow no-seat public/moderator visibility; the core retains space/deleted-channel restrictions. Cross-channel custom moderator authorization requires `MessageListingPolicy` (`MESSAGE_LISTING_POLICY_REQUIRED`).
- Channel/mention cursors bind typed viewer, storage and normalized filters. Older authenticated scopes that omitted those constraints require a pagination restart (`CURSOR_SCOPE_UPGRADE`); response keys and ordering stay unchanged.
- Model-returning lookup and model-based hydration/viewer helpers are deprecated host-only compatibility. Their signatures remain callable; new feature integrations use the value ports. New viewer-history cursors authenticate space/storage, viewer, channel and order; their HMAC-bound payload is readable and contains only returned-row seek keys and nonsecret scope identifiers.

- Pipeline effect metadata now distinguishes bounded pretransaction `Effects::Admission` from business delivery via `Effects::Dispatch` after the outer commit. First-party rate limiting uses Admission; notifications, broadcasts, agents and event dispatch use Dispatch. Neither metadata nor after-commit callbacks provide durable delivery or sandbox PHP handlers.
- Bounded plugin, schema, document and agent testing ports, plus compatible graph and registry views, let companion test harnesses use core through supported contracts while retaining the original compiled objects and jobs.
- `MessagePipeData::parentId()` gives stages the id of the parent a send command carries (a key of the space, `null` for a top-level message) before the message is persisted, so a package can validate reply depth in a Validate stage.
- Core compilation rejects spaces that enable `attachments` without a registered `MessageFileSource` with the compile diagnostic `CAP-FILES-002`; custom file providers satisfy the requirement. The wire error code remains `invalid_configuration`.
- `AgentTrigger::withInvocation()` and `invocationKey()` bind a stable, tenant-aware handler invocation key before enqueue for external-call deduplication; queued agent jobs use the same key for their one-hour uniqueness lock. Enqueue after commit is best-effort; execution after enqueue is at-least-once.
- `chatom.route.enabled` (`CHATOM_ROUTES`, default `true`) disables core, plugin and optional REST routes for headless hosts while preserving domain operations and commands.
- `Operations\Pipeline\CoreStages` exposes stable core anchor constants for `StageDefinition::before()` and `after()`; their operation and phase placements are frozen by an architecture snapshot.
- Initial release candidate.
- `php artisan chatom:about` (`--json`) and a Chatom section in `php artisan about`.
- Laravel Boost guidelines and the `chatom-development` and `chatom-plugin-development` skills.

### Removed

- **core:** The distribution-module activation API: the `Plugins` methods `module()`, `activeModules()` and `offered()`, the `modules` key of `config/chatom.php` (and its `MODULE_UNKNOWN` and `MODULE_DISABLED_CONFLICT` compile errors), the internal module activation service and the testkit module-provider map. An installed feature package registers itself through `Plugins::add()`; switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`. Replace entries of the removed key with `composer require axiomasoft/chatom-<name>`.
- **core:** `chatom:install` prints the registered plugins and the `composer require axiomasoft/chatom-<name>` hint; there is no `--modules` option.

### Fixed

- **core:** A plugin listed in `chatom.plugins.disabled` no longer contributes its migration directory, so `migrate` on a database that has not run its steps skips them instead of failing; enabling the plugin later applies the steps.

### Changed

- Every Persist must be unconditional: `requires`, `spaces` and `channelTypes` filters now fail compilation for core and plugin owners. Owner Authorize/Reauthorize and zero/two/foreign writer checks remain enforced. Plugin pretransaction `Effects::External` must migrate to explicit Admission; legacy host declarations retain nontransactional compatibility and `External` remains accepted after commit, deprecated for new code. Configure finite I/O timeouts and bounded work for admission handlers; use durable precommit intents for required delivery.
- Poll is distributed as `axiomasoft/chatom-poll` (`composer require axiomasoft/chatom-poll`) with unchanged namespaces, plugin activation and database schema.

- Package tooling reads ownership from each package manifest and builds consumer artifacts for all Composer packages.

- `SpaceSchema` reports a step that creates, alters or drops a table outside its component's `tables()` as `SCHEMA_FOREIGN_TABLE [<component>] step <id> touches <table> owned by <owner>`, and a foreign key to a table outside its dependencies as `SCHEMA_FK_UNDECLARED [<component>] <table> -> <target>: add the owner to dependsOn()`. Both remain `LogicException`s raised before the offending statement runs; only the messages are new. The data rules are in `docs/reference/data-model.md`.
- Compile errors (configuration, plugin graph, plugin, schema, pipeline) share one format: a counted header, one problem per line, a `Fix:` hint and a `Docs:` link to `docs/operations/errors.md`. Problem lines, `problems()`, `codes()` and error codes are unchanged.
