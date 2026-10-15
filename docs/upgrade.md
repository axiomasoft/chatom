---
title: Upgrading
description: Upgrading to chatom 1.0 from 0.5, and the upgrade policy within 1.x.
---

# Upgrading

This page covers the upgrade from `0.5.0`, the last pre-1.0 release, to `1.0`. Releases before `0.5.0` were
internal and are not covered. The full list of changes is in the [CHANGELOG](https://github.com/axiomasoft/chatom/blob/main/CHANGELOG.md).

## Within 1.x

A minor or patch release needs no code, config, schema or wire change. After every update of any chatom package:

```bash
php artisan chatom:schema:sync   # writes migration files for your non-default spaces, if any
php artisan migrate
php artisan chatom:optimize      # or php artisan optimize
```

A cache written by another package version is ignored and recompiled on every boot until you run
`chatom:optimize`. Install all chatom packages of one application at the same version; they are released in
lockstep. Deprecations follow the [deprecation policy](/reference/semver-policy#deprecation-policy).

## From 0.5 to 1.0

### Data: start from a fresh database

`1.0` replaces every earlier migration with a new schema baseline built from immutable schema steps. There is no
in-place migration of a `0.5` database. Install `1.0` into a new database (or new tables) and move the data you
need with your own export and import; the [data model](/reference/data-model) lists every table and column.

Choose the id strategy, the table prefix and the table map before the first `migrate`. They are recorded per
space, and a later change is rejected as definition drift.

### Composer packages

| 0.5 | 1.0 |
| --- | --- |
| `axioma-studio/chatom` | `axiomasoft/chatom` |
| `axioma-studio/chatom-full` | `axiomasoft/chatom-full` (now the engine alone) |
| `axioma-studio/chatom-delivery` | Part of `axiomasoft/chatom`: enable `chatom.webhooks` in `chatom.modules`; broadcasting is part of `axiomasoft/chatom` |
| `axioma-studio/chatom-attachments` | Part of `axiomasoft/chatom`; enable `chatom.attachments` in `chatom.modules` |
| `axioma-studio/chatom-presence`, `-search` | Part of `axiomasoft/chatom`; list the `presence`, `typing` and `search` groups in `chatom.route.endpoints` to expose their routes |
| `axioma-studio/chatom-push` | Removed. The core keeps the push driver contract and a null driver |
| `chatom/forum`, `chatom/poll`, `chatom/voice` | `axiomasoft/chatom-forum`, part of `axiomasoft/chatom` (enable `chatom.poll` and `chatom.voice-message` in `chatom.modules`) |
| npm `@chatom/vue` and siblings | `@axiomasoft/chatom` (`./vue`, `./react`, `./widget`) and `@axiomasoft/chatom-<package>` |

The platform floor is PHP 8.4 and Laravel 12.

### Names

| 0.5 | 1.0 |
| --- | --- |
| `Chatom\Contracts\Chatable` | `Chatom\Actors\Contracts\Actor` (same three methods) |
| `Chatom\Contracts\UserResolver`, config `user.resolver` / `user.model` | `Chatom\Actors\Contracts\ActorProvider`, config `actors.providers` / `actors.user_model` |
| `Chatom\Contracts\ChatAgent` | `Chatom\Agents\Contracts\Agent` and `AgentHandler`; see [Building a bot](/advanced/agents) |
| Panels: config `panels`, `default_panel`, `chatom:make-panel`, `chatom:panel:migrations` | Spaces: `spaces`, `default_space`, `chatom:make-space`, `chatom:schema:sync` |
| Participants | Members |
| `Chatom\Contracts\<Area>\…`, `Chatom\Models\…`, `Chatom\Services\…` | Module namespaces `Chatom\<Module>\{Contracts,Data,Enums,Events,Exceptions,Models}`; everything else is `Internal` |
| Config `extensions` (extension types) | Plugin nodes, declared with `PluginRegistrar::node()`; see [Writing a plugin](/advanced/plugins) |
| Config `webhooks` in `chatom.php` | `config/chatom-webhooks.php` of the webhooks module |
| Config `idempotency` | Removed. Sends deduplicate on `client_message_id`; plugin operations use receipts |

Messages and channels are written through the module interfaces (`Chatom::messages()->send(...)`); see the
[quick start](/getting-started/quick-start) for every call.

### Configuration

Republish the config (`php artisan vendor:publish --tag=chatom-config --force`) and carry your values over.
Unknown keys and out-of-range values now fail at boot, `0` no longer disables a limit, and only explicit
`unsafe_unbounded` flags lift limits.

### Behavior

- An archived channel is read-only: sends, edits, reactions and pins fail with `ChannelArchivedException`
  (REST `409 channel_archived`) until `unarchive()`. Reading, read receipts and message deletion still work.
- Role changes follow the rank owner > moderator > member > guest: a member can only lower its own role, a moderator
  acts only on lower ranks, and only an owner removes, mutes or demotes another owner.
- Mentions come only from `mention` nodes in the message document; `@name` text no longer creates a mention.
- Ids are looked up only in the spelling chatom generates (`1`, not `01`; lowercase uuid; uppercase ulid). Any other
  spelling is "not found".
- REST write endpoints reject unknown body fields with `422 validation_failed` instead of ignoring them.

### Wire formats

REST errors are RFC 9457 `application/problem+json`. Realtime and webhook payloads use CloudEvents 1.0. Webhooks
are signed with Standard Webhooks v1 headers and `whsec_` keys. History accepts only the signed `next_cursor` and
`prev_cursor`. Update clients and webhook receivers together; see [Wire versioning](/reference/wire-versioning).
