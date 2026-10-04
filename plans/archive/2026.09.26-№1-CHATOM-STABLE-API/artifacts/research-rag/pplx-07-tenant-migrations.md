# pplx-07 — perplexity search, 2026-09-26

**Query:** Laravel package that must install its tables into multiple tenant schemas/connections: best practice for versioned per-tenant migrations and plugin-contributed migrations (stancl/tenancy, spatie multitenancy approaches, schema version journal table), deterministic historical migrations

**Answer (verbatim):**

Best practice: make the package own one canonical, ordered set of tenant migrations, then run that same set independently against each tenant connection/schema. Let plugins contribute ordinary, immutable migration files to that set; use Laravel’s migration repository per tenant database/schema as the journal. Add a custom journal only if you need capabilities Laravel’s journal does not provide—especially checksums, plugin identity, or explicit schema-version tracking.

## Recommended design

Keep central/control-plane migrations separate from tenant migrations. Put package-owned tenant migrations in a stable package path, and expose them to the host’s tenant migration runner. Laravel packages can register migrations with loadMigrationsFrom; Stancl’s v4 runner accepts multiple migration paths, so the package path can be included alongside the host and plugin paths. The host owns the orchestration and chooses which tenants to migrate.
For example, the host’s tenant migration path list might conceptually include:
```
[ database_path('migrations/tenant'), base_path('vendor/acme/package/database/migrations/tenant'), // Paths from enabled plugins, in a deterministic order. ]
```
The precise path-registration mechanism depends on the runner and package integration. The important invariant is that the resolved migration set is explicit and identical for every tenant that is meant to run the same product/module set.
Keep the package tenancy-agnostic: its migrations should run on whichever tenant connection/schema the host has made current. Avoid hard-coding a connection name such as tenant inside each migration if the runner already selects the target. Laravel does support a migration-level $connection, but that pins the migration to a named connection rather than following the host’s tenant context.

## Version journal: reuse Laravel’s first

Laravel’s default migrations table records migration names and batch numbers. Its normal workflow is filename-ordered migrations, a status command, and per-database execution; when each tenant database/schema has its own journal, that journal naturally records that tenant’s progress.
That is usually enough for a package with a fixed migration set. A separate “current schema version” integer is not a replacement for the journal: it loses the identity and granularity of individual migrations, complicates retries, and makes partial failure harder to reason about.
Consider a custom journal only when you need data Laravel’s default table does not preserve, for example:
- A checksum per migration to detect someone edited an already-applied migration.
- A stable plugin/module identifier and module version.
- Deployment state such as started, failed, or completed, with error details.
- A migration-set or compatibility manifest for auditing.
If you add those fields, keep Laravel’s migration behavior or implement an explicit migration repository contract; don’t maintain two independent “truths” about which migrations ran.

## Plugin-contributed migrations

Treat plugin migrations as part of the application’s migration set, not as migrations that are generated or rewritten at install time.
- Give each plugin a stable namespace or ID and a dedicated migration directory.
- Require unique, deterministic migration identifiers across core and plugins. Laravel’s migration repository records migration names, so collisions across paths are a practical hazard; names should include a vendor/plugin prefix.
- Sort plugin contributions deterministically, for example by declared dependency order and then stable plugin ID—not filesystem discovery order.
- Freeze each migration after release. Correct mistakes with a new forward migration; do not edit old migrations that existing tenant journals may already mark as applied.
- Define plugin removal explicitly. Disabling a plugin should not silently roll back or drop its tables; removal needs a separately reviewed data/schema policy.
A plugin manifest can declare dependencies and migration paths, but it should resolve to ordinary migration files before execution. That gives operators reviewable diffs and reproducible deploys.

## Deterministic history and rollback

“Deterministic historical migrations” should mean that the same released migration file behaves the same when a new tenant is provisioned later—not that you mutate the current schema definition and replay it as if it were history. Keep old migrations self-contained: avoid branching on today’s config, enabled feature flags, current plugin state, or mutable service behavior. If historical behavior depends on a choice, persist that choice in tenant metadata or make the migration’s intended behavior explicit.
For a new tenant, replay the complete applicable history from a clean database. For an existing tenant, apply only pending migrations. Laravel’s schema dump can accelerate fresh installs, but it is a baseline optimization followed by remaining migrations; it is not a substitute for preserving migration history and ensuring the dump corresponds to the same migration set.
Prefer forward fixes over rollback as a production recovery mechanism. Laravel’s down() is useful for local/test workflows, but rolling back after application code has written data can be destructive or semantically impossible. For risky changes, use expand–migrate–contract: add compatible schema, deploy code that can use both forms, backfill, then remove the old structure in a later release.

## Stancl vs. Spatie

For your package, I’d expose a migration-path provider/registry and a documented host command rather than make the package itself loop tenants. The host’s tenancy integration should select each tenant context; the package contributes immutable migrations. This avoids coupling the package core to either Stancl or Spatie while still allowing first-class adapters.
One caveat: with PostgreSQL schemas inside a shared database, confirm how the chosen runner routes the migration journal. The journal must be isolated per tenant schema (or otherwise keyed by tenant), just like the application tables; a single shared migrations table would incorrectly make one tenant’s applied state look applied for every tenant.

Sources:
1. laravel.com/docs/12.x/migrations
2. v4.tenancyforlaravel.com/migrations/
3. spatie.be/docs/laravel-multitenancy/v4/advanced-usage/making-artisan-commands-tenant-aware
