---
id: D17
date: 2026-10-03
status: accepted
item: P09.1
items: [P09.1, P09.2, P09.3, P09.4, P09.5, P09.6]
supersedes: [D16]
superseded_by: null
---

# D17 — P09: sol executes P09.1, grok executes the rest; cross-model review shape

**Actor:** owner instruction («9.1 пусть делает sol, остальные grok, но с ревью на sol; ревью подумай у каждого пункта или объединять»),
review shape chosen by claude-code/opus/high, 2026-10-03.

## Solution

- P09.1: executor and auto-fix `codex/gpt-6.1-sol/xhigh`; Routing Review `full`; independent reviewer `grok/grok-4.7/high`
  in a fresh session right after the item, before row 10 starts.
- P09.2–P09.5: executor and auto-fix `grok/grok-4.7` at the row effort; Review `none` (self-check, affected tests, negative controls).
- P09.6: one combined read-only review by `codex/gpt-6.1-sol/xhigh` over P09.2–P09.5 and their seams with P09.1.

## Why

- The final reviewer is sol, so it cannot independently review sol's own P09.1; P09.1 is also the riskiest
  item (SSRF boundary, schema step) and P09.2/P09.5 build on it, so its findings must land before them.
- P09.2–P09.5 touch independent seams, each with negative controls; one reviewer with whole-phase context sees
  cross-item gaps (matrix rows for upload and egress assignment) that four separate reviews would split, at a quarter of the sessions.
- Pool: `gpt-6.1-sol` (codex) and `grok-4.7` (grok) both hold `implementation` and `review` roles and support xhigh;
  no row undershoots. Routing classes and efforts are unchanged.

## Consequences

D16 is superseded: its grok executor cell for P09.1 is replaced by sol; rows 10–12 keep D16's cells. Row 9 now carries
Review `full` with a grok reviewer; P09.6 no longer re-reviews P09.1 internals, only its seams with later items.
