# Changelog

All notable changes to `axiomasoft/chatom` are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Core compilation rejects spaces that enable `attachments` without a registered `MessageFileSource` with the compile diagnostic `CAP-FILES-002`; custom file providers satisfy the requirement. The wire error code remains `invalid_configuration`.
- `AgentTrigger::withInvocation()` and `invocationKey()` bind a stable, tenant-aware handler invocation key before enqueue for external-call deduplication; queued agent jobs use the same key for their one-hour uniqueness lock. Enqueue after commit is best-effort; execution after enqueue is at-least-once.
- `chatom.route.enabled` (`CHATOM_ROUTES`, default `true`) disables core, plugin and optional REST routes for headless hosts while preserving domain operations and commands.
- `Operations\Pipeline\CoreStages` exposes stable core anchor constants for `StageDefinition::before()` and `after()`; their operation and phase placements are frozen by an architecture snapshot.
- Initial release candidate.
- `php artisan chatom:about` (`--json`) and a Chatom section in `php artisan about`.
- Laravel Boost guidelines and the `chatom-development` and `chatom-plugin-development` skills.

### Changed

- Compile errors (configuration, plugin graph, plugin, schema, pipeline) share one format: a counted header, one problem per line, a `Fix:` hint and a `Docs:` link to `docs/operations/errors.md`. Problem lines, `problems()`, `codes()` and error codes are unchanged.
