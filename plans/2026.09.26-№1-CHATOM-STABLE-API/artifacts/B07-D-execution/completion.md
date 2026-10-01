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
