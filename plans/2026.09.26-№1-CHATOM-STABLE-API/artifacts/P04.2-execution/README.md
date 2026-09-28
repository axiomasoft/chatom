# P04.2 execution

P04.2 delivers the stable PHP Application API: ten module contracts, immutable command/query DTOs, model-free views, typed ids, typed actor references and directory/providers, interface-returning `Chatom` accessors, and the Laravel facade. Core, companion packages, docs, examples, scripts, and tests now consume the new contracts without compatibility bridges.

## Contract and compatibility work

- Added public module APIs and internal adapters/view mappers while keeping business rules in the existing services.
- Replaced actor identity with `ActorRef{type,id}` and registered actor providers by type. Unknown runtime actor classes now fail with `UnknownActorTypeException`.
- Preserved version-1 receipt namespaces and fingerprints through the internal `ReceiptActorNamespace` compatibility rule.
- Added message contribution projection so attachments appear in public send, find, and history views. History eager-loads contribution relations once per page.
- Regenerated all package API manifests and reduced the classification baseline from 644 to 572 rows: 80 retired rows and eight exact R6 renames, with no exact P04.2 R2/R5 rows.
- Recorded D-P04-X06 for the public message contribution projection seam.

## Validation

`composer check` passed Pint, PHPStan, Rector, and 626 tests with 4062 assertions; four PostgreSQL-only cases were skipped. Package suites passed 1245 tests with 31 environment skips and green dependency analysers. Golden validation passed 84 tests with 1330 assertions and one PostgreSQL-only skip. API manifests passed 3 tests with 23 assertions; docs checked 15 claims and 327 fences; quality sensitivity, including GATE-API, passed.

The focused API, receipt, attachment, classification, and manifest checks passed 47 tests with 179 assertions. After the final review finding, the Application API suite passed 8 tests with 27 assertions, including a multi-message history assertion that observes exactly one attachment query, and targeted PHPStan reported no errors. Detailed receipts are in `verification.json` and the adjacent logs.

## Independent review

Fresh `cursor/grok-4.7/high` review used two rounds, the item maximum. Round 1 reported three findings: receipt namespace compatibility, absent attachment projection, and permissive unknown-actor fallback. The reviewer confirmed all three repairs in round 2 and reported one additional N+1 finding in message history. The executor repaired it with page-level eager loading and ran the targeted behavioral and static checks above. The terminal review line is `review: cursor/grok-4.7/high findings:1`; the remaining finding is resolved in the final candidate, with no third reviewer round permitted by the item contract.
