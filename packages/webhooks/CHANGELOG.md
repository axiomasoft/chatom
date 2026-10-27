# Changelog

## [1.0.0] - Unreleased

- Migrate the purge veto to `MessagePurgeParticipant` with immutable message identity; pending/leased delivery blocking and delivery/egress behavior remain.

- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `webhooks/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- Extracted from axiomasoft/chatom. Install with `composer require axiomasoft/chatom-webhooks`; PHP cURL is required.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
