# Changelog

## [Unreleased]

- The standalone `@axiomasoft/chatom-forum` npm package provides the headless client, `/vue` adapter and `/vue/style.css`, with `@axiomasoft/chatom` as its peer dependency.

- Extracted from axiomasoft/chatom. Install with `composer require axiomasoft/chatom-forum`; the forum space keeps its identities, tables, routes, commands and wire format.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
