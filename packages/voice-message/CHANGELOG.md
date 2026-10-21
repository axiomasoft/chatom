# Changelog

## [Unreleased]

- Extracted from axiomasoft/chatom; voice messages now ship as `axiomasoft/chatom-voice-message` with required `ext-fileinfo` and `symfony/process`.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
