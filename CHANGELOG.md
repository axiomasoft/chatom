# Changelog

All notable changes to `axioma-studio/chatom` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- Расширена верхняя граница `illuminate/*` до `^13.0` (Laravel 13) во всех
  publishable-пакетах монорепо (`axioma-studio/chatom`, `chatom/forum`,
  `chatom/poll`, `chatom/voice`); CI-матрица дополнена Laravel `13.*` /
  Testbench `11.*`. SemVer: MINOR (совместимое расширение коридора поддержки).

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
