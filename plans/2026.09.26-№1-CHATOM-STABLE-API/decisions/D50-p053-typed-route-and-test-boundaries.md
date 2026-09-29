---
id: D50
date: 2026-09-29
status: accepted
item: P05.3
items: [P05.3]
supersedes: []
superseded_by: null
---

# D50 — typed routing and test-only framework writes

Execution choices under the owner's architecture delegation; product scope remains the P05.3 removal of the temporary Config adapter and strict runtime-read gate.

## Решение

- Companion route files still consume Config prefix/middleware. Promote the existing immutable RouteSettings from core Internal to Configuration/Data with Spi CALL, update all callers, and remove the old class without alias. This is the same typed value, not a second reader or an Internal import across packages. Route prefixes, middleware order and wire/API paths are unchanged. Regenerate public manifests/reference and test routes/golden.
- The strict gate preserves exactly the original three raw-reader/registration/testing seams. Testkit's app-key/database setup performs framework-only test-time writes, not runtime reads. Recognize only literal app.key/database.* writes (including interpolated database.connection names) via the actual config repository. Negative controls prove that raw database reads and chatom writes in testkit are still rejected. No baseline, update mode or whole-testkit exemption remains.
- Settings are injected into ordinary services; model/framework/static seams resolve typed settings. Space providers use the already compiled SettingsLookup to avoid recursive definitions loading. Queued jobs retain serializable identifiers and resolve the current typed policy at execution.
- Attachment override helpers validate the entire supplied map/list, including with unsafe enabled, before returning a bound/null. The optional space identifier supplies accurate diagnostic paths without teaching core about companion keys.
- Generated attachment schema/docs retain the existing `AttachmentType::Voice` wire value. Exact glossary preserve entries cover those enum occurrences only, following the existing enum exceptions; package naming rules and negative controls remain unchanged.

Public removals and the RouteSettings replacement are recorded in generated contracts; no compatibility bridge or weakened validation is introduced.

## Почему

Companions need the existing route values without importing core Internal or retaining a generic raw-config facade. Typed value ownership provides that seam. Test harness framework writes are not product runtime reads; narrow AST controls preserve this distinction without exempting a package. Whole-map validation prevents unsafe flags or unused override entries from concealing malformed configuration.
