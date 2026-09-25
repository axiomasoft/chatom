# P12.3 behavioral gate evidence

Candidate `0.5.0`, engine archive `dist/p12.1/php/axioma-studio-chatom-0.5.0.zip` SHA-256 `b8a323f736cf2c928458ef9660d19bdeacc48532da96bc0b74592a3059034817`. The candidate gate binds the archive to current package source SHA-256 `a0dfd900a9d4df1ca72b42ca8d15bb778c6fb819e4fe4a53dd47dc925864ae2b` and archive-listing SHA-256 `4f70c30e65774813411827140b700f2336c634f9f8a031115b9118575151bb95`.

## F12 — security and authorization

The focused security set passed: **140 tests, 582 assertions**. It covers webhook endpoint security and signing, replay/recovery authorization, panel isolation, redaction, outbox/delivery behavior, SSRF-sensitive attachment lifecycle, and command idempotency. Seeded secret markers were absent from packed doctor/repair/redrive/restore JSON.

## Concurrency, crash, retry

PostgreSQL profile: PostgreSQL 16.14, `chatom_test` on `127.0.0.1:15432`, independent actor connections, `CHATOM_TEST_DESTRUCTIVE_OPT_IN=1`. The relevant environment variables were passed directly to Pest; `phpunit.xml` does not override the database connection.

`tests/Feature/Evidence/PostgresMembershipTransitionRaceTest.php` passes: **5 tests, 33 assertions**.

| Scenario | Declared concurrent outcomes | Result |
|:--|:--|:--|
| `role_remove` | `created`, `unauthorized` | green |
| `last_owner` | `created`, `invalid_intent` | green |

The actor translates `ActionNotAllowedException` into its stable reason code, so business rejections are no longer collapsed into `failed`. The test also prepares the audit table used by the transition path.

The prior broader evidence run covered outbox crash, delivery lease, message idempotency/order/revision, reaction/pin, read watermark, direct channel, extension action, and operation-receipt races. The final full Composer suite provides the repository-wide regression result.

## Load

`QueryPathTest`, `JsonFilterAbsenceTest`, `PostgresPlanTest`, and `PostgresContentionTest` retain the accepted workload and ceilings. No new SLO was introduced.

## Docs command

`composer test:docs-claims` is green. The claim manifest uses the P12 `0.5.0` core, comments, full, and forum receipts; its consistency check also verifies the current P12 candidate manifest and engine source hash.
