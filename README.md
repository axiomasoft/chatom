<p align="center"><img src="art/logo.png" width="128" height="128" alt="chatom logo"></p>

# chatom

[![CI](https://github.com/axiomasoft/chatom/actions/workflows/ci.yml/badge.svg)](https://github.com/axiomasoft/chatom/actions/workflows/ci.yml)
[![Docs](https://github.com/axiomasoft/chatom/actions/workflows/docs.yml/badge.svg)](https://github.com/axiomasoft/chatom/actions/workflows/docs.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

A chat engine for Laravel 13: channels, members and messages as a typed PHP API and a REST API, in your
own database. Core includes realtime, presence, search and UI clients; feature packages add attachments,
polls, voice-message support, webhooks and a forum.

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

$alice = ActorRef::of('user', $aliceUser->getChatomId());

$channel = Chatom::channels()->create(new CreateChannel(type: 'messaging', createdBy: $alice, name: 'Launch'));
Chatom::messages()->send(SendMessage::text($channel->id, $alice, 'Hello team'));

$page = Chatom::messages()->history(new MessageHistory($channel->id));   // newest first, cursor-paginated
```

## Installation

```bash
composer require axiomasoft/chatom
php artisan chatom:install
# Optional frontend client and Vue/React kits
npm install @axiomasoft/chatom
```

Implement `Chatom\Actors\Contracts\Actor` on your `User` model, then follow the
**[quick start](docs/getting-started/quick-start.md)**. Broadcasting, presence and search ship in core;
the presence, typing and search HTTP endpoints load once `chatom.route.endpoints` lists their group. See
[Realtime and webhooks](docs/guides/realtime-and-webhooks.md).

### Add a feature

Install the server package and, when you use its frontend, the matching npm package. For example:

```bash
composer require axiomasoft/chatom-poll
npm install @axiomasoft/chatom @axiomasoft/chatom-poll
php artisan chatom:schema:sync
php artisan migrate
```

Laravel discovers installed package providers automatically. Use `@axiomasoft/chatom-poll/vue` or
`@axiomasoft/chatom-poll/react` for its renderer. The [installation guide](docs/getting-started/installation.md)
lists every package and its dependencies; webhooks has no npm package, and testkit is a development dependency.

## Features

- **Channels.** Group and direct (1:1) channels, archive and restore, channel presets (`messaging`, `team`,
  `support`) with a role-to-action grant matrix you can override.
- **Members.** Owner, moderator, member and guest roles, role changes, mute, a per-member read position and
  unread counts.
- **Messages.** Structured documents with plugin nodes, edit, soft delete, replies, client-key idempotency,
  cursor-only history, reactions, pins and mentions.
- **REST API.** Versioned routes with RFC 9457 `application/problem+json` errors, OpenAPI and AsyncAPI contracts.
- **Delivery.** A transactional outbox; realtime broadcasting through Laravel broadcasting (Reverb, Pusher,
  Ably) or Redis in core, and signed Standard Webhooks through the optional webhooks package.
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

| Directory / Composer package | npm package | Contents |
|---|---|---|
| [`packages/core` · `axiomasoft/chatom`](packages/core) | `@axiomasoft/chatom` | Kernel, chat domain, REST, agents, outbox, spaces, diagnostics, built-in broadcasting, presence and search drivers; Vue, React and widget clients |
| [`packages/attachments` · `axiomasoft/chatom-attachments`](packages/attachments) | `@axiomasoft/chatom-attachments` | Upload pipeline, attachment table, routes and sweep |
| [`packages/poll` · `axiomasoft/chatom-poll`](packages/poll) | `@axiomasoft/chatom-poll` | Poll nodes, tables and tally rebuilder |
| [`packages/voice-message` · `axiomasoft/chatom-voice-message`](packages/voice-message) | `@axiomasoft/chatom-voice-message` | Voice-message node and ffprobe media probe |
| [`packages/webhooks` · `axiomasoft/chatom-webhooks`](packages/webhooks) | — | Endpoints, deliveries, egress guard, retry and redrive commands |
| [`packages/forum` · `axiomasoft/chatom-forum`](packages/forum) | `@axiomasoft/chatom-forum` | Q&A forum with its own space |
| [`packages/testkit` · `axiomasoft/chatom-testkit`](packages/testkit) | `@axiomasoft/chatom-testkit` | Contract suites and harness (dev only) |

This repository is the development monorepo. Packages start at `1.0.0` and then follow independent SemVer;
feature packages require core `^1.0`. See [Releasing packages](docs/operations/releasing.md).

## Requirements

PHP 8.4 or 8.5, Laravel 13, and PostgreSQL 18 (primary), MySQL 9.7, or SQLite 3.45+ for
development. MariaDB is not supported. Node 26 for the TypeScript packages.

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Report vulnerabilities as described in [SECURITY.md](SECURITY.md), not
in public issues.

## License

MIT. See [LICENSE](LICENSE).
