---
id: D23
date: 2026-10-04
status: accepted
item: P10.5
items: [P10.5]
supersedes: []
superseded_by: null
---

# D23 — Owner instruction: long-running review liveness and P10.5 resume

## Solution

The owner explicitly requested recording the long-running-review defect in SKM roadmap, monitoring reviewer liveness periodically rather than stopping solely on elapsed time, excluding unsuccessful/incomplete transports from attempt budgets, and immediately executing the P10.5 review that previously failed to finish.

Owner evidence: “в SKM в roadmap/ НАДО эту проблему описать, ревью может долго выполняться, надо просто периодисески простукивать его, что он не завис. И неудачная попытка не считается за попытку. Потом сразу выполняй аудит, котовый не уложился”.

This authorizes the owning Task source repair and resumption of the exact P10.5 candidate with the selected independent Grok 4.7/high/500000 route. The prior two incomplete receipts remain immutable historical diagnostics; they consumed zero completed review rounds and do not require another owner grant. The earlier waiting-owner checkpoint is resolved by this explicit instruction. No independent GREEN, scope waiver or completed extra-round grant is fabricated. P10.6/P10.7 implementation remains outside this invocation.

## Why

The first transport imposed a 600-second elapsed deadline on active review; the second counted response notifications as turns and stopped at 21. A separate two-incomplete-attempt cap then escalated validated implementation despite zero completed verdicts. Task source repair 344d8d7c uses native process/route/activity probes every 30 seconds, inactivity timeout, no default Task turn cap and completion-only round accounting. Qualification passed 1381 tests, one existing skip, generated projections and canon conflicts.

## Consequences

Record: SKM roadmap/2026-10-04-long-running-review-liveness.md. Resume exact packet-5416b74d6551ac92e5b264a3 and candidate f052c5898a695183ad5460115532e1d25b5621aba8bffeb50f207b2ef78f4ec9; retain original product validation and diagnostic history. A heartbeat proves activity, not review acceptance. Wait for authentic end_turn, complete usage and verdict before claiming completion. No release, push or tag is authorized.
