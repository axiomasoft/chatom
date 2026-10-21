# Changelog

## [1.0.0] - Unreleased

- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `poll/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- JavaScript now ships as `@axiomasoft/chatom-poll` with its own framework and CSS exports, build output and a peer dependency on `@axiomasoft/chatom ^1.0.0`. Replace `@axiomasoft/chatom/poll` imports with `@axiomasoft/chatom-poll`.

### Changed

- Extracted from axiomasoft/chatom as axiomasoft/chatom-poll; namespaces, plugin activation and stored data remain unchanged.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
