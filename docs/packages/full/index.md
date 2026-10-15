---
title: Full bundle
description: The axiomasoft/chatom-full metapackage — the engine in one require; attachments and webhooks are modules of it.
---
<!-- Generated from packages/full/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Full bundle

`axiomasoft/chatom-full` is a metapackage: it has no source and no autoloader, and installs the packages most applications want together with the engine.

```sh
composer require axiomasoft/chatom-full
```

| Package | What it adds |
| --- | --- |
| `axiomasoft/chatom` | The engine: spaces, channels, members, messages, reactions, pins, mentions, the transactional outbox, and the [realtime broadcasting](/packages/core/broadcasting), [presence](/packages/core/presence) and [search](/packages/core/search) adapters. |

The bundle requires the engine at the same version. [Attachments](/packages/attachments/), [webhook delivery](/packages/webhooks/), poll and voice-message are modules of the engine; forum and testkit are separate installs; see [Forum](/packages/forum/), [Polls](/packages/poll/), [Voice messages](/packages/voice-message/) and [Testkit](/packages/testkit/).

After installing, provision every package's tables with `php artisan chatom:schema:sync` and `php artisan migrate`; see [Installation](/getting-started/installation) for the package split.

## Query to index

This package owns no tables. Each member package lists the indexes of its own tables on its page.
