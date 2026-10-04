# P05.2 validation — 2026-09-29

Route: provider-attested Codex implementation/high. Run
`10db14c08c0e2ea243f7421c006142816cdb082d26844e5b58467191d7079872`, attempt 2.
PHP: 8.4.1. Tests use guarded, isolated SQLite in-memory resources.
Owner repaired the baseline/schema and four inaccessible test-storage paths;
the complete accessible repository permission scan now has no violations.

## GREEN checks

- `composer check`: exit 0. Pint, PHPStan, Rector dry-run, API reference,
  config-schema check and root suite: 671 passed, 4 skipped, 4254 assertions.
- `composer test:packages`: exit 0. All package suites and dependency checks:
  attachments 187; broadcasting 10; core 593; forum 225; poll 7;
  presence 73; search 23; voice-message 48; webhooks 79 passed.
  PostgreSQL-only cases skip on SQLite. Testkit dependency check passes.
- `composer test:golden`: exit 0, 84 passed, 1 PostgreSQL-only skip,
  1330 assertions. No golden fixture changes (`git diff -- tests/Golden` empty).
- Configuration/codec/presence focused checks: 21 passed, 50 assertions.
- Runtime-config and residue controls: 4 passed, 600 assertions.
  Baseline shrinks to four core reads, all in the temporary companion Config adapter.
- `php scripts/generate-config-schema.php --check`: exit 0, typed core schema.
- `php scripts/generate-api-manifest.php --check`: exit 0, 3 passed.
- `php scripts/docs-claim-gate.php`: exit 0, 317 fences, 15 claims.
- `git diff --check`: exit 0. No zero-disable comparisons remain in the
  document validator/normalizer. No LegacyRaw bridge or dead `chatom.idempotency` key remains.

Logs: `var/p05-check.log`, `var/p05-packages.log`, `var/p05-golden.log`,
`var/p05-focused.log`, `var/p05-arch-config.log`, `var/p05-api-check.log`.

## Self-check and scope notes

Seventeen core sections; four public settings are SPI CALL; settings and runtime
definitions use promoted parameters. Registry mutation APIs are removed. Spaces
materialize tables/models/ids/connection/actor model and preserve pre-materialization
schema ownership through the codec. Whole-graph round-trip regression passes.
The explicit unsafe switch lifts length/node/byte/depth limits; normal bounds reject zero.

The owner delegated the grants architecture: typed `stringListMap` preserves
`role => list<string>` and records its schema and aggregate role/action diagnostics.
See the resolved grants design finding. No untyped subtree fallback was added.

Core migrations and companion test callers were adapted where the removed core
fallback/mutation APIs made this necessary; companion runtime migration remains P05.3.
The temporary Config adapter retains route accessors backed by typed core settings
and four raw companion getters until P05.3. Bind/scoped lifecycle changes remain P05.5.

The broad authored `idempotency` grep also matches real receipt/wire contracts;
only the explicitly dead configuration is removed. Replay guarantees and public
idempotency keys are preserved. The historical facts generator misclassifies
`Space::settingValue` overrides as config reads; the AST runtime gate is authoritative.
Its other core facts are solely the permitted LegacyRegistration seam.

The residue inventory preserves exact count limits: the attachment field's
cast-to-typed-reader spelling is mapped exactly, and one existing webhook table
default moves from core config to StorageSection with Git-proven historical literal.
No arbitrary new residue or broader matching pattern is admitted.

Install tests now clean up only the migrations they created. Optional OPcache
dependency suppression is applied only when the analyser actually observes that
optional use, avoiding an unused suppression on this runtime without OPcache.
