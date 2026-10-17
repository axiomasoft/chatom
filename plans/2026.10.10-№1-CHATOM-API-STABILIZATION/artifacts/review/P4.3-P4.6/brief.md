# Review brief — PLAN4 P4.3 + P4.6 (read-only, без длинных прогонов)

Репозиторий: `/home/vostrikov/projects/packages/chatom`. Не изменяй файлы. Объём:
- P4.3: `git diff d1030a0d^..d5aa3b3e -- .github scripts/ci-gate.sh scripts/workflow-lint.sh tests/Arch/WorkflowPolicyTest.php tests/Fixtures/Workflows`
- P4.6: `git show 43ed3d55 -- UPGRADING.md composer.json docs scripts tests`
Без `plans/`.

## Ограничение владельца на прогоны
Разрешено: `git diff/show/log`, `rg`, `cat`, `php8.4 -l`, `bash -n`, `php8.4 scripts/generate-upgrade-guide.php --check`, один файл Pest ≤ 2 мин
(`vendor/bin/pest tests/Arch/WorkflowPolicyTest.php`, `vendor/bin/pest tests/Arch/UpgradeGuideTest.php`).
Запрещено: `scripts/t`, `composer test*/check`, полные `--testsuite`, `scripts/test-consumer-install.sh`, docker, `pnpm`/`npm`, сеть, установка zizmor.
Воспроизведение требует запрещённого — помечай `PLAUSIBLE`.

## Что сделано
**P4.3.** Все внешние actions закреплены по SHA, образы gitleaks/actionlint — по digest; минимальные `permissions`; в ci.yml jobs `workflow-security` (zizmor 1.31.1)
и `codeql`, оба в gate (`scripts/ci-gate.sh`); `WorkflowPolicyTest` + негативные фикстуры. Отклонения: 9 cache-poisoning находок zizmor подавлены инлайн с причиной
(template-injection исправлен); postgres/mysql service images без digest (матрица); zizmor из PyPI wheel с sha256; dependabot.yml не менялся.
**P4.6.** `scripts/generate-upgrade-guide.php` пишет раздел 1.0.0-rc.1→1.0 в `docs/upgrade.md` (`composer docs:upgrade`, `--check` в `docs:check`);
`semver-policy.md` — граница совместимости 1.0.0; `UpgradeGuideTest`; указатель в UPGRADING.md; в consumer-сценарий core-minimal добавлены `config:show`, `migrate:status`.
Отклонение: внутренние типы не перечислены (правила upgrade-map).

## На что смотреть
1. Пины: есть ли `uses:` без SHA, расхождение SHA↔комментарий версии, tag-like ref, reusable workflows, docker:// и контейнеры/services.
2. `permissions`: write-права на job-уровне без нужды, `pull_request_target`, `persist-credentials`, secrets в `run:`, template-injection через `${{ }}`.
3. Обоснованность подавлений zizmor (cache-poisoning в release/publish путях?), нет ли подавления шире нужного, `continue-on-error`.
4. Gate: `workflow-security`/`codeql` действительно в `needs` итогового gate; ослабляет ли ci-gate.sh условия; CodeQL языки/триггеры.
5. `WorkflowPolicyTest`: слепые зоны правил (матрица, YAML anchors, многострочный `uses`, composite actions), негативные фикстуры реально красные.
6. Генератор upgrade guide: детерминизм, полнота относительно transition-map, ссылки/якоря, `--check` ловит ручную правку, обработка внутренних типов.
7. semver-policy: противоречия с UPGRADING.md/CHANGELOG/docs, граница 1.0.0 vs rc.
8. Правила плана: изменения публичной поверхности вне type-map (нет), CHANGELOG.

## Формат ответа
Первая строка — вердикт `PASS`/`FAIL`. Затем находки по убыванию серьёзности: `### N. Severity — заголовок`, `file:line`, сценарий, воспроизведение или `PLAUSIBLE`.
В конце — кратко что проверено и корректно.
