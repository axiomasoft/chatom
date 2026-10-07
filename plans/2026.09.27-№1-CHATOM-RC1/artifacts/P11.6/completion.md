# P11.6 completion — attachment storage key and S3 blob deletion

## Red → green (S3-like disk)

Before the fix (`pathFromUrl()` probing `url('')`), `FlysystemStorageDriverTest` S3-like cases:
`10 failed, 16 passed` — every failure `InvalidArgumentException: Key expected length >= 1`
at `FlysystemStorageDriver.php:106`.

After: `FlysystemStorageDriverTest` `26 passed (93 assertions)`.

## Checks

- V1 `composer test` + `composer deps` (packages/attachments): `215 passed, 1 skipped (691 assertions)`; `No composer issues found`.
- V3 no `url('')` in driver, `php-api.json` and `tests/Golden/rest` identical to `2fe9b154`, Pint, PHPStan, Rector: exit 0.
- V4 `scripts/docs-claim-gate.php`: ok; `generate-data-model-doc.php --check`: ok.
- V2 PostgreSQL 17 — **not green as specified (recorded V2=1)**:
  - passed on pgsql: `ChatManagerRealDriversTest`, `Bench/DirectRunnerTest` (Sweep seeding), `Security/EgressFuzzTest`, `AuthorizationMatrixCoverageTest`, `DocumentLimitsFuzzTest`, `SecretNoLeakTest`.
  - `AuthorizationMatrixSensitivityTest` fails on pgsql (31 cases) with `QueryException: column "id" does not exist` from `select * from "chatom_receipts" order by "id"` — `tests/Support/Security/MatrixFixture.php:244` orders every table by `id`; `chatom_receipts` has none. SQLite tolerates it: the same file passes there (31 passed, 204 assertions). Pre-existing helper bug, file untouched by P11.6.
  - `AuthorizationMatrixTest` full matrix did not finish: >20 min on pgsql, >8 min on SQLite (killed). Attachment rows only (`--filter ttachment`, SQLite): 16 passed.

## Deviation

Finalization keeps a `storage_key` that already contains `://` as the wire `url` (legacy url rows,
root fixtures and testkit `StagedAttachment`); `locator()` would mangle it.

## Not in this item

Bench stand measurement (`pending_after_last_rep` 1000 → 0) — P14.6.
