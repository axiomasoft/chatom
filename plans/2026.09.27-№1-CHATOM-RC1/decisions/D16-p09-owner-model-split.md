---
id: D16
date: 2026-10-03
status: superseded
item: P09.1
items: [P09.1, P09.2, P09.3, P09.4, P09.5, P09.6]
supersedes: []
superseded_by: D17
---

# D16 — P09 model split: grok executes, gpt-6.1-sol reviews

**Actor:** owner instruction («выполнять grok, а ревью на sol»), recorded by claude-code/opus/high, 2026-10-03.

## Solution

Execution-sheet rows 9–11 (P09.1–P09.5) recommend executor and auto-fix `grok/grok-4.7` at the row effort
(xhigh / high / medium). Row 12 (P09.6 Review P09) recommends `codex/gpt-6.1-sol/xhigh` in a fresh session.
Routing classes, efforts and Review shape in `plan.md` §3 are unchanged; only the advisory model cells change.

## Why

The owner chose the split. `grok-4.7` is in the pool with `frontier, implementation, review` roles and
supports `xhigh` (Task `configs/command-routing.json`, provider `grok`), so no row undershoots. Keeping the
reviewer on a different model family satisfies the P09.6 rule «reviewer model ≠ executor model».
