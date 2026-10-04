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

## Why

Honor the owner-requested whole-item review and prove changed wire output without treating unrelated internal conventions as emitted webhook/HTTP errors.

## Consequences

P10.7 remains open. Published producer contracts change before rc; unrelated owner work and lifecycle policies remain outside scope.
