# P08.2 — Independent review

**Reviewer:** `claude-code/opus` via subagent `chatom-reviewer` (fresh context, read-only, no executor reasoning; inputs: item spec, §Ex-7, diff,
Validation logs) — plan.md §2 fallback for a non-frontier executor. The execution-sheet pool model `codex/gpt-6.1-sol/xhigh` was not used.
Run in-item because the item contract declares the review as Validation carrier E19 and a carrier is binding (CLAUDE.md defers *optional*
review loops; it does not amend a declared carrier).

review: claude-code/claude-opus-5-5 GREEN (2 rounds)

## Round 1 — findings:4 (all fixed in this item)

| Severity | Finding | Fix |
|:--|:--|:--|
| HIGH | Upgrade chains rewrite node `data` only; rows of a `ChildState` node keep old-version `data` (mixed keys on read, stale row after edit) | `NODE_CHILD_STATE`: `ChildState` stays at version 1 without upgraders (`PluginGraphCompiler::checkChildState`, D07 X11); docs/CHANGELOG |
| MED | `NodeActions::resolve()` ignored the version/unknown policy (action reached a handler of a rolled-back plugin) | `interactiveDefinition()` refuses a node whose `NodeVersioning::standing()` is not `ok` (`extension_not_interactive`); `NodeActionVersionTest` |
| LOW | `chatom:nodes:upgrade` did not enforce `max_content_bytes` on the upgraded document | `DocumentValidator::enforceByteBound()` applied; oversized → `invalid`, exit 1; `UpgradeNodesCommandTest` |
| LOW | A slug declared twice by one plugin was deduplicated silently (first wins) | `PLUGIN_DUPLICATE_CONTRIBUTION node <slug> (<id>, <id>)`; `NodeDefinitionGraphTest` |

## Round 2 — GREEN

All four fixes verified by re-reading the code and running `tests/Unit/Documents` + `tests/Feature/Documents` (62 passed) and the per-package suites.
