---
title: Introduction
description: What chatom is, what it leaves out, how the packages fit together and where to start.
---

# Introduction

<!-- source: composer.json, packages/*/composer.json, packages/*/package.json, docs/support-matrix.json -->

**chatom** is a self-hosted chat engine for Laravel. It gives you the chat domain (channels, members and
messages) as a typed PHP API and a REST API, stores everything in your own database, and leaves identity,
transport and UI choices to you.

## What you get

- **Channels.** Create, update, archive and delete. Direct (1:1) channels are deterministic: opening one twice
  returns the same channel. List views read the stored `last_message_at` and `member_count`.
- **Channel types as configuration.** The `messaging`, `team` and `support` presets each carry a role → action
  grant matrix. Override them or add your own in config.
- **Members.** Roles (owner, moderator, member, guest), role changes, mute, removal and read state.
- **Messages.** One write path through an ordered operation pipeline, edit, soft delete, cursor-only history and
  deduplication on a client key. Content is a structured [document](/concepts/documents-and-nodes) that plugins
  extend with their own nodes.
- **Reactions, pins and mentions.** Idempotent reactions with a stored summary, pins, and parsed mentions with a
  per-actor mention list.
- **Your identity.** chatom has no users table. Any model that implements `Actor` can be a member: a user, a
  bot, an agent.
- **A REST API** with `application/problem+json` errors, and a TypeScript client with Vue and React kits and an
  embeddable widget.
- **A transactional outbox.** Events are recorded in the same transaction as the write and delivered after
  commit. See [Delivery guarantees](/concepts/delivery-guarantees).
- **Spaces.** A space embeds chat into one of your entities (an order, a ticket, a project) with its own tables,
  id strategy and drivers. See [Spaces](/concepts/spaces).

## What chatom is not

- **A WebSocket server.** It publishes events through Laravel broadcasting (Reverb, Pusher, Ably) or Redis; you
  run the transport.
- **A hosted service.** Data stays in your database.
- **An authentication system.** You decide who the acting actor of a request is.

## Packages

The core is `axiomasoft/chatom`. Feature packages depend on the core and never on each other.

| Package | Adds |
| --- | --- |
| `axiomasoft/chatom` | The domain, REST API, pipelines, outbox, diagnostics, TypeScript client |
| `axiomasoft/chatom-attachments` | [File attachments](/packages/attachments/) behind a storage driver |
| `axiomasoft/chatom-webhooks` | [Signed outgoing webhooks](/packages/webhooks/outbox-and-relay) |
| `axiomasoft/chatom-broadcasting` | [Realtime events](/packages/broadcasting/) after commit |
| `axiomasoft/chatom-presence` | [Typing and online presence](/packages/presence/) |
| `axiomasoft/chatom-full` | A metapackage of the five above |
| `axiomasoft/chatom-search` | [Message search](/packages/search/) |
| `axiomasoft/chatom-forum` | [Forum topics, voting and ranking](/packages/forum/) |
| `axiomasoft/chatom-poll` | [Polls](/packages/poll/) |
| `axiomasoft/chatom-voice-message` | [Voice messages](/packages/voice-message/) |
| `axiomasoft/chatom-testkit` | [Test helpers](/advanced/testing-plugins) for plugin authors (dev only) |

## Where to start

| You are | Read |
| --- | --- |
| Evaluating chatom | [Quick start](/getting-started/quick-start), [Comparison](/comparison) |
| Building an application | [Installation](/getting-started/installation), [Quick start](/getting-started/quick-start), [Use cases](/guides/use-cases), [Realtime and webhooks](/guides/realtime-and-webhooks), [Frontend](/guides/frontend) |
| Adding a feature package | [Feature packages](/guides/feature-packages) |
| Writing a plugin or a bot | [Writing a plugin](/advanced/plugins), [Building a bot](/advanced/agents) |
| Running chatom in production | [Run workers](/guides/run-workers), [Monitoring](/operations/monitoring), [Recovery](/operations/recovery) |

## Requirements

PHP 8.4 or 8.5, Laravel 12 or 13, PostgreSQL 17 or 18 (recommended), MySQL 8.4 or 9.7, or SQLite for
development. Node 22 or 24 for the TypeScript packages. The full matrix is on
[Compatibility](/reference/compatibility).
