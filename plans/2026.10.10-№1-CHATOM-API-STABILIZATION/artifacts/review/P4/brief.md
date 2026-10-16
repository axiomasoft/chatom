# Review brief — PLAN4 фаза P4 целиком (read-only, без прогонов)

Репозиторий: `/home/vostrikov/projects/packages/chatom`. Не изменяй файлы. Фаза P4 «Квалификация кандидата и заморозка 1.0»
(`plans/2026.10.10-№1-CHATOM-API-STABILIZATION/phases/P4/phase.json`, пункты `phases/P4/P4.1..P4.10.json`, `knowledge/p4-release.json`, `knowledge/release-gate.json`).

## Объём
1. **Дизайн фазы:** `phase.json` (goal, contract, scope, deliverables, batches) и все 10 item-файлов P4.1–P4.10: полнота и порядок, зависимости, проверяемость V-шагов,
   покрытие гейтов G1–G12 и обязательств O4.x, противоречия с `release-gate.json`, `p4-release.json`, решениями D-файлами (`decisions/`, особенно D35, D38).
2. **Выполненное (код):** P4.3 и P4.6 с исправлениями ревью r1.
   `git diff a9ab8807..HEAD -- . ':!plans' ':!tests/Consumer/receipts'`
   Коммиты: `d1030a0d`, `d5aa3b3e` (P4.3), `43ed3d55` (P4.6), `91de54f4`, `f340a6f8` (фиксы r1). Предыдущий раунд: `plans/…/artifacts/review/P4.3-P4.6/r1-verdict.md`
   (не повторяй его закрытые находки; проверь, что исправления корректны и не открыли новых дыр).
3. **Состояние:** P4.1 (CI runner, ждёт владельца: GH Actions billing, внешний gate GH-ACTIONS-RUNNER) и остальные todo. Выполнено P4.3 и P4.6 (`done_with_deviations`).

## Ограничение владельца на прогоны
Разрешено: `git diff/show/log`, `rg`, `cat`, `php8.4 -l`, `bash -n`, `php8.4 scripts/generate-upgrade-guide.php --check`,
`php8.4 vendor/bin/pest tests/Arch/WorkflowPolicyTest.php`, `php8.4 vendor/bin/pest tests/Arch/UpgradeGuideTest.php`, `plan.py show/get/list` (только чтение).
Запрещено: `scripts/t`, `composer test*/check`, полные `--testsuite`, `scripts/test-consumer-install.sh`, docker, `pnpm`/`npm`, сеть, `plan.py` с записью.
Воспроизведение требует запрещённого — `PLAUSIBLE`.

## На что смотреть
1. **Порядок и зависимости:** нет ли цикла или пункта, зависящего от более позднего (P4.4 gate map ↔ P4.5 baseline ↔ P4.7 release ↔ P4.8 freeze ↔ P4.9 qualify ↔ P4.10 tag);
   внешний gate P4.1 блокирует что именно; можно ли двигаться параллельно.
2. **Гейты G1–G12:** у каждого есть владелец-пункт, команда и evidence; release-профиль на `candidate/*` и `v*` не ослабляет PR-gate; матрицы = support-matrix.
3. **Release/supply chain:** P4.7 qualify→build→release, SHA256SUMS, provenance; права `contents: write`/`id-token`/`attestations` только на нужном job; ruleset тегов; необратимость tag v1.0.0
   и защита от тега на неквалифицированном SHA; согласование с P4.3 (SHA-пины, zizmor).
4. **Semver/baseline:** P4.5 baseline-ref v1.0 vs rc.1; bc-gate из базового SHA; policy в `docs/reference/semver-policy.md` vs `UPGRADING.md`, `docs/upgrade.md`, `CHANGELOG.md`, `wire-versioning.md`.
5. **Код P4.3/P4.6:** повторная проверка (SHA-пины, permissions, подавления zizmor, WorkflowPolicyTest, генератор upgrade guide, детерминизм, `--check`).
6. **Дыры плана:** критерии выхода без проверяющей команды, «done» без evidence, deviation без владельца, неучтённый риск (flake mysql, билинг).

## Формат ответа
Первая строка — вердикт `PASS`/`FAIL`. Затем находки по убыванию серьёзности: `### N. Severity — заголовок`, `file:line`, сценарий, воспроизведение или `PLAUSIBLE`.
В конце — кратко что проверено и корректно.
