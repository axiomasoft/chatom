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
<!-- swissknifeman hub: stub — скиллы и task-команды подключаются нативно; индекс и правила приоритета здесь не дублируются. -->
<!-- swissknifeman:registry sha=5b8274432dfe skills=232 -->
<!-- Полный индекс: `skiller status` или generate-hub.sh --target <dir> --full-index. -->
<!-- swissknifeman:hub:end -->

<!-- maind:healthcheck hash=595ca028b24a (managed by maind — не редактировать вручную) -->
## ⚠ ПРИОРИТЕТ №1 — связь с mAInd (общая память + граф)

Перед началом работы убедись, что проект подключён к хабу **mAInd**. Это критично:
без связи изменения этой сессии **не попадут** в общую память и граф — в истории
разработки появятся невосстановимые пробелы, и дальнейшие связи будет не вывести.

1. Проверь связь: `maind health --cwd`
2. Если статус `partial` / `standalone` — почини: `maind health --cwd --fix`
   (поднимет демон памяти и допишет MCP-серверы хаба в этот проект).
3. Приступай к задаче только при статусе `connected`.

Память **общая** (демон mAInd), scope этого проекта — `project:chatom`; факты всей экосистемы — в
scope `global`. Связи проекта с остальными: `maind graph --project chatom`.
<!-- /maind:healthcheck -->
