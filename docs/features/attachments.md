---
title: Attachments
---

# Attachments

Install `axiomasoft/chatom-attachments`, then provision its component for every space:

```sh
php artisan chatom:schema:sync
php artisan migrate
```

Default-space migrations ship with the package. Other storage owners receive thin migrations through schema sync. Configure table names through `Space::tables()` or the default space's `chatom.table_names` overrides before migrating.

## The plugin

`Chatom\Attachments\AttachmentsServiceProvider` is auto-discovered and registers `Chatom\Attachments\AttachmentsPlugin` (id `chatom.attachments`). The plugin contributes:

| Contribution | Value |
| --- | --- |
| capability | `attachments`, enabled by default, diagnostic code `CAP-ATT-001` (`CAP-ATT-010` when a space disables it) |
| stages | `attachments.validate`, `attachments.persist` on `message.send` |
| message contributor | the `attachments` field of a send and of every message read |
| node | `chatom.image` (render-only, points at an attachment of its message) |
| driver | the `flysystem` storage driver; the default while `chatom.drivers.storage` is the core fallback |
| default model | `chatom.models.attachment` (the host's own `chatom.models.attachment` wins) |
| route and command | `POST channels/{channel}/attachments`, `chatom:attachments:sweep` |

Core knows no attachments: a space or channel type switches the capability with the open `features` map (`Space::feature('attachments', false)`, `chatom.channel_types.<type>.features.attachments`). Disabling `chatom.attachments` through `chatom.plugins.disabled` also requires disabling `chatom.voice-message`.

See [Attachments](/features/attachments-and-search) for usage.
