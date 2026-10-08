---
title: Introduction
description: What chatom is, what it leaves out, how the packages fit together and which tutorial to read first.
release_truth: mixed
---

# Introduction

<!-- source: composer.json, packages/*/composer.json, packages/*/package.json, docs/support-matrix.json -->

**chatom** is a self-hosted Laravel package that gives you the *domain core* of chat — channels, members and messages — as a PHP API and a ready-made REST surface. Everything around that core (realtime transport, storage, search, push, identity) sits behind swappable contracts, and features such as polls, forums or voice messages are separate packages that plug in. You build your product on top of it and keep control of your data.

## What chatom is

chatom owns the **chat domain** and exposes it through typed services and DTOs:

- **Channels** — create, update, archive and delete; deterministic direct (1:1) channels; denormalized `last_message_at` and `member_count` for cheap list views.
- **Channel types as configuration** — `messaging`, `team` and `support` presets carry a role → action grant matrix, and you can override or add types in config.
- **Members** — roles (owner, moderator, member, guest), grant-based authorization, mute, soft leave, read state.
- **Messages** — one write path through an ordered operation pipeline, plus edit, soft delete, cursor-only history and client-key idempotency. Content is a structured [document](/concepts/documents-and-nodes) that plugins can extend with their own nodes.
- **Reactions, pins and mentions** — idempotent reactions with a denormalized summary, pin and unpin, and parsed mentions with a per-actor inbox.
- **Headless identity** — no bundled users table. Any model implements the `Actor` contract; bots and agents are actors too.
- **A REST API** with thin controllers, form requests, resources and a uniform `application/problem+json` error contract.
- **A transactional outbox** — events are recorded in the same transaction as the write and delivered after commit. See [Delivery guarantees](/concepts/delivery-guarantees).

::: tip Headless by design
You never get a `users` table from chatom. Anything that implements `Actor` — a user, a bot, an agent — can send messages and be a member. chatom stays out of authentication entirely.
:::

## What chatom is not

- **A realtime server.** chatom publishes events through a broadcast driver (Null, Laravel Echo, Redis). It does not run a WebSocket server.
- **A hosted service.** It stores everything in your own relational database.
- **A high-load datastore.** Sharded or wide-column storage is reached by swapping repositories, not by the core.
- **An authentication system, billing or AI moderation.** Identity lives on your side.

## The packages

The core is `axiomasoft/chatom`. Each feature package depends on the core and never the other way round.

| Package | Adds | Tutorial |
| --- | --- | --- |
| `axiomasoft/chatom` | The domain, REST API, pipelines, outbox, diagnostics and the TypeScript client entry. | [Quick start](/getting-started/quick-start) |
| `axiomasoft/chatom-attachments` | Uploads behind a storage driver. | [Attachments](/packages/attachments/) |
| `axiomasoft/chatom-webhooks` | Signed outgoing webhooks backed by the outbox. | [Webhooks](/packages/webhooks/outbox-and-relay) |
| `axiomasoft/chatom-broadcasting` | Realtime events after commit. | [Broadcasting](/packages/broadcasting/) |
| `axiomasoft/chatom-presence` | Read receipts, typing and online presence. | [Presence](/packages/presence/) |
| `axiomasoft/chatom-full` | A metapackage of the five above. | [Full stack](/getting-started/full-stack) |
| `axiomasoft/chatom-search` | Message search. | [Plugins](/getting-started/with-plugins) |
| `axiomasoft/chatom-forum` | Forum topics, voting and ranking. | [Forum](/packages/forum/) |
| `axiomasoft/chatom-poll` | Interactive polls. | [Polls](/packages/poll/) |
| `axiomasoft/chatom-voice-message` | Voice messages. | [Voice messages](/packages/voice-message/) |
| `axiomasoft/chatom-testkit` | Test helpers for plugin authors (a dev dependency). | [Writing a plugin](/advanced/plugins) |

On the client side, one npm package, `@axiomasoft/chatom`, holds the REST client, the headless reactive chat, Vue and React kits and an embeddable widget. Feature packages with a UI publish a matching `@axiomasoft/chatom-<name>` package. See [UI kits and the widget](/getting-started/ui).

## The spaces idea

A **space** is a named, isolated chat configuration inside one application. The `default` space is an ordinary messenger on the `chatom_*` tables. A domain space embeds chat into one of your entities — a task, an order, a ticket — with its own tables, models, id strategy, drivers and pipeline overrides, so its messages are physically separate from every other chat. Spaces are defined as provider classes registered in config and scaffolded with `chatom:make-space`. Read [Spaces](/concepts/spaces) for the model and [Add a space](/how-to/add-a-space) for the steps.

## Which path to take

| You are | Start with |
| --- | --- |
| Evaluating chatom | This page, then [Quick start](/getting-started/quick-start). |
| Building an application | [Installation](/getting-started/installation), [Quick start](/getting-started/quick-start), then [Full stack](/getting-started/full-stack) and [UI](/getting-started/ui). |
| Adding a feature package | [Getting started with plugins](/getting-started/with-plugins). |
| Writing a plugin or a bot | [Writing a plugin](/advanced/plugins) and [Building a bot](/advanced/agents). |
| Running chatom in production | [Run workers](/how-to/run-workers), [Monitoring](/operations/monitoring) and [Recovery](/operations/recovery). |

The concepts behind them: [Channels and messages](/concepts/channels-and-messages), [Documents and nodes](/concepts/documents-and-nodes), [Operations and idempotency](/concepts/operations-and-idempotency), [Delivery guarantees](/concepts/delivery-guarantees) and [Realtime vs webhooks](/concepts/realtime-vs-webhooks).

## Requirements

- **PHP** 8.4 or 8.5
- **Laravel** 12 or 13
- A relational database: PostgreSQL 17 or 18 first, MySQL 8.4 or 9.7 supported, SQLite for development
- Node 22 or 24 for the TypeScript packages

The authoritative list is [support-matrix.json](../support-matrix.json).

## Next steps

- [Installation](/getting-started/installation)
- [Quick start](/getting-started/quick-start)
- [Glossary](/concepts/glossary)
- [REST API reference](/reference/rest-api)
