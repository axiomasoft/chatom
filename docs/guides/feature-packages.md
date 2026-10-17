---
title: Getting started with plugins
description: Add a feature package to a chatom installation, see how its plugin is discovered, switch it off with configuration and verify what it contributes.
---

# Getting started with plugins

<!-- source: packages/core/config/chatom.php, packages/poll/src/PollPlugin.php, packages/poll/src/PollServiceProvider.php, packages/core/modules/forum/src/ForumPlugin.php, packages/core/src/Operations/Internal/Console/PipelinesCommand.php -->

Everything beyond the core in chatom is a **plugin**: a class that declares what a package adds — schema, document nodes, pipeline stages, operations, drivers. Each feature package ships exactly one. This tutorial installs a feature package, shows how to confirm it is active and how to switch it off. Writing a plugin of your own is covered in [Writing a plugin](/advanced/plugins).

## 1. Install a feature package

Poll is a small module of the engine package that adds an interactive poll node and two tables. It ships inside `axiomasoft/chatom`; there is nothing more to install. Switch it on with its plugin id:

```sh
# config/chatom.php: 'modules' => ['chatom.poll'],
php artisan chatom:schema:sync
php artisan migrate
```

`chatom:schema:sync` writes the poll migrations for every registered space, not only the default one.

You do not register anything. The package's service provider is auto-discovered and registers its plugin (`Chatom\Poll\PollPlugin`, id `chatom.poll`) with the plugin registry. chatom compiles all registered plugins into one immutable graph the next time definitions are compiled.

The other feature packages work the same way:

| Package | Plugin id | Adds |
| --- | --- | --- |
| `axiomasoft/chatom` (attachments module) | `chatom.attachments` | Uploads and attachment validation. |
| `axiomasoft/chatom` (forum module) | `chatom.forum` | Forum topics, voting and ranking. Requires attachments. |
| `axiomasoft/chatom` (poll module) | `chatom.poll` | The poll node. |
| `axiomasoft/chatom` (voice-message module) | `chatom.voice-message` | Voice-message node. Requires attachments. |
| `axiomasoft/chatom` (webhooks module) | `chatom.webhooks` | Outgoing webhooks. |

Broadcasting, presence and search are plugins too (`chatom.broadcasting`, `chatom.presence`, `chatom.search`), but they ship inside `axiomasoft/chatom` and are always registered; their HTTP endpoints load only when `chatom.route.endpoints` lists them (see [Core adapters](/packages/core/)).

A plugin names no other plugin. Attachments, voice-message, poll, forum and webhooks are modules: they run only when `chatom.modules` lists their plugin id (see [Enabling modules](/advanced/plugins#enabling-modules)).

## 2. See what a plugin contributes

Plugins add **stages** to operation pipelines. List the stages of an operation with:

```sh
php artisan chatom:pipelines message.send
```

Each line shows the operation, the phase, the stage id and the class that runs it. Stages that belong to a plugin carry its prefix, and stages that apply only to some channel types show their condition:

```text
message.send  validate      attachments.validate              Chatom\Attachments\Internal\Pipeline\ValidateAttachments
message.send  validate      forum.content-limits              Chatom\Forum\Internal\Pipeline\ContentLimitsStage  [channel_types=forum_topic]
message.send  after_commit  broadcasting.publish-message-created  Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated
```

Run `php artisan chatom:pipelines` without an argument to list every operation, including the ones a plugin adds itself, such as `forum.create-topic`. Poll adds a document node rather than stages, so use `php artisan chatom:schema:status` to see its tables and send a poll message (below) to see the node accepted.

## 3. Send something the plugin added

A poll is an `extension` node in a message document. Send one over REST:

```bash
curl -X POST https://app.test/api/v1/chatom/channels/{channel}/messages \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{
    "content": {
      "schemaVersion": 1,
      "type": "doc",
      "content": [{
        "type": "extension",
        "attrs": {
          "ext": "chatom.poll",
          "instanceId": "p1",
          "version": 1,
          "fallbackText": "Poll: Tabs or spaces?",
          "data": {
            "question": "Tabs or spaces?",
            "options": [
              { "id": "tabs", "label": "Tabs" },
              { "id": "spaces", "label": "Spaces" }
            ]
          }
        }
      }]
    }
  }'
```

Without the poll package, or with the plugin disabled, the same request is rejected with `422 message_rejected` and `"reason": "content_invalid:extension_not_registered:chatom.poll"`. Voting and the live tally are described in [Polls](/packages/poll/).

## 4. Switch a plugin off

List the plugin id in `config/chatom.php`:

```php class=illustrative
'plugins' => [
    'disabled' => ['chatom.poll'],
],
```

A disabled plugin contributes nothing: its stages, nodes and operations leave the graph, Existing poll nodes in stored messages are not destroyed. They are read back as `unknown` nodes, and clients show their fallback text. See [Documents and nodes](/concepts/documents-and-nodes#unknown-nodes).

A change to `plugins.disabled` recompiles the graph even when definitions are cached. Run `php artisan chatom:optimize` afterwards to refresh the cache.

## 5. Remove a package

1. Disable the plugin and deploy, so no new data is written.
2. Decide what happens to its data. chatom never drops the tables of a package by itself. `php artisan chatom:schema:uninstall --space=default --component=poll` removes one component's tables and **destroys their data**; it needs `--force` in production. See [Schema commands](/operations/schema).
3. Remove the package with `composer remove`.

## Where next

- [UI kits and the widget](/guides/frontend)
- [Writing a plugin](/advanced/plugins)
- [Extension points](/reference/api-layers#extension-spi)
