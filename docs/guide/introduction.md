---
title: Introduction
release_truth: mixed
---

# Introduction

**chatom** is a lightweight, self-hosted Laravel package that gives you the *domain core* of chat — channels, members and messages — as a clean PHP API and a ready-made REST surface, with everything around it (realtime transport, storage, search, push, presence, identity) behind swappable driver interfaces. It is the MIT open-core of the academici messaging ecosystem: you build your product on top of it, and you keep control of your data.

## What chatom is

chatom owns the **chat domain** and nothing more. It models the things every chat app needs and exposes them through typed services and DTOs:

- **Channels** — create / update / archive, deterministic direct (1:1) channels, soft-delete, with denormalised `last_message_at` and `member_count` for cheap list views.
- **Channel types as config** — `messaging` / `team` / `support` presets carrying a typed role → action grant matrix (built from the `MemberRole` and `ChannelAction` enums); overridable and extendable from config, not hard-coded.
- **Members** — roles (owner / moderator / member / guest), grant-based authorization, mute, soft-leave, a read cursor and a notification toggle.
- **Messages** — a single send entry point through an ordered pipeline (normalize → parse mentions → authorize → validate attachments → content filter → rate-limit → **persist** → broadcast → webhooks → notify), plus edit, soft-delete (self / everyone), cursor-only history, client idempotency (`client_message_id`) and thread columns.
- **Reactions, pins & mentions** — idempotent emoji reactions with a denormalised summary, pin / unpin / list, and parsed-and-persisted mentions with a per-actor inbox.
- **Attachments & search** — an upload endpoint behind a `StorageDriver`, and channel-scoped full-text search over message bodies behind a swappable `SearchDriver` (Database driver by default).
- **Read receipts, typing & presence** — a cursor-based read state plus ephemeral typing / online presence through a `PresenceStore` (Redis / Cache / Array — never the database).
- **Realtime broadcasting** — message creation *and every mutation* (edit / delete, reaction add / remove, member add / remove, read) broadcast after-commit and panel-aware over a swappable `BroadcastDriver` (Null / Laravel Echo / Redis).
- **Webhooks backed by a transactional outbox** — at-least-once delivery lives in **`axioma-studio/chatom-delivery`**, driven by `chatom:relay` (not a core-only current command). See the [historical webhooks page](/realtime/webhooks) and RED `DOC-RELAY-CORE-OPERATOR`.
- **Headless identity** — no bundled users table; you plug in your own model via the `Chatable` contract and a `UserResolver`, with an agnostic agent / bot seam (`ChatAgent`, `AgentHandler`) for automated participants.
- **REST API out of the box** — 28 routes with thin controllers, FormRequests, Resources and a clean domain-exception → HTTP status mapping.

::: tip Headless by design
You never get a `users` table from chatom. Anything that implements the `Chatable` contract — a `User`, a `Bot`, an agent — can be a sender or a member. chatom stays out of authentication entirely.
:::

## What chatom is NOT

Being a *core* means deliberately leaving things out. chatom is **not**:

- **A realtime transport.** It defines the `BroadcastDriver` contract and ships Null / Echo / Redis defaults — it does not run a WebSocket server for you.
- **A UI.** There is no bundled frontend, dashboard or chat widget; the REST API and PHP services are there to drive whatever frontend you build.
- **A SaaS.** It is a self-hosted package that stores everything in your own relational database via Eloquent migrations.
- **A high-load datastore.** ScyllaDB / ClickHouse / Manticore-class storage is a SaaS concern (see below), reached by swapping repositories — not a core responsibility.
- **AI moderation / summarisation, WebRTC, billing or an authentication system.** Identity lives on the consumer side through `Chatable`; the rest are out of scope by design.

The boundary is intentional: chatom keeps everything in a relational DB, emits events and *implements* the driver contracts; a downstream product can replace the `MessageRepository`, `BroadcastDriver` or `SearchDriver` — **without patching the core**.

## Open-core position

chatom is **MIT-licensed open core** (`axioma-studio/chatom`). It is the public foundation of the academici messaging ecosystem, and it is built so that the things you'd want to do as you grow are *additive*, not forks:

- Every transport-shaped concern (broadcast, storage, search, push, presence) is an interface with a bundled default. Swap in your own implementation by registering it — no core changes.
- The message send path is a configurable pipeline; you append or replace pipes per panel or per channel type.
- Repositories are swappable, so the hottest paths (message reads/writes) can move to a different backend at the edges while the domain API stays identical.

This is what lets the same domain core serve both a small embedded chat and a far larger product.

## The panels idea

The headline feature is **panels**. A panel is a **named, isolated chat configuration** inside a single application — the same idea Filament uses for admin panels, applied to chat.

- The **`default` panel** is an ordinary messenger on the base `chatom_*` tables, available out of the box.
- A **domain panel** embeds chat into one of *your* entities (say `App\Models\CrmTask`): it gets its own generated set of tables (e.g. `crm_task_channels`, `crm_task_messages`, …), its own model map, its own pipes and hooks. Messages for that domain are **physically not mixed** with the base tables or with other domains.

Each panel carries its own **table map**, **model map**, **id strategy** (UUIDv7 / ULID / bigint), **feature flags**, default **channel type**, fill/present hooks, and per-panel **overrides** for policy, send-pipeline, settings, drivers and the set of allowed channel types. Panels are defined as generated provider classes registered in config (code-time, not via a runtime API), and scaffolded with `chatom:make-panel` / `chatom:panel:migrations`.

::: tip Why not one polymorphic table?
chatom deliberately avoids a single `morph`-keyed messages table. Typed per-domain tables keep FK relations clean, make indexing / partitioning / retention per-domain straightforward, and keep tenant boundaries honest. Separate-per-panel tables are the right tool for a *handful* of domain-meaningful panels (CRM tasks, support tickets, moderation) — the docs recommend keeping that to roughly 10–15; beyond that, partition the base tables or move to SaaS-grade storage.
:::

Read the full model in [Panels (embeddable modules)](/concepts/panels).

## The ecosystem

chatom is the open foundation; other products sit around it:

- **FlexCRM** and similar consumers embed chat into their own domain entities (tasks, orders, deals) via the panel mechanism — `chatom` is the source of truth for the chat layer.
- **ChatomIo** is the (non-public) high-load SaaS built on the same domain API. It swaps `MessageRepository` for ScyllaDB-class storage, the `BroadcastDriver` for its own realtime transport, and the `SearchDriver` for a search engine, and adds analytics / billing / AI as drivers and pipes — all through the same seams, **without patching the core**.

Because the contracts are shared, code written against chatom's services keeps working whether it runs on the bundled defaults or on a SaaS-grade backend.

## Requirements

- **PHP** 8.3 · 8.4
- **Laravel** 11 · 12 · 13
- A relational database — **PostgreSQL-first**, with SQLite support

## Next steps

- [Installation](./installation) — install the package, run `chatom:install`, choose an id strategy.
- [Glossary](./glossary) — canonical nouns (CH-201).
- [Configuration](./configuration) — drivers, tables, models, features, pipeline and webhooks.
- [Quick start](./quick-start) — create a channel, send a message, wire up realtime.
- [Channels & messages](/concepts/channels-and-messages) — the core domain model.
- [Panels (embeddable modules)](/concepts/panels) — embed isolated chats per domain.
- [REST API reference](/reference/rest-api) and [Drivers reference](/reference/drivers).
