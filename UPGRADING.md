# Upgrading

How chatom upgrades are documented. Each release that needs consumer action gets a section here, newest first, named by the version it upgrades to.

## Policy

- Within a major line (`1.x`) a MINOR or PATCH release never requires code, configuration, schema or wire changes beyond running `php artisan chatom:schema:sync`, `php artisan migrate` and `php artisan chatom:optimize`.
- A deprecation is announced in a MINOR release: the symbol carries `@deprecated`, the package `CHANGELOG.md` lists it under `Deprecated`, and this file names the successor and the removal version. It is removed only in the next MAJOR release. See the [deprecation policy](docs/reference/semver-policy#deprecation-policy.md).
- A MAJOR release lists every removal, the replacement and the manual steps. The [SemVer policy](docs/reference/semver-policy.md) defines which surfaces are covered.
- Schema changes are new immutable steps. After updating any package, run `chatom:schema:sync`, then `migrate`, then `chatom:optimize`; a cache written by another package version is ignored and recompiled on every boot until you do.
- Install every chatom package of one application at the same version. The compatibility matrix is in [Compatibility](docs/reference/compatibility.md).

## 1.0.0-rc.1

First release. There is no upgrade path from earlier `0.x` code or databases: install 1.0 into a new database and move data with your own export and import.

1. Install the packages you need; see [Installation](docs/getting-started/installation.md).
2. Run `php artisan chatom:install`, or `chatom:schema:sync` followed by `migrate`. Choose the id strategy, table prefix and table map before the first migration: they are recorded per space and later changes are rejected as definition drift.
3. Run `php artisan optimize` (or `chatom:optimize`) after every package update.

## Upgrading to 1.x from 1.0

No upgrade steps yet. Sections for later 1.x releases are added here when they need consumer action.
