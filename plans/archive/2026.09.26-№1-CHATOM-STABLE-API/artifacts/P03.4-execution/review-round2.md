Round 2 is a delta recheck only: I’ll confirm the ADR line, re-hash the candidate against the staged tree, and inspect the new tool.patch plus exception/tool-control evidence against D41.**review: cursor/grok-4.6 GREEN**

Round **2 of 2** (final). Read-only delta recheck. Model selector **cursor-grok-4.6-high**. Session ID **`741848f5-9a32-4fcc-ab75-b1e6aa9f91c7`**. Executor remains `codex/gpt-6-sol/high`. Acceptance: `quality:code-review`.

## Candidate identity

Updated [candidate.json](plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03.4-execution/candidate.json) matches the staged index and [var/p03/P03.4/candidate.patch](var/p03/P03.4/candidate.patch):

- `base` / `HEAD` = `c81bff933c952ac43ed2742380a61fa8b66451f2`
- `git write-tree` / `candidate_tree` = `24e5abca1f8a2519f11df55991f6628d5c41f1d2`
- cached diff SHA-256 = `576a40c41072b921f86118a8a153c4426aaa1a9181e91193537ea6bd0694defc` (824533 bytes; patch file identical)

`tool.patch` is not in the 386-file staged product tree.

## Round-1 finding — closed

**F1 Major** is fixed. [docs/reference/adr/0001-package-structure-canon.md](docs/reference/adr/0001-package-structure-canon.md) line 88 now forbids `room`, `conversation`, `plugin`, `addon` only. `member` is gone, so the ADR no longer bans the live `Chatom\Members\*` tree. The rest of that historical ADR is otherwise unchanged except the intended G06 `chatom.extensions` → `chatom.nodes` on line 16. Dropping the discarded synonym `participant` from that parenthetical is the authorized repair shape (remove the mistaken prohibition; do not keep a forbidden baseline synonym). No collision remains.

## Generator / D41 (tool.patch + exceptions + controls)

The 45-line generator delta in [tool.patch](plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03.4-execution/tool.patch) matches D41:

- G03 composed with S02: `DefaultChatSpace` → `DefaultSpaceProvider`
- G06 channels include `js` as well as php/docs
- Exact-rule lookahead now allows PHP `->` (`(?![A-Za-z0-9_]|-(?!>))`)
- `preserveExceptions` runs before generic G matching; verify loads `term-exceptions-extra.tsv` and uses the same equal `from`/`to` line predicates, including contains needles rewritten by other in-scope rules (so a G09 `chatom.extensions` contains still hits the post-G06 `chatom.nodes` line)
- Exception table is still G01/G04/G06/G09 only (no baseline-rule rows). Equal `from`/`to` preserves setup-php `extensions`, media `voice`, and the G01 residue identity. Unequal G04 rows still rewrite `DeliveryAttempt` → `DeliveryOutcome` on listed lines; generic G04 remains `WebhookDeliveryAttempt`
- [tool-controls.php](plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03.4-execution/tool-controls.php) / [tool-controls.log](plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03.4-execution/tool-controls.log): GREEN for `->` references, file/line preservation, added-domain negative control, and path isolation

## Unchanged from round 1

Actor/Agent/ActorProvider stay rename-only (no registry/ActorRef). Config/compiler/wire/TS `nodes` stay aligned. Golden identity, residue limits, and recorded Composer/JS/PG suites are reused as GREEN. Docs claim positive/negative remain `{ok: true}`.

No blockers, majors, or still-open original findings.
