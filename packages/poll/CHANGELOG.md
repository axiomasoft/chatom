# Changelog

## [1.0.0] - Unreleased

- Lock poll rows in `PollHandler`, replace O(N) vote recounting with incremental delta tallying and nested savepoint duplicate-vote handling, reject unknown actions with 422 and authorize author/moderator close actions, batch `PollStateStore::readMany()` queries by chunk, group mixed actor types cleanly in `projectForViewer()`, and sort canonical poll keys consistently with `SORT_STRING`.

- Resolve the space once per batch of poll states and skip noncanonical message IDs before querying storage.

- Repair tallies in their owning space with strict numeric drift checks, preserve authored poll content, and keep closed polls and multiselect votes consistent across both UI adapters.

- Tally repair restores zero-vote option IDs from the authoritative message document and removes invented tally keys. Ballots and the authored closed state are preserved; legacy rows without a matching document node retain their existing option keys.

- Declare schema, projection and `chatom.poll.stored-sources` health identities explicitly. Stored-source findings retain `DOC-STORED-001`, Info severity and owner-only counts.

- Migrate Poll persistence, batch reads, actions and receipt projection to `NodeStateStore`/`ExtensionHandlerV2`. Configuration comes from `MessageSnapshot.content`; accumulated tallies survive edits and replay reads current state without repeating a vote. Tables, node IDs and wire shapes are unchanged.
- Register `chatom.poll.stored-sources`: `DOC-STORED-001` reports Poll-owned legacy source types without rewriting them; unavailable schema is reported as skipped.
- Vote aggregation uses current locked reads in 500-row chunks, keeping memory bounded when a poll has many voters.

- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `poll/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- JavaScript now ships as `@axiomasoft/chatom-poll` with its own framework and CSS exports, build output and a peer dependency on `@axiomasoft/chatom ^1.0.0`. Replace `@axiomasoft/chatom/poll` imports with `@axiomasoft/chatom-poll`.

### Changed

- Extracted from axiomasoft/chatom as axiomasoft/chatom-poll; namespaces, plugin activation and stored data remain unchanged.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
