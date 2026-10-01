# B07-D — P07.5 completion notes

Implemented under the owner's instruction (optimal, lightweight affected checks; independent review of the whole phase afterwards = A07).

## Delivered
- `chatom:schema:{doctor,repair,uninstall}` (`Schema/Internal/Console`), `SchemaDoctor`, `SchemaInspector` (design code from `artifacts/P07-design`, formatted to the live style, PHPStan-typed).
- `DoctorReportBuilder` DOC-SCHEMA slice now runs `SchemaDoctor` (`schema.<kind>` findings; `*-unverified` as warnings; legacy `expected`/`missing` payload kept).
- `SchemaStepRunner::downAtomically()` — uninstall runs each `down()` in a transaction where the grammar has transactional DDL (PostgreSQL).
- Tests: `tests/Integration/Schema/{DoctorClean,DoctorNegativeControls,Repair,RepairProof,Drift,Uninstall,PartialFailure}Test.php`, fixtures `RichStep`, `ProofStep`, `FailingStep`, support `SchemaDoctorHarness`.
- `docs/reference/commands.md` (doctor, repair, uninstall, partial-failure behaviour).
- Fix found by the tests: SQLite `boolean` is declared `tinyint(1)` — `ColumnShape` expected `tinyint` and reported a false `column-type`.

## Checks (logs in `checks/`)
- SQLite `tests/Integration/Schema`: 56 passed, 3 skipped (catalog-only cases).
- PostgreSQL 17 and MySQL 8.4 (disposable containers via `scripts/db-test-env.sh`): the 7 doctor files, 29 passed each (positive proof, negative controls incl. missing-object/column-type, repair refusals, uninstall, partial failure).
- PHPStan whole project: No errors. Pint: pass. `generate-api-manifest.php --check`: 0. docs-claim-gate: 0.
- Affected Arch gates: OwnershipGate, NoRawSavepoint, ApiManifest pass.

## Deviations (explicit)
1. `composer check`, `test:packages`, `test:golden` not run in this item: wide suites run once at P07.6 (last item of the phase); independent review — A07 (D54).
2. `DoctorCapabilitiesTest` and the full DA-03 negative matrix (length/scale/precision/collation/CHECK-expression, FK ON UPDATE/DELETE, deferrability/MATCH) not written; covered: column-type, column-nullable, missing/unexpected column/table/index, space-drift, missing-object, unverified refusal. `DoctorReportBuilderTest` not added (existing builder consumers: webhooks `DoctorCommandTest`).
3. Catalog proof does not cover PK/UNIQUE modifiers or CHECK expression text yet, so a space (it always has `space_state` with a PK) never reaches `findings=0`; the positive proof is on the PK-less `ProofStep` table, and `repair --accept-definition` can only be tested as a refusal.
4. Gate edits: `tests/Arch/NoRawSavepointTest.php` allows `SchemaStepRunner` as a transaction owner; `ProviderRegistrationTest` command list extended; `packages/core/composer.json` owns the three commands and `chatom_space_state` (the table was undeclared since the baseline commit); `php-api.json` regenerated.
5. Unrelated failures seen, not touched: Arch `ApiClassification` (poll → core internals), `ForumStructure`, `L3 companions`, residue inventory, `ProviderRegistration` (`chatom:backfill-message-positions` not registered); webhooks `DoctorCommandTest` "redacts seeded secrets" (`chatom_webhook_endpoints.space` NOT NULL on seed insert). Not compared against a clean HEAD.

# B07-D — P07.6 completion notes

Implemented under the owner's instruction (optimal; independent review of the whole phase afterwards = A07, D54). The wide suites ran once here, as the phase's last item.

