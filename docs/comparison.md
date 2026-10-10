---
title: Comparison with other Laravel chat packages
description: How chatom compares with musonza/chat, Wirechat, Chatify, cmgmyr/messenger and RTippin/messenger, and when to pick which.
---

# Comparison with other Laravel chat packages

chatom is an engine: a chat data model, its rules and its APIs, without a mandatory UI. Most Laravel chat
packages are either a ready-made messenger UI or a small set of conversation models. Pick by what you need to own.

Facts about other packages were checked on **2026-10-09** against their Packagist pages, READMEs and official
docs (linked below). Corrections are welcome as issues.

## At a glance

| | chatom | [musonza/chat](https://github.com/musonza/chat) | [Wirechat](https://github.com/wirechat/wirechat) | [Chatify](https://github.com/munafio/chatify) v2 | [cmgmyr/messenger](https://github.com/cmgmyr/laravel-messenger) | [RTippin/messenger](https://github.com/RTippin/messenger) |
| --- | --- | --- | --- | --- | --- | --- |
| Shape | Engine + PHP API + REST API; optional UI kits | Models + PHP API; optional routes | Livewire messenger UI | Messenger UI (Vue 3) + JSON API | Thread models | Backend suite + JSON API |
| Latest release | `1.0.0-rc.1`, not yet on Packagist | v6.15.2 (2026-07) | v0.6.0 (2026-07) | 2.0.0-beta.2 (2026-07); v1 security-only | 2.32.0 (2026-03) | v1.24.0 (2025-03) |
| Laravel / PHP | 12–13 / 8.4+ | 12–13 / 8.0+ | 11–13 / 8.2+ | 11–13 / 8.2+ | 5.5–13 / 7.2+ | 8–12 / up to 8.4 |
| Participants | Any model via `Actor`; bots and guests | Any models, mixed | Any models, mixed | Users | Users | Any models |
| Direct and group | Yes; direct ids are deterministic | Yes | Yes | Yes | Group threads | Yes |
| Roles and permissions | Owner, moderator, member, guest; grant matrix per channel type | No | Group admins | Group roles | No | Group admins |
| Reactions, pins, mentions | Yes, yes, yes | Reactions | No (a like action sends a ❤️ message) | Not documented | No | Reactions |
| Attachments | Package (`chatom-attachments`) | As message data | Yes | Yes | No | Yes |
| Read state | One read cursor per member | A read flag per message per participant | Read timestamp per participant | Read receipts | Last read per participant | Per participant |
| Realtime | Package (`chatom-broadcasting`) over Laravel broadcasting or Redis | Not built in | Laravel broadcasting | Any Laravel broadcaster, Reverb included | Not built in | Built in |
| Webhooks | Signed Standard Webhooks from an outbox | No | No | No | No | No |
| Idempotent writes | Client key on send; receipts for plugin operations | No | No | No | No | No |
| Isolated chats per entity | Spaces: own tables per host entity | No | No | No | No | No |
| UI | Optional Vue/React kits and a web component | No | Yes (Livewire + Tailwind) | Yes (Vue 3) | No | No |

## When to choose which

- **You want a working messenger page this week** and your stack is Livewire: Wirechat. On Vue, or if you
  want a full UI with a JSON API for mobile: Chatify v2 (beta). chatom's kits are a toolkit, not a finished
  messenger.
- **You need conversations attached to a few models with minimal surface**: musonza/chat or cmgmyr/messenger
  are smaller, older and widely installed (hundreds of thousands of installs for musonza/chat).
- **Chat is part of your product's domain**: support tickets, order threads between buyer and seller, team
  chat inside an admin panel, bots that answer in channels. chatom gives you a typed API you build on, role
  grants per channel type, separate tables per host entity (spaces), idempotent writes, and an outbox that
  feeds realtime and webhooks after commit, so a rolled-back transaction never notifies anyone.
- **You need calls, bots and a broad feature set today on Laravel 12**: RTippin/messenger, noting that it has
  had no release since March 2025.

## Where chatom is weaker

- **Not released yet.** `1.0.0-rc.1` is installed from source; the others are on Packagist with years of
  production use.
- **Higher floor.** PHP 8.4 and Laravel 12 or 13. The others also run on older PHP and Laravel releases.
- **No turnkey messenger.** You assemble the UI from the kits or write your own against the REST API.
- **More concepts.** Spaces, plugins, operations and an outbox are worth learning only when chat is a core
  part of your product.

## Transport is not a chat package

[Laravel Reverb](https://reverb.laravel.com) is a WebSocket server, not a chat model: it carries events but
stores no channels, members or messages. chatom's broadcasting package publishes after-commit events through
Laravel broadcasting, so Reverb, Pusher or Ably carry them; see [Realtime and webhooks](/guides/realtime-and-webhooks).
Hosted chat services (Stream, Sendbird, TalkJS) keep your messages on their servers; chatom keeps them in your
database.

## Sources

- musonza/chat: [Packagist](https://packagist.org/packages/musonza/chat), [README](https://github.com/musonza/chat#readme)
- Wirechat: [Packagist](https://packagist.org/packages/wirechat/wirechat) (`namu/wirechat` is abandoned in its favour), [docs](https://wirechat.namuio.com/docs/installation)
- Chatify: [Packagist](https://packagist.org/packages/munafio/chatify), [version guide](https://chatifyphp.com/docs/upgrading)
- cmgmyr/messenger: [Packagist](https://packagist.org/packages/cmgmyr/messenger), [2.32.0 release](https://github.com/cmgmyr/laravel-messenger/releases/tag/2.32.0)
- RTippin/messenger: [Packagist](https://packagist.org/packages/rtippin/messenger), [README](https://github.com/RTippin/messenger#readme)
