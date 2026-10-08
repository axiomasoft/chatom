# Changelog

All notable changes to the chatom monorepo are documented in this file. Package changelogs: `packages/<package>/CHANGELOG.md`.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased] — 1.0.0-rc.1

First release candidate of the 1.0 line. There is no upgrade path from `0.x` databases or code; see [UPGRADING](UPGRADING.md).

### Added

- Composer vendor is `axiomasoft/*` (`axiomasoft/chatom`, `-attachments`, `-broadcasting`, `-forum`, `-poll`, `-presence`, `-search`, `-voice-message`, `-webhooks`, `-testkit`, `-full`); npm packages are `@axiomasoft/chatom[-<package>]` and live in `packages/<package>/js`. Delivery is split into `chatom-webhooks` and `chatom-broadcasting`.
- Public surface is classified with `#[Api]` / `#[Spi]` and recorded in each package's `resources/contracts/php-api.json`; `Internal` types are not covered by SemVer.
- Typed configuration sections with closed schemas (`resources/contracts/config-schema.json`). `chatom:optimize` and `chatom:clear` cache the compiled definitions.
- Operations run on declared pipeline stages with fixed phases; side effects run after commit.
- Schema V1 baseline built from immutable schema steps: `chatom:schema:sync`, `status`, `doctor`, `repair` and `uninstall`.
- Plugin SPI (`Chatom\Plugins\{Contracts\Plugin,PluginManifest,Plugins,PluginRegistrar}`): one compiled, cached plugin graph; `chatom.plugins.disabled`; plugin operations (`Operations\Contracts\{Operations,ReceiptPolicy}`), `Storage\Contracts\DriverFactory`, `Capabilities\Data\CapabilityDefinition`. `PluginRegistrar::model()` and `CapabilityDefinition::$remediation` are available to plugins.
- Versioned document nodes (`Chatom\Documents\{NodeDefinition,Contracts\NodeCodec,Contracts\NodeUpgrader,Enums\NodeKind,Enums\NodeStorage,Enums\ReferencePolicy,Exceptions\NodePayloadException}`), contributed with `PluginRegistrar::node()`: a codec per node, one upgrader per past version, and graph errors `NODE_UPGRADE_CHAIN`, `NODE_CHILD_STATE`, `NODE_HANDLER`. Stored nodes of an older version are upgraded lazily on read and on edit; a node of a newer version or of an unregistered slug is opaque (`nodes[].status: unknown`, `nodes[].reason`) and an edit keeps it only unchanged. New send and edit rejections `extension_version_outdated`, `extension_version_unsupported`, `extension_unknown_modified`. New command `chatom:nodes:upgrade`. The definitions cache format is 5.
- First-party plugins `chatom.attachments` (`Chatom\Attachments\AttachmentsPlugin`), `chatom.voice-message` (`Chatom\VoiceMessage\VoiceMessagePlugin`, requires attachments), `chatom.poll` (`Chatom\Poll\PollPlugin`) and `chatom.forum` (`Chatom\Forum\ForumPlugin`, requires `chatom.attachments`); the providers only call `Plugins::add`. The ten forum mutations are plugin operations (`forum.create-topic|accept-answer|cast-vote|flag-post|hide-post|restore-post|resolve-flag|set-subscription|delete-subscription|mark-read`) with an Authorize stage each, one transaction and the shared outbox; `POST forum/topics` accepts an optional `X-Idempotency-Key` (a replay answers `201` with the earlier topic). `ChatSpaceProvider::validate()` (SPI) lets a space provider reject the compiled space set; a second forum context is the definitions-compile error `FORUM_MULTIPLE_CONTEXTS`.
- Realtime and webhook payloads use CloudEvents 1.0 with typed actor roles, server-derived `chatomorigin`, stable event identity and separate revision and position attributes. Broadcast names match the CloudEvents type.
- Webhooks use Standard Webhooks v1 headers and signatures, `whsec_` keys, and current and previous signatures during key-rotation grace.
- Registered package HTTP routes render RFC 9457 `application/problem+json`, including framework failures and JSON Pointer validation errors. REST actor resources use `{type, id}`; optional nullable `sender_kind` supports author category in history and recovery without guessing provider aliases.
- Package-owned schemas generate aggregate OpenAPI and AsyncAPI contracts and exported TypeScript wire types. Echo clients support unknown received event types and recover position gaps through snapshots. [Wire versioning](docs/reference/wire-versioning.md) defines additive evolution and future major event representations; there is no current dual-publish flag.
- Hybrid message delivery: `message.created` and `message.updated` broadcasts carry the optional viewer-independent `content` document and `partial` flag (additive wire change), kept under the new `chatom-broadcasting.max_payload_bytes` budget (default 8192, minimum 1024) by dropping `content`, then `body`, with a logged `payload_over_budget` diagnostic when even the minimal form is too large. New `GET /messages/{message}` (`chatom.messages.show`) returns the history-element resource with `viewer_state`; the JS client adds `messages.get()` and hydrates partial events with one coalesced read per message. Webhook payloads are unchanged.
- Performance evidence and CI: paired PR performance smoke and same-host nightly catalog comparisons with explicit inconclusive warnings and retained evidence; query-count and dropped-index negative controls in CI sensitivity checks; generated historical measurements published with host, revision and capture metadata and verified against the documentation in `composer check`.

