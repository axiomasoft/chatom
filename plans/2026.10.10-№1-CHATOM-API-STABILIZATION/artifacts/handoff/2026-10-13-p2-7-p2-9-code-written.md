# Промт новой сессии: ревью фазы P2 (Grok) и прогоны/фиксы P2.7–P2.9

Репозиторий `/home/vostrikov/projects/packages/chatom`, план `2026.10.10-№1-CHATOM-API-STABILIZATION` (PLAN4).
`plan.py` = `python3 ~/.claude/plugins/cache/swissknifeman/task/0.28.3/scripts/plan.py`. Работать по протоколу
`task:plan-run` (состояние плана только через plan.py, scoped-коммиты `plan.py commit`, без `git add -A`, amend, push).
Окружение: системный php 8.3 — нужен shim `php → /usr/bin/php8.4` первым в PATH; docker только `sg docker -c "…"`,
чужие контейнеры не трогать; `scripts/t <engine>` принимает один путь за запуск; `pint --test` падает только на
gitignored `bench/results/dbg.php` (чужой файл, не считать). Грязные `plans/**/knowledge/*.json`, `P2.1.json`,
evidence P2.1–P2.6 и review-артефакты — работа владельца, не трогать (`--leave-outside`).

## Состояние на входе

- P2.1–P2.6: `done_with_deviations` (коммиты `8518f6a1` … `26b04bad`).
- P2.7, P2.8, P2.9: `in_progress`, код написан и закоммичен без длинных прогонов, `finish` не делался:
  - `80c161dd` P2.7 — `RejectionReason`/`RejectionCode`, `MessageRejectedException(RejectionReason)`, internal
    `ContentRejection` (`content_invalid:<detail>`) и `RejectionReasons` (runtime-проверка non-core кода:
    `<enabled plugin id>.<reason>`, не равен core; в стадии → `PipelineViolationException REJECTION_REASON_UNREGISTERED`,
    в renderer → 500 `internal_error` без `reason`); `CompileContext::$unsafePipelineReplacements` убран (internal вход
    `ConfigurationCompiler::build`); `OutboxWriter::completeLocked()` `@internal`; fixture
    `tests/Fixtures/Contracts/rejection-reasons.json`; тесты `RejectionReasonContractTest`, `PipelineCompilerRulesTest`.
    Решение **D23**: список RejectionCode = 25 текущих wire-строк (core + файловая лексика + `too_many_links/mentions`),
    а не список contracts#operations (`reply_target_invalid`, `channel_archived` не текущие). Пример acme-badge:
    `badge_empty` → `acme.badge.empty`; laravel-comments host-стадия → `RejectionCode::BlockedContent`.
  - `da03756d` P2.8 — **D24**: `SenderAuthorization` без флага `$current`: кадр решения `deciding()` (runner вокруг
    Reauthorize, receipt gate вокруг replay через обязательный `currentReads`), явный `lockedMemberOf()` (вне кадра —
    `LogicException`), `memberOf()` в кадре = удерживаемая заблокированная строка; `lockMemberForReadMark` →
    `lockActiveMember`. **D25**: I1 уточнён — taxonomy (forum категории/теги) → channel → target rows → seats.
    C13: блокировки/запросы `NodeActions`, `PersistAcceptAnswer`, `PersistCastVote` перенесены в репозитории, allowlist
    arch-правила пуст. `LockOrderTest` перебирает все скомпилированные операции через `MatrixFixture` + fixture-плагин
    `tests/Fixtures/Plugins/SeatOps` (`seat-ops.post`). Новые тесты: `ReceiptReplayCurrentSeatTest`, Enclosing-кейс
    contributed Reauthorize, forum `TopicReplayLockOrderTest` (C11), `RescoreVoteRaceTest` (R8). R8 **исправлен заранее**:
    hide/restore rescore читает vote stats `FOR SHARE` и суммирует в PHP (`signalsFor(current: true)`).
  - `7ddd1192` P2.9 — `core.lock-message` кладёт публичный факт `MessageTransition`; forum
    `forum.mark-rerank-deleted` (Project, Effects::Db, тот же `MarkTopicNeedsRerank`) ставит `needs_rerank` в транзакции
    delete; AfterCommit-rescore после delete сохранён (существующий тест D18). Регрессия «сбой rescore после delete»
    проверена: красная без Project-стадии, зелёная с ней (sqlite).
- Прогнано только коротко (sqlite): Pipelines+Unit/Operations+MessagePipelineTest, forum Ranking/Vote/Moderation,
  ArchitectureGatesTest, ZonesMapTest, AllPipelinesGraphTest, phpstan по изменённым src, `generate-api-manifest`,
  `generate-api-reference`, `generate-pipelines-doc --check`. Ничего на pgsql/mysql.
- События и отклонения — `plan.py events <plan> --item P2.7|P2.8|P2.9`.

## Часть A — ревью всех пунктов фазы 2 на Grok, максимум 4 прохода

1. Селектор ревьюера: `grok/grok-4.7/high` (ровно эта модель и effort, без подмены). Прочитать
   `~/.claude/plugins/cache/swissknifeman/task/0.28.3/references/reviewer-selection.md`. argv собрать verb `launch`
   моста оркестратора (`plan.py bridge list`, роль `reviewer`), brief — на stdin, поток —
   `plans/2026.10.10-№1-CHATOM-API-STABILIZATION/artifacts/review/P2-grok-r<N>.jsonl` (+ `.err`, `.exit`). Маршрут
   доказать по записи сессии grok (`~/.grok/sessions/<encoded cwd>/<session>/updates.jsonl`: model, effort,
   `contextWindowTokens`), не по запуску.
