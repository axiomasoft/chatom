---
id: D21
date: 2026-10-04
status: accepted
item: P10.2
items: [P10.2, P10.3]
supersedes: []
superseded_by: null
---

# D21 — P10.2 / P10.3 execution and owner-requested review

## Solution

The owner explicitly requested Grok 4.7/high at 500k and a comprehensive review of each completed item, including adjacent findings. Execute one read-only whole-item pass for P10.2 and one for P10.3, preserving full diff/new files, verdict, configuration/result receipt and repair disposition. This overrides D19's item-review deferral and the Task default of a separate review item for this authorized workset. P10.7 remains the later phase review. Do not repeat successful broad checks or independent reviews without a material new risk.

The canonical PHP84 commands run with the verified host PHP 8.4 CLI and Composer's PHP 8.4 child runtime. Tests use the existing isolated SQLite :memory: harness and test-owned temporary files. PostgreSQL-only cases retain skips.

The literal P10.2 whole-repository `X-Chatom-` scan includes the unrelated host-defined X-Chatom-Actor convention. Narrow the acceptance scan to webhook protocol headers (Event, Event-Id, Delivery-Id, Timestamp, Key-Version, Destination, Signature), removed SignatureVerdict and old protocol marker, in packages/tests/docs. Preserve the wider scan as diagnostic evidence. P10.3's literal `'error' =>` scan also matches DoctorCommand's console-output severity selector; this console key is outside HTTP wire. Acceptance scans HTTP serializers and middleware, preserving the whole scan diagnostically.

The new whsec_ validation necessarily updates all webhook fixtures, including root integration/security/golden support, to encoded deterministic test keys. Informational headers remain unsigned. Existing rotation increments the endpoint revision and suppresses deliveries staged under the old revision; conformance creates fresh deliveries after rotation. This work does not change concurrency, egress, retries or DLQ policies.

Generic HttpException preserves its original HTTP status and headers. Known 401/403/404/405/413/422/429/503 statuses map to stable codes, including request_too_large and service_unavailable; remaining client failures use request_failed and server failures internal_error. This preserves upload-size, maintenance and CSRF/gateway statuses without exposing exception text. Domain 5xx detail follows D19: exception message in app.debug, generic outside debug. The builder renders the supplied safe detail without applying a second masking policy.

P10.3 also covers the existing recovery snapshot producer (RecoveryReader/RecoveryService/EloquentRecoveryReader): it bypasses JsonResource and previously discarded actor types. Snapshot members/messages/reactions and removed members now carry typed ActorRef objects, with `removed_members` replacing the ambiguous id list. Presence online output carries ActorRef too. This changes pre-RC wire representations while retaining lookup, authorization, pagination and recovery behavior. The core explicitly declares illuminate/auth and symfony/http-kernel, now used by exception rendering. Existing REST golden snapshots, the docs claim fixture pointer and their member sort rule follow the wire change.

The conformance negative controls mutate the aggregate in memory to remove one operation and mutate an actual problem response header to application/json. Both fail with the expected operation/media-type identity without editing published package documents during tests. The lifecycle static-property gate permits only the two testkit recorder properties explicitly required by P10.3; the runtime-package prohibition and its negative controls remain. Coverage is finalized within the full scenario after reset, so Pest random ordering cannot invalidate coverage. Installed-package documents remain the testkit helper default; root tests select the generated aggregate explicitly.

P10.3 package dependency validation also found ext-ctype unused in webhooks after P10.2 replaced the old secret validator. Remove that stale requirement at its owning package (incidental repair); signing behavior remains unchanged. Composer full-suite checks use COMPOSER_PROCESS_TIMEOUT=900 because the existing 300-second default interrupts the root suite.

The completed comprehensive P10.3 Grok pass reported two findings (verdict retained verbatim). R1 is repaired by preserving framework status and adding the above codes; integration tests cover 413 before route binding, 503 Retry-After, 419 and 502. R2 is repaired by moving masking to the domain renderer with the D19 debug boundary; tests cover debug=true/false. The reviewer assumed ChatomException validates message safety, but its constructor validates context only; production masking is therefore retained. Unknown Throwable/HttpException messages remain generic even in debug.

The full composer check completed GREEN before these final review repairs (2296 tests, 37 skips), and all package checks passed. Validate the final small repair with affected Pint/PHPStan/Rector, live conformance and domain error tests, golden tests and generated contracts/API gates. Retain both the full baseline and final repair logs; do not repeat the successful six-minute suite solely for bookkeeping. No second independent review is required by the owner's one-pass scope.

## Why

Honor the owner-requested whole-item review and prove changed wire output without treating unrelated internal conventions as emitted webhook/HTTP errors.

## Consequences

P10.7 remains open. Published producer contracts change before rc; unrelated owner work and lifecycle policies remain outside scope.