### Changed

- **BREAKING** Glossary v1 renames: `Panel` → `Space` (`chatom.spaces`, `chatom:make-space`), `Chatable` → `Actor` with typed `ActorRef`, participants → members.
- **BREAKING** PHP namespaces follow the module layout `Chatom\<Module>\{Contracts,Data,Enums,Events,Exceptions,Models}` with everything else under `Internal`; companions own `Chatom\<Package>\`. `voice` is renamed `voice-message`.
- **BREAKING** Configuration unknown keys and out-of-range values fail together at compile time, `0` no longer disables limits, and only explicit `unsafe_unbounded` flags lift them. Model maps list only overrides.
- **BREAKING** Platform: PHP 8.4, Laravel 12 and 13. The upper bound of `illuminate/*` is `^13.0` in every publishable package; the CI matrix includes Laravel `13.*` and Testbench `11.*`.
- **BREAKING** Wire envelope, webhook signing and error body replace the earlier formats; consumers follow the contracts under [Wire versioning](docs/reference/wire-versioning.md).
- **BREAKING** History cursors: only the signed `next_cursor` and `prev_cursor` envelope is accepted; anything else returns `422` problem+json (`errors[].pointer` `#/cursor`). Forum topic, flag and search feeds emit signed cursors too. The `CollectsCursorPages` resource concern moves to the public `Chatom\Http\Resources\Concerns` namespace (`Spi::IMPLEMENT`) so feature packages use one signing path.
- **BREAKING** The `Plugins\Legacy\*` seams are SPI contracts now: `CapabilityEvaluator`, `HealthCheck` (`sliceCode()` → `code()`), `MessageContributor`, `MessagePurgeMember`, `RetentionPruner`. `Capabilities` and `CapabilityAbsentException::$capability` accept `Capability|string` (plugin capability ids).
- **BREAKING** Core has no attachments vocabulary: space features are an open capability-id map, `ChannelTypeDefinition::$features` replaces `$attachments` (config key `features`), `chatom-attachments.models` is replaced by `chatom.models.attachment`, and message purge asks every member's `blocksPurge()` first (`purge_blocked`).
- `chatom_attachments.storage_key` stores the disk-relative key (`chatom/<space>/<channel>/<id>`) instead of the public url; the wire `url` of a finalized attachment is unchanged. The disk driver accepts a url locator only when it round-trips to a key on its own disk.
- Remove stale member `unread_count` and message `reply_count` from resources, recovery and typed views; the unmaintained reply column is dropped with a new schema step. SDK badges use exact read responses and viewer events. Exact unread counts scan the eligible unread range.
- The PR performance smoke is advisory (not a required check) until its threshold is calibrated on the target runner; its job has a 45-minute budget with a 32-minute measuring step, restores the Composer cache, and `BENCH_SMOKE_PROFILES` selects the compared direct profiles.

### Deprecated

- Nothing is deprecated in `1.0.0-rc.1`.

### Removed

- **BREAKING** Earlier migration files; the schema baseline V1 replaces them.
- **BREAKING** `Capability::Attachments`, `ExtensionTypeDefinition`, `ExtensionRegistry` and the `chatom.nodes` config key; declare nodes in a plugin.
- **BREAKING** The unsigned raw-Laravel-cursor fallback for history endpoints.
- The unused `message.sending` registry entry.

### Fixed

- External plugin example: align the badge event owner and schema filename with the current registrar contract, including the v1 node upgrade fixture.
- Realtime: hydrate extension documents for companion resources; remove absent messages after hydration returns 404, and ignore reads completed after disconnect. Count escaped JSON bytes in broadcast budgets.
- Forum: include database defaults in newly created topic resources so counters and ranking fields satisfy the wire contract. Make substring search escaping portable across SQLite and MySQL SQL modes.
- Quality: align configured model and space fixtures, classify testkit mixed boundaries explicitly, and check source comments in TypeScript and Vue.
- Attachments: resolve own URLs correctly when local, CDN or S3 bases contain `chatom/` segments; delete and temporary URL generation accept only a unique safe round-trip key. Deletion and signing no longer fail on S3 disks without a configured `url`; the sweeper and message purge now remove the blobs they previously left behind.
- Benchmark tooling: separate strict hotspot qualification from the PR policy, validate launcher inputs before setup, record cleanup outcomes apart from workload inputs, and publish failed historical sweep timing without a successful budget. Historical JSON remains unchanged.

### Security

- Workspace dependency audit: update `source-map-js` to 1.2.2, which rejects malicious indexed source-map offsets.
- Webhook egress denies the NAT64 prefixes `64:ff9b::/96` and `64:ff9b:1::/48` and the 6to4 prefix `2002::/16` even when the embedded IPv4 is public. Private egress is granted only by configured `chatom-webhooks.egress.profiles`; the `allow_private_network` flag no longer grants it.
- Attachment uploads require the `SendMessage` grant before any staging row or file is written. Voice probing accepts regular audio files only inside the upload or system temporary directory and limits input size.

## [0.5.0] — 2026-09-25

Pre-1.0 candidate qualified on git tag `v0.5.0`. Rebuild the local freeze with `scripts/freeze-p12-candidate.sh` into `dist/p12.1` (archives are gitignored). This tag is not a Packagist/npm publication and does not mark `1.0.0` or general availability (`plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/findings/P12/release-readiness.md`).

### Breaking

- Releasable packages are lockstep `0.5.0` with constraints `^0.5`. A `^0.1` consumer cannot resolve this candidate.
- Engine zip no longer contains delivery, attachments, presence, search, or push implementations. `chatom:redrive` and `chatom:relay` ship in `axioma-studio/chatom-delivery`.
- `@chatom/vue` export `./theme/*.css` is packed-missing (`files` is `dist` only).

### Deprecated

- None declared for `0.5.0`. Historical `0.1.0` / `0.0.0` receipts are evidence of those bytes only.

### Security

- Candidate-bound authorization, signing, redaction, and egress negatives passed on the engine bytes that match the `0.5.0` zip (`findings/P12/behavioral-gate-evidence.md`).
- Concurrent membership transitions keep their domain codes. A removed seat yields `unauthorized` or `invalid_intent`, not a generic `failed`.

### Migration

- Forward migrate from the historical `0.1.0` engine archive to this candidate is the supported upgrade path (`findings/P12/upgrade-recovery-evidence.md`).
- `migrate:down()` is not rollback. Restore rehearsal inventories a disposable connection and refuses the live panel connection.

### Operational

- `chatom:doctor` requires `chatom_attachments` only when the attachments feature is on. Core leaves it off; `chatom-attachments` turns it on. An explicit flag with a missing table is still `DOC-SCHEMA-001`.
- `chatom:repair` and `chatom:redrive` dry-runs and disposable `chatom:restore-rehearse` matched their declared outcomes. No `--apply` in the qualification run.

## Before 0.5.0 (historical)

First cut of the **chatom** chat-domain core — the MIT open-core of the academici
messaging ecosystem. A lightweight, self-hosted Laravel package for embeddable
chat (channels, members, messages) that other products build on.

### Added — starter functionality

**Chat domain**

- **Channels** — create / update / archive, deterministic direct (1:1) channels,
  soft-delete, denormalised `last_message_at` and `member_count`.
- **Channel types as config** — `messaging` / `team` / `support` presets with a
  typed role→action grant matrix (built from `MemberRole` + `ChannelAction`
  enums); overridable and extendable from config.
- **Members** — roles (owner / moderator / member / guest), grant-based
  authorization, mute, soft-leave, read cursor, notification toggle.
- **Messages** — a single send entry point through a 10-step pipeline (normalize
  → parse mentions → authorize → validate attachments → rate-limit → persist →
  broadcast → webhooks → notify), edit, soft-delete (self / everyone),
  cursor-only history, client idempotency (`client_message_id`), thread columns.
- **Reactions**, **Pins** (pin / unpin / list), **Mentions** (parsed, persisted,
  per-actor inbox), **Attachments** (upload endpoint behind a StorageDriver).
- **Search** — channel-scoped full-text over message bodies (swappable
  SearchDriver; Database driver by default).
- **Read receipts**, **Typing**, **Presence** — cursor read-state and ephemeral
  presence / typing through a PresenceStore (Redis / Cache / Array).

**Realtime & delivery**

- **Broadcast** of message creation *and every mutation* (update / delete,
  reaction add / remove, member add / remove, read) over a swappable
  BroadcastDriver (Null / Laravel Echo / Redis) — after-commit and panel-aware.
- **Webhooks** backed by a transactional outbox — at-least-once delivery,
  HMAC-SHA256 signing, exponential backoff, dead-letter queue and endpoint
  auto-disable; driven by the `chatom:relay` and `chatom:prune` commands.

**Panels — embeddable, isolated chat modules**

- A panel is a generated provider class registered in config, with its own
  **table map**, **model map**, **id strategy** (UUIDv7 / ULID / bigint),
  **feature flags**, **channel type**, fill/present hooks, and per-panel
  **overrides** for policy, send-pipeline, settings, drivers and the set of
  allowed channel types.
- Generators: `chatom:install`, `chatom:make-panel`, `chatom:panel:migrations`.

**Infrastructure & contracts**

- Swappable drivers: Broadcast, Storage (Flysystem), Search (Database),
  Push (Null, FCM-ready), Presence.
- Headless identity via `Chatable` + `UserResolver` (no bundled users table);
  an agnostic agent / bot seam (`ChatAgent` / `AgentHandler`).
- REST API (28 routes) with thin controllers, FormRequests, Resources and a
  domain-exception → HTTP status mapping.

### Engineering

- PHP 8.2 / 8.3 / 8.4 · Laravel 11 / 12.
- 751 tests (Pest + Orchestra Testbench), PHPStan level 6, Laravel Pint.
- CI matrix (PHP × Laravel) on SQLite plus a real PostgreSQL job.

[Unreleased]: https://github.com/axioma-studio/chatom/commits/main
