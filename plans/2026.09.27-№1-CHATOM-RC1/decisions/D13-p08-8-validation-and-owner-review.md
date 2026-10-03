---
id: D13
date: 2026-10-03
status: accepted
item: P08.8
items: [P08.8]
supersedes: []
superseded_by: null
---

# D13 — P08.8 validation alignment and owner-selected reviewer

**Actor:** codex/gpt-6.1-sol/high. Owner steering: «ревью делай на grok 4.7»,
«свой тяжелый ревью не запускай». The requested independent review runs read-only on xai/grok-4.7;
there is no executor heavy review or extra SKM review loop.

## Solution

The current write contract deliberately rejects outdated node versions. The consumer seeds one v1
message through `Messages::send()` under a frozen historical v1 external plugin in a separate PHP
process, replays it to check one award/event, restores the current v2 plugin, then proves lazy read
and eager upgrade. The test never writes a core-owned table directly. This aligns the plan's
«send v1 → read v2» scenario with the established send/version boundary rather than weakening it.

SQLite `schema:doctor` returns 90 catalog/identity limitations as `unverified` on the real baseline.
Requiring literal `findings=0` for this driver would falsely assert full catalog proof. The consumer
retains raw doctor JSON and its exit code, accepts only the same four limitation kinds used by
the public Plugin contract, and requires zero structural findings. PostgreSQL/MySQL full doctor
proof remains the existing package contract; no doctor implementation or repair gate is weakened.

The declared full Composer check remains required. Failed checks are retained with their diagnostics;
affected repairs are validated before final closure. The source boundary gate is expanded with AST
resolution and an actual internal/unclassified negative control. The Laravel comments example gate
is scoped to its named consumer, so installed external-example vendor/test files are not mistaken
for that reference app's source.

## Scope inventory

Add D12's testkit file, `tests/Arch/Support/ExampleBoundary.php`, its negative fixture,
`tests/Consumers/Laravel/ExampleSurfaceTest.php`, the frozen historical consumer fixture and the
new consumer receipt to P08.8's Files. These are integration/validation support for the authorized
external plugin, not another package feature. `chatom-full` never requires the example.

## Why

Owner steering explicitly chooses Grok 4.7 and excludes executor heavy review. The existing versioned-write contract and SQLite catalog limits require honest evidence for this consumer scenario; neither core validation nor schema doctor guarantees are weakened.
