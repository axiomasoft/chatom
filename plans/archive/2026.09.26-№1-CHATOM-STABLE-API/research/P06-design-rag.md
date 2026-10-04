# P06 design — синтез внешнего ресерча (2026-09-27)

Captures: `artifacts/P06-design-rag/` (индекс — `README.md`). Ответ поисковика — провенанс; вывод, меняющий контракт, подтверждён
первичным источником (`http-01` — исходники laravel/framework 12.x и 13.x) или worked example дизайнера
(`artifacts/P06-design/facts/pipeline-worked-example.out`). Версии перепроверяются исполнителем (`composer show laravel/framework`).

Решения P06, зависящие от внешних фактов: (1) семантика `afterCommit` при откате savepoint; (2) поведение исключения в after-commit
callback; (3) исполняются ли after-commit callbacks в тестах с `RefreshDatabase`; (4) алгоритм детерминированного порядка стадий.
Остальное — факты репозитория (`RAG:—`, `research/P06-design.md §3`) и внутренние решения (D16, D20, D31, D-P02-08, D-P04-*, D-P05-*).

| # | Вопрос | Вывод | Статус | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | Отбрасываются ли `afterCommit`-callbacks, зарегистрированные внутри откатанного savepoint? | Да — **только** для savepoint, созданного `beginTransaction()` фреймворка (менеджер знает уровень и в `rollback()` отбрасывает pending-записи уровней выше нового). Сырые `statement('SAVEPOINT …')`/`ROLLBACK TO SAVEPOINT` менеджер не видит — callbacks переживают откат. Callbacks исполняются только после коммита внешнего уровня (или сразу, если транзакции нет) | RAG:✅ pplx-01 + `http-01` §2, §5 | **Находка F-P06-01**: `ConnectionOperationReceiptStore` использует сырые `SAVEPOINT chatom_receipt(_work)`; `BroadcastMessage`/`NotifyOfflineMembers` регистрируют `afterCommit` внутри work → при падении более поздней стадии send с client key (work откатан к savepoint, receipt `rolled_back` коммитится) broadcast/push **уходят** для несуществующего сообщения. P06.2: receipts на вложенных транзакциях фреймворка (`beginTransaction()`/`rollBack()`), ни одного сырого `SAVEPOINT` в `packages/*/src`; P06.1: after-commit стадии регистрируются раннером одним callback **после** возврата транзакции операции (никогда изнутри work) |
| E2 | Что происходит, если after-commit callback бросает? | Коммит уже выполнен; исключение уходит вызывающему `transaction()`, оставшиеся callbacks пропускаются, событие `committed` не срабатывает | RAG:✅ pplx-02 + `http-01` §1–§2 | Раннер регистрирует **один** callback, внутри которого каждая AfterCommit-стадия исполняется в своём `try/catch` → `OperationObserver::afterCommitFailed()` (`report()` + сигнал); исключение не уходит вызывающему, следующие стадии исполняются (worked example §9) |
| E3 | Исполняются ли after-commit callbacks в тестах с `RefreshDatabase`? | **Да.** Тестовый `DatabaseTransactionsManager` пропускает обёрточную транзакцию: при одной обёртке callback исполняется сразу, при вложенной — на коммите уровня 1. Ответ perplexity («не исполняются») опровергнут исходником | RAG:✅ `http-01` §3 (pplx-01 опровергнут) | Негативная матрица P06.6 пишется на обычном `RefreshDatabase`: «after-commit стадия исполнена после коммита», «откат → стадия не исполнена», «уровень транзакции внутри AfterCommit = 0 относительно обёртки» проверяемы без `DatabaseMigrations`; сетевой фейк проверяет `DB::connection($c)->transactionLevel() <= 1` (обёртка теста), а не `=== 0` — **VERIFY-AT-EXEC** в `research/P06-design.md §3.9` |
| E4 | Детерминированный порядок стадий с before/after | Kahn + выбор минимального id среди готовых (лексикографически минимальный допустимый порядок), цикл — остаток узлов; результат не зависит от порядка регистрации | RAG:✅ pplx-03 (алгоритм) + worked example §2 | `PipelineCompiler::order()`; без якорей — после последней нетерминальной core-стадии фазы; терминальные core-стадии (`core.rate-limit`) закрывают фазу (находка дизайна: иначе незаякоренная стадия плагина шла после rate-limit и отказ плагина «тратил» slow mode) |

Отклонено/уточнено:
- Каркас: `Stage::handle(OperationContext $ctx, Closure $next)` (middleware) — отклонено (D-P06-03): `$next` позволяет стадии не вызвать
  продолжение и тем самым пропустить обязательные core-стадии; стадия вызывается раннером последовательно, остановка — только исключением.
- Каркас: `Effects::None|Db|AfterCommit` — уточнено (D-P06-04): `AfterCommit` — это фаза, а не вид эффекта; вид внешнего эффекта —
  `Effects::External` (HTTP/storage/cache/queue/broadcast), разрешён вне транзакции (Prepare/Authorize/Validate/AfterCommit), что нужно, например,
  `voice-message.probe` (ffprobe в Validate) и `core.rate-limit` (запись в cache).
- Каркас: «сетевой фейк падает при `DB::transactionLevel() > 0`» — уточнено E3: в тестах с `RefreshDatabase` обёртка даёт уровень 1.


## Design remediation 2026-09-27

DA-01–05: новые внешние утверждения не добавлены. Проверка по локальному vendor, реальным design code и собственным Docker-контейнерам; provenance, версии, команды и границы — `artifacts/design-remediation-2026-09-27/README.md`. Исторические captures сохраняются.