## Delivered
- Tests: `TwoSpaceMatrixTest` (M1–M8), `FreshUpgradedTest` (fresh ≡ upgraded, normalized dump `SchemaDump`), `UninstallTest` per component (poll, webhooks, attachments, forum, audit; core refused while dependents are applied), `DoctorCapabilitiesTest`, `RepairProofTest`, Arch `SchemaJsonColumnsTest` + negative fixture `schema-json/StatusJsonStep.php` (allowlist of 16 JSON columns equals the live baseline exactly).
- `scripts/generate-data-model-doc.php` (`--check`, wired into `composer check` as `test:data-model-doc`), generated block in `docs/reference/data-model.md` plus the hand-written query → index table, whose every row is verified against the recorded schema (negative control run); `docs/advanced/schema.md` + nav.
- Product fixes found by the wide suites: forum `?author=` facet filtered on the `ActorRef` object (now `author_type` + `author_id`); `MakeSpaceCommand` returned an enum for `--id`; testkit `CounterHandler` and `SchemaFixtures` (typed actor; fail-closed connection); alias spaces inherit their target's table prefix at compile; `SectionRegistrar` ignores a second registration of the same section; new public SPI `Chatom\Schema\Contracts\SchemaSpaceResolver` so poll no longer imports core internals; `chatom:backfill-message-positions` (removed with the baseline) dropped from `composer.json` owns, the generated exports and the Arch list; `chatom_space_state` declared in `owns`.
- Test repairs for the V1 baseline semantics (~85 tests across root and the attachments, core, forum, poll, presence, webhooks packages): no `space` discriminator column, typed `(type, id)` actor columns and `user:`-prefixed actor keys, spaces own tables only with an explicit prefix, `chatom.table_names` removed, every space has the same schema whatever its features (D-P07-03), outbox keeps its `space` data column. Teardown-safe restoration of config/definitions in tests that make them invalid.
- Rector (`refactor:check`) applied: the 10 pending structural suggestions are now clean.

## Checks (logs in `checks/`)
- `composer test` (SQLite): 902 passed, 16 skipped, 0 failed. `composer test:packages`: green in all 10 packages incl. dependency analyser. `composer test:golden`: 84 passed. `composer analyse`: No errors. `lint:check`, `refactor:check`: clean. API manifest/reference, schema-migration, config-schema, pipelines-doc, data-model-doc and docs-claim gates: ok.
- `tests/Integration/Schema` + `SchemaJsonColumnsTest` on PostgreSQL 17: 85 passed; MySQL 8.4: 84 passed, 1 skipped (PG-only). Disposable containers via `scripts/db-test-env.sh`.

## VERIFY §3.9 (TypeMap / FK / CHECK on PG / MySQL)
- Found and fixed: SQLite `boolean` is declared `tinyint(1)` (false `column-type`).
- PostgreSQL 17 / MySQL 8.4 attest varchar length, decimal scale, timestamp precision, ordinary indexes and ordinary FKs (incl. ON DELETE / ON UPDATE drift) and `amount >= 0`-style CHECK text; a changed CHECK expression, FK action, length, scale or precision is detected and `repair` refuses. PG deferrable FK is `unverified`.
- Still `unverified` (never counted clean): PK and UNIQUE modifiers, `IN (...)` CHECK text, SQLite lengths/decimals/indexes/FKs.

## Deviations (explicit)
1. Independent review: deferred to A07 (owner D54 + instruction); no `review:` line.
2. `p07-facts.php --tree=final`: `table.rows` = 0 and `legacy` = only `loadMigrationsFrom` (as required), but `discriminator.filter` = 6 (all `space_state.space`, the table's own key), and the renamed kinds `array-read`/`property-read-row` remain for event payloads, `space_state` and webhook endpoint `space` (data, not a discriminator). Counts are not zero; classified, not suppressed.
3. DA-03 negative matrix: collation, MySQL unsigned / NOT ENFORCED, PG NOT VALID / MATCH not covered by tests; a space with `space_state` (PK) still cannot reach `findings=0`, so `--accept-definition` is tested as a refusal only.
4. `plan-lint`: 7 pre-existing carrier errors (write-site boundary codes of P07.1–P07.5 completion lines, read-budget of P07.6 bundle, downstream gate P07.3→P07.5); not changed here.
5. Gate edits: `NoRawSavepointTest` allows `SchemaStepRunner` as a transaction owner; `ProviderRegistrationTest` command list; residue inventory shrank (StorageSection entry removed).
