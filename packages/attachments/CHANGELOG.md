# Changelog

## [1.0.0] - Unreleased

- Stream `SweepAttachmentsCommand` via `chunkById(200)` instead of loading all abandoned rows into memory, and restrict client `ImageRenderer` and `MessageAttachments` URLs to `http(s)` without control characters.

- Lock staged attachments in a single ordered query and retain the caller's attachment order when finalizing a message.

- Preserve finalized attachment order with an append-only position column. Validate canonical tokens and per-space upload limits, cap send lists and display names, and use unpredictable storage locators for bigint keys.

- `AttachmentData::$meta` is copied through `ImmutableJson` before storage. A nested mutable object is rejected. The constructor signature is unchanged.

- Declare typed owned HTTP group `chatom.attachments.api`. `chatom.route.disabled_groups` can disable attachment HTTP independently; default routes and middleware are unchanged.

- Declare compiler identities and combine the attachment scaffold/runtime default under one model-binding claim. Explicit host model overrides keep their precedence; no attachment payload or table changes.

- Use snapshots for hydration/purge and channel read ports for uploads. Add `StagedAttachment::forChannel(ChannelId)`; retain `forSend(Channel)` and model relations as deprecated host-only adapters. Storage, media validation and deletion failure semantics remain.

- Attachment finalization reads the immutable `PersistedMessage` identity inside the existing send transaction.

- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `attachments/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- JavaScript now ships as `@axiomasoft/chatom-attachments` with its own framework and CSS exports, build output and a peer dependency on `@axiomasoft/chatom ^1.0.0`. Replace `@axiomasoft/chatom/attachments` imports with `@axiomasoft/chatom-attachments`.

- Extracted from axiomasoft/chatom as axiomasoft/chatom-attachments; PHP namespaces and runtime identities are unchanged.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
