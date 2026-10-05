---
id: D25
date: 2026-10-05
status: accepted
item: P10.7
items: [P10.7]
supersedes: []
superseded_by: null
---

# D25 — Close the completed P10 review finding with affected checks

## Solution

The owner explicitly instructed: “точечно закрывай что дал аудит до green. Без новых аудитов”. The one requested independent P10.7 review is complete with one Major CONFIRMED finding R1, owned by P10.3. Apply D22: repair that finding in its owning code, add the HTTP regression, run affected checks, and close P10.7 on GREEN implementation evidence without another independent review.

Amend the former read-only P10.7 scope only for ReceiptContentionException::fromQuery and tests/Integration/ErrorContractTest.php. Replace the raw driver message on the wire with a stable safe retry message; preserve HTTP 409, receipt_contention, SQLSTATE and the original exception chain. No schema, signature, dependency or migration change. Original broad validation remains evidence for unchanged surfaces; final validation is limited to the affected HTTP/concurrency tests, style, static analysis, source refactor dry-run and contract/API inventory checks. Rector normally targets packages/core/src; its source-only affected check preserves existing test-helper cleanup debt. Test changes are checked by Pint and Pest.

Archive the completed automatic-review request unchanged as request.superseded-D25.json (SHA-256 `50f4fba681bc58a5569740aef00033d039e617ca21ddfa49ac617a75d1c6dfaa`). Preserve the authentic Grok FINDINGS output and receipt; no independent GREEN is claimed. The current verdict documents the repair and GREEN acceptance under this explicit owner instruction. Do not launch another review, phase audit or P11 work. Runtime reducers retain ownership of terminal journal and generated views.

## Why

R1 exposes SQL and request bindings in a retryable HTTP 409 because only server errors are masked by the renderer. A safe message at the exception factory fixes the concrete disclosure without masking unrelated useful client errors. The regression exercises the production problem renderer with debug both enabled and disabled, and proves internal diagnostics survive.

## Consequences

P10.7 closes once all affected checks pass. Retain the original independent finding and prior successful broad validation. No release, push or tag is authorized.
