# Handoff 2026-10-12 — PLAN4: добить исправления аудита P1 (коммиты + длинные прогоны)

Промпт для новой сессии Claude Code в `/home/vostrikov/projects/packages/chatom`. Владелец запускает её сам.

## Задача

Аудит P1 (`artifacts/audit/P1-audit.md`) и все его исправления уже сделаны, но лежат **незакоммиченными** в рабочем
дереве. Сделай три вещи:
1. закоммить их по item'ам плана;
2. добей два длинных прогона на MySQL, которые не успели;
3. обнови evidence.

Новых фиксов не придумывай. Если прогон покажет красное — исправь только это, с тестом, проверенным в обе стороны
(без фикса красный, с фиксом зелёный), и запиши запись в журнал.

## Окружение (обязательно)

- Системный `php` — 8.3, проекту нужен ≥ 8.4.1. Используй `php8.4`, или положи симлинк `php → /usr/bin/php8.4` в каталог
  в начале `PATH`.
- Docker доступен только через группу: `sg docker -c "…"`, и с отключённой песочницей.
- `composer test:packages` запускай с `COMPOSER_PROCESS_TIMEOUT=0`: под нагрузкой срабатывает таймаут 300 с.
- `scripts/test-db.sh` вызывай как `bash scripts/test-db.sh …` (у файла права 100644).
- Машина делится с тестами azguard. Длинные DB-прогоны запускай в фоне и не жди их в foreground.

## 1. Коммиты (`plan.py commit`, роль `fix`), строго в этом порядке

`plan.py commit` сам добавляет task_files item'а (например `CHANGELOG.md`). Поэтому каждый коммит сначала прогони
с `--dry-run --json` и проверь список `paths`.

```bash
P=~/projects/packages/swissknifeman/packages/task/scripts/plan.py; A=claude-code/claude-opus-5-5/xhigh; D=plans/2026.10.10-№1-CHATOM-API-STABILIZATION
```

**P1.4 — D20 (Reauthorize и replay на текущих строках) и F6 (identity по таблице и ключу):**
- `packages/core/src/Operations/Internal/Pipeline/{RunningOperation,OperationRunner,StoreReceiptGate}.php`
- `packages/core/src/Authorization/Internal/SenderAuthorization.php`
- `packages/core/src/Channels/Internal/Contracts/ChannelRepository.php`
- `packages/core/src/ChatomServiceProvider.php`
- `packages/core/src/Documents/Internal/Pipeline/NodeActionReceipts.php`
- `packages/core/src/ReadState/Internal/Pipeline/AdvanceReadWatermark.php`
- `packages/forum/src/Topics/Internal/Pipeline/CreateTopicReceipts.php`
- `packages/forum/src/Moderation/Internal/Pipeline/PersistResolveFlag.php`
- `tests/Integration/Pipelines/{NormalizationBarrierTest,EnclosingSnapshotReauthorizeTest}.php`
- `tests/Arch/message-visibility-allowlist.php`
- `tests/Arch/mutation-zones.json`
- `docs/advanced/pipelines.md`
- `$D/decisions/D20.json`

**P1.5 — D19, F3, F7, F8, F9 и хвосты P1.5:**
- `packages/core/src/Messages/Internal/Pipeline/ValidateReferences.php`
- `tests/Integration/ThreadSemanticsTest.php`
- `tests/Integration/Security/{VisibilityMatrixTest,WithheldEventSurfaceTest}.php`
- `packages/forum/src/Internal/Pipeline/MarkTopicNeedsRerank.php`
- `packages/forum/src/Moderation/Internal/Pipeline/{PersistHidePost,PersistRestorePost}.php`
- `packages/forum/tests/Feature/ForumRankingTest.php`
- `packages/search/src/Internal/Services/SearchService.php`
- `packages/search/tests/Feature/SearchHttpTest.php`
- `tests/Arch/MessageVisibilityTest.php`
- `tests/Arch/fixtures/message-visibility/UnnarrowedReads.php`
- `packages/testkit/src/Contracts/HandlerContractTestCase.php`
- `packages/core/composer-dependency-analyser.php`
- `CHANGELOG.md`
- `docs/concepts/channels-and-messages.md`
- `$D/decisions/D19.json`

**P1.2 — F10 (MySQL self-parent guard) и проверка триггеров в doctor:**
- `packages/forum/src/Internal/Schema/Steps/V1/CycleGuard.php`
- `tests/Golden/schema/ddl-mysql.sql`
- `packages/core/src/Schema/Internal/Services/{CatalogObjectDefinition,SchemaInspector}.php`

**P1.1 — F11:** `composer.json` (память воркеров в `test` и `test:arch`).

**P1.6 — F12:** `packages/webhooks/tests/Feature/WebhookEndpointSecurityTest.php`.

**Последний коммит, P1.5, роль `reviewer` — «аудит P1, решения, carry-in P2, evidence r9»:**
- `$D/artifacts/audit/P1-audit.md`
- `$D/phases/P2/phase.json`
- `$D/artifacts/evidence/P1.5/r9/`
- этот handoff

Пример одной команды:

```bash
python3 $P commit PLAN4 P1.4 --role fix --actor $A --leave-outside \
  --summary "Reauthorize и replay на текущих строках (D20), identity модели по таблице и ключу" \
  --path <каждый файл из списка> --dry-run --json   # затем то же без --dry-run
```

После всех коммитов `git status` должен быть чистым, кроме локальных `log.jsonl` и `views/` (они в `.gitignore`).
Затем выполни `python3 $P check PLAN4`.

## 2. Длинные прогоны на итоговом HEAD (в фоне)

```bash
sg docker -c "DB_PARALLEL=0 bash scripts/test-db.sh mysql tests/Integration/Security"          # ~20–30 мин под нагрузкой
sg docker -c "DB_PARALLEL=0 bash -c 'source scripts/db-test-env.sh; trap db_cleanup EXIT; db_setup mysql; db_use mysql; cd packages/forum && PHP84 php -d memory_limit=1G vendor/bin/pest --colors=never'"   # ~35 мин
```

Ожидание: оба зелёные. Раньше на MySQL падал `MySqlParentGuardTest`, теперь он исправлен. Если что-то покраснеет,
сначала проверь, не тестовая ли это фикстура. Пример уже был: DDL на MySQL завершает транзакцию теста, поэтому
схему ставят до любых строк и убирают после теста.

## 3. Evidence и журнал

- Логи и JSON по форме `artifacts/evidence/P1.5/r9/*.json` положи в `artifacts/evidence/P1.5/r10/`:
  `candidate.head` = итоговый HEAD, `dirty_digest` = `clean`, в `log.sha256` — хэш файла лога.
- Добавь `python3 $P log PLAN4 P1.5 --type note …` с итогом.
- В `artifacts/audit/P1-audit.md` §8 замени строку «Не перепрогонялось…» результатом.
- Закоммить это отдельным коммитом с ролью `reviewer`.

## Состояние на момент передачи (проверено)

- `composer test`: 3173 passed.
- Все 11 пакетов зелёные.
- pgsql 17 (Security, Pipelines, Schema, ThreadSemantics): 1672 passed.
- MySQL 8.4 (Pipelines, WithheldEventSurface, VisibilityMatrix, ThreadSemantics, Schema): 250 passed.
- forum на MySQL и pgsql (race, parent guard, ranking): зелёный.
- pint и phpstan чистые.
- D19 и D20 приняты.
- В P2 записан раздел `carry-in-from-p1` (C1–C12).
- Следующий шаг плана после этого: `plan.py next PLAN4` → проектирование P2.
