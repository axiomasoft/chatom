# B07-C — P07.3 + P07.4 completion

Both items ship together in one implementation and one acceptance record.

## Implemented

- Core/audit, attachments, webhooks, poll and forum use their package-owned V1 SchemaComponents and immutable SchemaSteps. The shipped default baseline has 15 migrations; non-default spaces are emitted through schema sync.
- Retired historical delta migrations, schema builders/contributors, extensible ID strategy machinery, backfill tooling and discriminator-based persistence were removed. ID strategies are the closed uuid7/ulid/bigint enum.
- Storage resolves table names, connection and key strategy from the compiled schema. Actor persistence uses explicit type/id pairs, including receipts, audit and forum identities. Transport user IDs are lowered into ActorRef at input boundaries.
- Poll extension/vote models carry their SchemaSpace through hydration and related models; typed ballot identity, foreign keys and cascade isolation are covered by targeted tests.
- Testkit fixtures, schema/golden fixtures, public API/config inventories, generated reference and installation/configuration/extension documentation were adapted. Wire/event goldens were retained; only the explicitly affected schema snapshots changed.

## Owner instruction and validation scope

The owner explicitly requested implementation with lightweight affected checks, no additional SKM review loops, no redundant successful reruns, and independent review in a separate session. This instruction is persisted in `.ai/guidelines/agent-entrypoint.md` and the generated AGENTS.md/CLAUDE.md. It takes precedence over plan/skill review defaults. No independent reviewer or sub-agent was launched.

The original broad Composer/full database validation matrix was reduced to affected checks under this instruction. A complete package suite, complete database matrix, client checks (no client code changed), and phase-level independent review were not run here. No result below claims those jobs were green.

## Recorded checks

All paths below are relative to this directory and contain the actual tool output.

| Check | Result | Evidence |
| --- | --- | --- |
| Schema unit tests | 55 passed, 120 assertions | `checks/unit.log` |
| Space schema rules | 7 passed, 15 assertions | `checks/rules.log` |
| API/schema DDL/migration-order smoke | 12 passed, 48 assertions | `checks/smoke.log` |
| Generator and affected schema tests | 33 passed, 134 assertions | `checks/generator-fixed.log` |
| Typed receipt storage | 11 passed, 51 assertions; one database-specific check skipped on SQLite | `checks/receipts3.log` |
| Forum votes/typed identity | 16 passed, 116 assertions | `checks/forum3.log` |
| Core repositories/read state/membership | 28 passed, 70 assertions | `checks/core-behavior2.log` |
| Stateful extension storage/default models | 58 passed, 167 assertions | `checks/storage3.log` |
| Golden/contracts and isolated poll storage | 83 passed, 1 PostgreSQL-only skip, 2 fixture failures in the initial run; all failed cases were fixed and the two affected classes passed (4 cases, 78 assertions) | `checks/wire-golden.log`, `checks/wire-fixes.log` |
| Real isolated PostgreSQL default-schema snapshot | 1 passed; database identity preflight matched the owned test database; temporary infrastructure cleaned up | `checks/pg-golden.log` |
| Final typed mentions persistence | 6 passed, 13 assertions | `checks/mentions.log` |
| PHPStan for all 917 source files | 0 errors; final mentions changes covered by a subsequent focused analysis, also 0 errors | `checks/analysis-green.log`, `checks/mentions-analysis.log` |
| Pint for affected files, including final edits | Applied formatting successfully | `checks/pint-final.log`, `checks/final-touch-lint.log`, `checks/golden-lint.log` |
| Public API manifest/reference, config schemas | Manifest tests passed; reference OK; five config inventories OK | `checks/manifest-final.log`, `checks/reference.log`, `checks/config-final.log` |
| Frozen migration generator | 15 shipped files match generated output | `checks/migrations-final.log` |
| Documentation claims | 299 fences / 15 claims, no errors | `checks/docs-claims.log` |

## Known validation deviation

The affected Rector dry-run reported structural/style transformations in 139 files (`checks/rector.log`). These suggestions were not applied, because a broad structural refactor and its extra validation contradict the owner's requested implementation scope. Accordingly the item outcome is `closed-deviations`, not a claim that `composer refactor:check` or all original Composer checks passed. Continue any Rector cleanup and independent review in a separate owner-requested session.

## Evidence boundaries

`facts/` is the pre-implementation inventory, retained as before-state evidence. The historical `tests/Golden/rename-map.json` is an approved rename-history artifact; its old symbols are not active schema/runtime code. Detailed doctor changes and the remaining phase items are outside this pair.
