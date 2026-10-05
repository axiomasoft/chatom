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
<!-- swissknifeman:registry sha=273bdbe54ab3 skills=232 -->
<!-- Full index: `skiller status` or generate-hub.sh --target <dir> --full-index. -->
<!-- swissknifeman:hub:end -->
<!-- maind:healthcheck hash=9044f02e957a (managed by maind — do not edit manually) -->
## mAInd — temporary project context and graph

Memory defaults to this project's private scope `project:chatom`. Read `ns:*` or `global`
only for an explicit cross-project request and when the scope is authorized.

Store only short useful temporary context: 48-hour default TTL, 72-hour maximum,
800 characters, at most 8 live entries per scope. Use one replaceable `active-handoff`
for continuity, then forget it when work finishes. Keep plans, decisions, progress,
commit history and durable rules in repository artifacts. Empty memory is normal.

Use `maind health --cwd` for connection symptoms or setup changes; repair with
`maind health --cwd --fix`. A memory outage does not block ordinary repository work.
Project connections: `maind graph --project chatom`.
<!-- /maind:healthcheck -->
