<p align="center"><img src="art/logo.png" width="128" height="128" alt="chatom logo"></p>

# chatom

[![CI](https://github.com/axiomasoft/chatom/actions/workflows/ci.yml/badge.svg)](https://github.com/axiomasoft/chatom/actions/workflows/ci.yml)
[![Docs](https://github.com/axiomasoft/chatom/actions/workflows/docs.yml/badge.svg)](https://github.com/axiomasoft/chatom/actions/workflows/docs.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

A chat engine for Laravel 12 and 13: channels, members and messages as a typed PHP API and a REST API, in your
own database. Realtime, webhooks, attachments, search and UI are optional packages around it.

- Your users stay yours. Any model implements `Actor`; bots and guests are actors too.
- Every write (send, edit, react, add a member) runs through one ordered pipeline in one transaction, with
  idempotency keys, and records its events in an outbox that is delivered after commit.
- Spaces embed separate chats into your own entities (an order, a ticket) with their own tables.

```php
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Facades\Chatom;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\SendMessage;

$alice = ActorRef::of('user', $aliceUser->getKey());

$channel = Chatom::channels()->create(new CreateChannel(type: 'messaging', createdBy: $alice, name: 'Launch'));
Chatom::messages()->send(SendMessage::text($channel->id, $alice, 'Hello team'));

$page = Chatom::messages()->history(new MessageHistory($channel->id));   // newest first, cursor-paginated
```

## Installation

```bash
composer require axiomasoft/chatom
php artisan chatom:install
```

Implement `Chatom\Actors\Contracts\Actor` on your `User` model, then follow the
**[quick start](docs/getting-started/quick-start.md)**. For realtime, webhooks, attachments and presence in one
step, require `axiomasoft/chatom-full` instead; see [Realtime and webhooks](docs/guides/realtime-and-webhooks.md).

Until the first stable release, set `composer config minimum-stability RC` and `composer config prefer-stable true`
first.

## Features

- **Channels.** Group and direct (1:1) channels, archive and restore, channel presets (`messaging`, `team`,
  `support`) with a role-to-action grant matrix you can override.
- **Members.** Owner, moderator, member and guest roles, role changes, mute, a per-member read position and
  unread counts.
- **Messages.** Structured documents with plugin nodes, edit, soft delete, replies, client-key idempotency,
  cursor-only history, reactions, pins and mentions.
- **REST API.** Versioned routes with RFC 9457 `application/problem+json` errors, OpenAPI and AsyncAPI contracts.
- **Delivery.** A transactional outbox; realtime broadcasting through Laravel broadcasting (Reverb, Pusher,
  Ably) or Redis, and signed Standard Webhooks, as optional packages.
- **Spaces.** Isolated chat configurations per host entity, each with its own tables, id strategy and drivers.
- **Extensibility.** Plugins add message nodes, pipeline stages, channel types, routes and drivers through a
  typed registrar. Bots plug in as actors.
- **Operations.** `chatom:doctor`, scoped repair, schema status and drift checks, Octane-safe state.
- **Frontend.** `@axiomasoft/chatom`: a typed REST client, a headless reactive chat, Vue and React kits and an
  embeddable widget.

## Documentation

| | |
|---|---|
| Getting started | [Introduction](docs/getting-started/introduction.md) · [Installation](docs/getting-started/installation.md) · [Quick start](docs/getting-started/quick-start.md) |
| Concepts | [Channels and messages](docs/concepts/channels-and-messages.md) · [Members and grants](docs/concepts/members-and-grants.md) · [Spaces](docs/concepts/spaces.md) · [Documents and nodes](docs/concepts/documents-and-nodes.md) · [Delivery guarantees](docs/concepts/delivery-guarantees.md) · [Glossary](docs/concepts/glossary.md) |
| Guides | [Use cases](docs/guides/use-cases.md) · [Send and edit messages](docs/guides/send-and-edit-messages.md) · [Authorize actors](docs/guides/authorize-actors.md) · [Add a space](docs/guides/add-a-space.md) · [Realtime and webhooks](docs/guides/realtime-and-webhooks.md) · [Feature packages](docs/guides/feature-packages.md) · [Frontend](docs/guides/frontend.md) |
| Reference | [Configuration](docs/reference/configuration.md) · [Commands](docs/reference/artisan-commands.md) · [REST API](docs/reference/rest-api.md) · [Events](docs/reference/events-and-commands.md) · [API layers](docs/reference/api-layers.md) · [SemVer](docs/reference/semver-policy.md) |
| Advanced | [Plugins](docs/advanced/plugins.md) · [Bots](docs/advanced/agents.md) · [Pipelines](docs/advanced/pipelines.md) · [Performance](docs/advanced/performance.md) · [Operations](docs/operations/diagnosis.md) |
| More | [Upgrading](docs/upgrade.md) · [Comparison with other Laravel chat packages](docs/comparison.md) · [Roadmap](ROADMAP.md) |

## Packages

| Package | Contents |
|---|---|
| [`axiomasoft/chatom`](packages/core) | The engine: channels, members, messages, REST API, pipelines, outbox, spaces, diagnostics |
| [`axiomasoft/chatom-full`](packages/full) | Metapackage: the engine with attachments, webhooks, broadcasting and presence |
| [`axiomasoft/chatom-attachments`](packages/attachments) | File uploads behind a storage driver |
| [`axiomasoft/chatom-broadcasting`](packages/broadcasting) | Realtime events after commit |
| [`axiomasoft/chatom-webhooks`](packages/webhooks) | Signed outgoing webhooks from the outbox |
| [`axiomasoft/chatom-presence`](packages/presence) | Typing, online presence and read receipts |
| [`axiomasoft/chatom-search`](packages/search) | Message search |
| [`axiomasoft/chatom-forum`](packages/forum) | Forum topics, answers, voting and moderation |
| [`axiomasoft/chatom-poll`](packages/poll) | Polls as message nodes |
| [`axiomasoft/chatom-voice-message`](packages/voice-message) | Voice messages |
| [`axiomasoft/chatom-testkit`](packages/testkit) | Test helpers and contract suites for plugin authors (dev only) |

This repository is the development monorepo; the packages are released in lockstep under one version.

## Requirements

PHP 8.4 or 8.5, Laravel 12 or 13, and PostgreSQL 17/18 (primary), MySQL 8.4/9.7, or SQLite 3.45+ for
development. MariaDB is not supported. Node 22 or 24 for the TypeScript packages.

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Report vulnerabilities as described in [SECURITY.md](SECURITY.md), not
in public issues.

## License

MIT. See [LICENSE](LICENSE).
