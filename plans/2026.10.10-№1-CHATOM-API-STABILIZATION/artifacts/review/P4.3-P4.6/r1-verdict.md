# Общий раунд r1 — P4.3 + P4.6 — вердикт FAIL (4 находки: 2 подтверждены и исправлены, 2 рекомендации)

Ревьюер: Grok 4.7 / high (`grok-4.7`), headless через `plan.py bridge planner-orch launch`, ro-run, запись запрещена; 846 с, exit 0, 27 ходов.
Бриф `brief.md`, поток `r1.jsonl`, сырой результат `r1-raw.md`. Прогоны вне разрешённых брифом не запускались.

| # | Sev | Находка | Решение исполнителя |
|:-:|:-:|:--|:--|
| 1 | High | Генератор upgrade guide отфильтровал по `target_marker !== 'internal'` все 9 retire/close+move публичного baseline | ПОДТВЕРЖДЕНА. Фильтр теперь пропускает `retire` и `close+move`; строки «→ removed» / «→ closed (internal)», internal FQCN не раскрывается. `docs/upgrade.md` перегенерирован (+14 строк). `UpgradeGuideTest`: проверка по baseline + запрет `Internal\` в секции; красный без фикса (1 failed), зелёный с ним (4 passed). |
| 2 | Med | `wire-versioning.md:9` ставил границу на `1.0.0-rc.1`, противоречие с semver-policy | ПОДТВЕРЖДЕНА. Исправлено на `1.0.0`. |
| 3 | Med | `WorkflowPolicyTest`: слепые зоны (`on: [pull_request_target]` списком, step-level `continue-on-error`, `services`/`container`, образ без registry-точки, ci-gate skip-списки) | Рекомендация владельцу (≤1 фикс на дорожку). Pest 12 passed подтверждён ревьюером; services-образы — принятое отклонение P4.3. |
| 4 | Low | Подавление cache-poisoning называет кэш restore-only, но `lookup-only` нигде нет; `docs.yml` deploy (`pages: write`, `id-token: write`) кэширует npm без ignore | Рекомендация владельцу: уточнить формулировку причины и оценить кэш в `docs.yml`; поведение zizmor — PLAUSIBLE, не воспроизводилось (запрещено). |

Проверено ревьюером и корректно: все `uses:` — 40 hex, один SHA на метку; `persist-credentials: false` везде; write-права только у codeql/scheduled-failure/docs deploy;
`workflow-security` и `codeql` в `needs` gate и `expected` ci-gate.sh; детерминизм генератора, `--check` ловит ручную правку; в коммите нет правок публичных типов вне type-map.
