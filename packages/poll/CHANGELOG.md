# Changelog

## [Unreleased]

### Changed

- Extracted from axiomasoft/chatom as axiomasoft/chatom-poll; namespaces, plugin activation and stored data remain unchanged.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
