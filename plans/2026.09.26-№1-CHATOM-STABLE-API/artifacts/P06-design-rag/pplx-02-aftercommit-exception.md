# pplx-02 — исключение в afterCommit-callback

- Инструмент: perplexity-web `search`, 2026-09-27.
- Запрос: «Laravel Connection afterCommit callback throws exception after transaction committed: is the exception propagated to caller of DB::transaction, and are remaining afterCommit callbacks skipped? Laravel 12»
- Источники ответа: не указаны.

## Ответ (дословно)

Yes. In Laravel 12, an exception thrown by an afterCommit callback is propagated to the caller of DB::transaction(), and the exception stops execution of the remaining callbacks.
The key distinction is timing: Laravel commits the database transaction before running the callbacks. So the exception reaches the caller, but it does not undo the already-committed database changes. […]
If you need later callbacks to run despite a failure, catch and handle exceptions inside each callback (or wrap the callback invocation in a small safe wrapper).

## Проверка первичным источником (http-01 §1–§2)

Подтверждено: `ManagesTransactions::transaction()` делает `getPdo()->commit()`, затем вне try вызывает `transactionsManager->commit()` → `executeCallbacks()` (простой `foreach … $callback()`, без try) — исключение уходит вызывающему, событие `committed` не срабатывает, оставшиеся callbacks пропускаются.
