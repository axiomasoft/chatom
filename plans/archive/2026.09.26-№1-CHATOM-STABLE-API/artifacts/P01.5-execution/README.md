# P01.5 — execution evidence

47 live REST routes, 78 REST response goldens (success and one error for every mutation), 20 event goldens and one PostgreSQL schema golden: 99 JSON snapshots. Coverage checks compare live route methods/names and event families against the manifest; message.sending is explicitly excluded as a pre-commit application hook. Fifteen events are captured from real actions/broadcast payloads or actual webhook delivery envelopes; the five ephemeral viewer/presence/typing envelopes follow the approved design and are marked synthetic in the manifest.

Two independent update passes produced identical bytes for all 99 goldens (determinism-final.json). Both PG17 and PG18 full private suites passed (1851 tests, 11 skips, 8493 assertions), including SchemaGoldenTest. SQLite golden suite passes with its explicit PostgreSQL-only schema skip. PostgreSQL generated NOT NULL names are canonicalized, nullability and constraint rows stay characterized.

Only recovery body.members is sorted by user_id: the reader has no ORDER BY and membership identity is user_id. The manifest documents that exception. All other lists retain order. Bare forum category/tag seeds use persistence because no public creation action exists; topic/message/poll and HTTP responses use real package APIs. Attachment upload and event delivery need committed transactions and use DatabaseMigrations; other HTTP cases use RefreshDatabase.

The empty rename-map v1 acts on expected snapshots only. Negative controls prove response field drift gives a readable diff, removed coverage fails, a dead map entry fails, applying channel_id -> space_channel_id changes expected files and fails against unchanged code, and CI cannot update snapshots. Logs: golden-controls.log.

Controlled affected-file copies select poll plus root/analysis/architecture/baseline without forum, and core plus all eight reverse dependents (nine package suites total). Evidence: affected-controls.json. Node 22 and 24 each ran the complete client script from clean copies with no dist/node_modules, including shared fixtures, all builds, typecheck and tests (node22.log/node24.log). Root composer check passed including lint, analysis, Rector and full SQLite tests (1825 pass/37 skips). Raw UUID/ULID/timestamp audit has no matches.

self-check: GREEN. No public response names were changed; expected-only rename controls use disposable copies.