2. Предмет: все пункты P2.1–P2.9, дифф `8518f6a1^..HEAD` по `packages/`, `tests/`, `examples/`, `scripts/`, `docs/`,
   `CHANGELOG.md` (без `plans/`, кроме решений D21–D25 и этого файла). Нормативка: `knowledge/contracts.json`,
   `type-map.json`, `upgrade-map.json`, `identities.json`, `p2-lock-model.json`, решения D3, D5, D8–D25. Ревьюер read-only,
   может запускать тесты; каждую находку подкреплять воспроизведением (падающий тест или вывод команды), иначе — максимум
   «plausible». Фокус: корректность, изоляция space, авторизация/блокировки/транзакции (D20, D24, D25, I1–I5), wire/BC
   вне upgrade-map, границы модулей, лишние запросы на hot path, дыры compile-time реестров.
   Отдельно проверить: (а) D23 — полнота и байтовая неизменность reason-строк, коллизии и префиксы;
   (б) D24 — нет пути, где `lockedMemberOf` зовётся вне кадра; кадр не держит строку дольше Reauthorize/replay;
   нет порядка seat → channel; (в) R8-фикс: `FOR SHARE` с join и visibility-constrain валиден на pgsql и mysql;
   (г) `LockOrderTest`/`MatrixFixture` действительно покрывают все операции.
3. Проход 1 — полный. Проходы 2–4 — только исправления и их окрестность. Остановиться на PASS или после 4-го прохода.
4. После каждого прохода исполнитель (эта сессия, не ревьюер) подтверждает или отклоняет каждую находку собственным
   прогоном. Подтверждённая находка в P2.7–P2.9 → одна исправляющая правка в этом пункте, повтор затронутых проверок,
   `plan.py commit <plan> <item> --role fix`. Находка в закрытых P2.1–P2.6 → `plan.py log <item> --type difficulty`
   и в итоговый отчёт как рекомендация (правка только после `reopen`/grant владельца). Вердикт и фактическую сессию
   каждого прохода записать артефактом `P2-grok-r<N>-verdict.md` и `plan.py log --type note`.

## Часть Б — сразу после А: длинные прогоны и фиксы P2.7–P2.9 до закрытия фазы

Каждую проверку — один раз на актуальный код, лог в `artifacts/evidence/<item>/V<n>.log` + `V<n>.json`
(образец — evidence P2.6). Красное по существу — не ослаблять тест: `plan.py log` и решение (D# через plan.py).

- P2.7: V1 `vendor/bin/pest tests/Integration/Pipelines`; V2 `composer test:golden && composer test:contracts &&
  composer test:error-codes`; V3 `COMPOSER_PROCESS_TIMEOUT=0 composer test:packages`; V4
  `composer --working-dir=examples/acme-badge test` (известно красный на HEAD с P1.5: 404 vs 403 в
  `OperationContractTestCase` — подтвердить, что падает только он); V5 `php scripts/generate-api-manifest.php --check`;
  V6 pint+phpstan полный (baseline не расширять); V7 `composer test`. Плюс `tests/Consumer/acme-badge-smoke.php` и
  `scripts/test-laravel-reference-consumer.sh`, если входят в test-скрипты.
- P2.8: V1 `vendor/bin/pest tests/Integration/Pipelines tests/Arch/ArchitectureGatesTest.php`; V2/V3
  `scripts/t pgsql|mysql tests/Integration/Pipelines` (LockOrderTest, Enclosing incl. seat-ops, ReceiptReplay);
  V4/V5 `scripts/t pgsql|mysql -p forum` (TopicReplayLockOrderTest, RescoreVoteRaceTest, ForumReauthorizeRaceTest);
  V6 pint+phpstan; V7 `composer test`. Обязательные доказательства:
  - R8 «сначала красный»: на mysql временно убрать `current: true` в `PersistHidePost` →
    `RescoreVoteRaceTest` красный; вернуть → зелёный; оба лога в evidence. Если не воспроизвёлся — тест остаётся
    регрессионным, записать в notes.
  - R6: временно убрать `currentReads` из `StoreReceiptGate::execute` (replay без кадра) →
    `ReceiptReplayCurrentSeatTest` красный (LogicException) на любом движке; вернуть.
  - LockOrderTest на pgsql и mysql: при нарушении I1 у реальной операции — сначала `plan.py log`, затем фикс в
    репозитории/стадии по I1/D25; ошибки харнесса (`MatrixFixture` для операции) чинить в тесте.
- P2.9: V1 `scripts/t sqlite -p forum --filter=Rerank`; V2 `scripts/t pgsql -p forum`; V3 `composer test:performance`
  (HotPathQueryBudget delete не растёт); V4 pint+phpstan; V5 `composer test`.
- Затем `plan.py finish <plan> <item> --status done|done_with_deviations --check V1=… --deviation … --notes …` по
  каждому пункту (последний закрывает фазу, если остальные пункты фазы готовы), scoped-коммит, `plan.py next <plan>`.
- Итоговый отчёт: результаты А (проходы, вердикты, исправленное, рекомендации по P2.1–P2.6), результаты Б (V* с exit),
  sha коммитов, жёсткие риски (схема/публичный API/конкурентность) с рекомендацией `task:review`, точная строка
  `plan.py next <plan>`.
