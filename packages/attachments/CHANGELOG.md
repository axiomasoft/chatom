# Changelog

## [Unreleased]

- Extracted from axiomasoft/chatom as axiomasoft/chatom-attachments; PHP namespaces and runtime identities are unchanged.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
