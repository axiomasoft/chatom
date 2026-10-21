---
title: Attachments
---
<!-- Generated from packages/attachments/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Attachments

Install `axiomasoft/chatom-attachments`; it registers with the engine. To switch it off, list `chatom.attachments` in `chatom.plugins.disabled`.

```sh
composer require axiomasoft/chatom-attachments
npm install @axiomasoft/chatom @axiomasoft/chatom-attachments
```

The npm package supplies optional Vue and React renderers. Then provision the server component for every space:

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

Core exposes file contracts; this package supplies the upload implementation. A space or channel type switches the capability with the open `features` map (`Space::feature('attachments', false)`, `chatom.channel_types.<type>.features.attachments`). Voice-message uses core's file SPI and does not require this plugin.

See [Attachments](/packages/attachments/attachments) for usage.

## Upload authority and storage keys

HTTP and direct PHP uploads require the channel’s `SendMessage` grant before a
staging row or file is written. Muted members and roles without that grant
receive `action_not_allowed` (HTTP 403). Membership that permits viewing alone
does not grant upload authority.

Storage keys use `chatom/<space-segment>/<channel-id>/<opaque-token>`. The resolved
space name is normalized to a slug (an empty slug becomes `default`); both the
space segment and channel id must match `[A-Za-z0-9_-]{1,128}`. The upload filename
is metadata only. Deletion and temporary URL generation reject traversal, absolute
paths, control characters and locators outside `chatom/`. An invalid locator leaves
its sweep row available for repair and retry. Finalized attachments are never swept.

`chatom:doctor` includes the `attachments.signed-url` check. A disk without
`providesTemporaryUrls()` raises a warning: the storage driver returns its ordinary
URL, so the host must supply access control or configure a disk with signed URLs.

## Query to index

Which index serves which query, for the tables this package owns. The full list lives in [Query to index](/reference/data-model#query-to-index).

| Query | Table | Index |
| --- | --- | --- |
| Attachment staging cleanup | `attachments` | `state_created_at_idx` |
