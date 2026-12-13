# Changelog

All notable changes to `axiomasoft/chatom-testkit` are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project adheres to [Semantic Versioning](https://semver.org/).

## [1.0.0] - Unreleased

- Preserve active query logs during nested captures. When logging starts disabled, clear the temporary log after capture, including any previous entries. Continue walking PostgreSQL plans after malformed entries.

- Describe unsafe database refusals through Packman's coded-error contract while preserving RuntimeException compatibility and diagnostic messages. Publish the error catalogue and a closed empty configuration schema.

- Enable SQLite foreign-key checks, preserve materialized fixture table mappings, and exclude the incompatible ParaTest 7.28.0 runner.

- Use an explicit bounded name for the Counter fixture's composite unique index on MySQL and PostgreSQL, preserving its message/slug/instance uniqueness.

- Register the Counter stored-source check through `HealthCheckDefinition` with its existing `chatom.testkit.stored-sources` identity and unchanged finding code/severity.

- Counter fixtures use the owner store/action contracts, composite message/slug/instance keys and namespaced `chatom.testkit.stored-sources` diagnostics. Snapshot/Reference/Both policies retain their create/edit semantics; fixture schema includes its node slug for isolation.

- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `testkit/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- JS forum contract fixtures now import `@axiomasoft/chatom-forum/vue`; the forum workspace is a development dependency only.

### Added

- `HandlerContractTestCase::unauthorizedCallerCanViewChannel()` (default `true`): `test_unauthorized_writes_nothing` now expects 403 for a refused caller who can view the channel and 404 only when the fixture says it cannot, instead of accepting either. A handler that answers 404 on a visible channel now fails; override the hook to `false` for a fixture whose refused caller sits outside the channel.
- Initial release candidate.
- Laravel Boost skill `chatom-plugin-testing`.

### Changed

- JS node contract fixtures import the standalone `@axiomasoft/chatom-attachments`, `@axiomasoft/chatom-poll` and `@axiomasoft/chatom-voice-message` Vue/React entrypoints; these workspace packages are development dependencies only.
- `PluginContractTestCase::graph()` declares `GraphView`; existing overrides returning `CompiledPluginGraph` remain covariant and return the original concrete graph. The shipped `extensionsFixture()` helper declares `NodeRegistryView`, and `spaceRegistryFixture()` accepts and returns `SpaceRegistryView`, preserving concrete registry objects, argument names and behavior.
- Harness orchestration uses supported core testing ports and public Laravel contracts; shipped Composer autoload fixtures are checked by the package dependency gate.
- Shared configuration and viewer projection fixtures are autoloaded from `fixtures/` for independent package suites.

- `PackageTestCase` keeps the SQLite in-memory schema between `RefreshDatabase` tests of one process (each test still runs in its own rolled-back transaction) instead of rebuilding it before every test.
