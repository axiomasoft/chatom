# Changelog

## [1.0.0] - Unreleased

- Post operations acquire core channel/seat/message handles before owner writes. Hide/restore use `MessageTransitionsV2`, preserve revision guards and record core intents with Forum moderation rows atomically. The internal `ModeratedPost` fact carries an immutable snapshot; HTTP responses keep their existing view shape. Archived channels reject moderation writes through the new write authorization contract; flagging and read access remain available.
- Send projections consume immutable `PersistedMessage` instead of the deprecated model-backed `SentMessage`.

- After-commit rerank, search and audit stages declare `Effects::Dispatch` explicitly instead of legacy `External`. Stage ids, ordering, execution, tables and wire formats are unchanged; durable delivery work is a separate guarantee.
- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `forum/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- The internal schema binding uses the application contract from `illuminate/contracts`; the package no longer requires `laravel/framework` directly.

- The standalone `@axiomasoft/chatom-forum` npm package provides the headless client, `/vue` adapter and `/vue/style.css`, with `@axiomasoft/chatom` as its peer dependency.

- Extracted from axiomasoft/chatom. Install with `composer require axiomasoft/chatom-forum`; the forum space keeps its identities, tables, routes, commands and wire format.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
