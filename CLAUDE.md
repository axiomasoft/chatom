<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->

# Chatom

- Edit this context only in `.ai/guidelines/agent-entrypoint.md`, then run
  `bash scripts/build-agent-docs.sh`.
- This is a Laravel package monorepo with TypeScript clients. Keep the PHP core
  transport-agnostic and preserve the boundaries in `docs/architecture/`.
- Put PHP package code under `packages/<name>/`, PHP tests under the existing
  `tests/` suites or package-owned `packages/<name>/tests/`; keep TypeScript clients
  under `packages/<name>/js` and applications under `apps/`.
- Treat public contracts, wire formats, migrations, package dependencies, and
  exported client APIs as SemVer surfaces.
- Keep dependencies pointing toward the core. Feature packages may use only its
  public contracts and declared extension points; packages do not write to tables
  owned by another package.
- For plan work, start at `plans/ACTIVE.md`; otherwise open only the documents
  needed for the task.
- Preserve unrelated worktree changes. Validate the affected scope with the
  relevant Composer checks (`lint:check`, `analyse`, `refactor:check`, `test`)
  and client package checks where applicable.
- For large tasks, prioritize implementation with lightweight affected checks.
  Defer independent review to a separate owner-requested session; do not add
  SKM review loops or repeat successful checks solely for workflow ceremony.
  Expand validation only for a concrete risk or failure. The owner's instruction
  takes precedence over skill and plan review defaults.

<!-- swissknifeman:hub:start -->
<!-- swissknifeman hub: stub — skills and task-commands are connected natively; index and priority rules are not duplicated here. -->
<!-- swissknifeman:registry sha=00a04505cea0 skills=232 -->
<!-- Full index: `skiller status` or generate-hub.sh --target <dir> --full-index. -->
<!-- swissknifeman:hub:end -->
<!-- maind:healthcheck hash=01a36e7bfcef (managed by maind — do not edit manually) -->
## ⚠ PRIORITY №1 — connection with mAInd (shared memory + graph)

Before starting work, make sure that the project is connected to the hub **mAInd**. This is critical:
without communication changes this session **will not hit** to shared memory and the graph to history
development, irreparable gaps will appear, and further connections will not be drawn.

1. Check connection: `maind health --cwd`
2. If the status `partial` / `standalone` — fix: `maind health --cwd --fix`
   (will raise the memory daemon and add MCP-hub servers to this project).
3. Proceed with the task only when the status `connected`.

Memory **general** (demon mAInd), scope of this project - `project:chatom`; facts about the entire ecosystem - in
scope `global`. Project connections with others: `maind graph --project chatom`.
<!-- /maind:healthcheck -->
