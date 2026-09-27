# pplx-01 — afterCommit и savepoints; afterCommit в RefreshDatabase

- Инструмент: perplexity-web `search`, 2026-09-27 (дизайн P06).
- Запрос: «Laravel 12 / 13 DB::afterCommit callbacks with nested transactions (savepoints): are callbacks registered inside a rolled-back savepoint discarded? DatabaseTransactionsManager behaviour; and how afterCommit behaves inside RefreshDatabase test transaction (afterCommit callbacks in tests)»
- Источники ответа: laravel.com/docs/12.x/database-testing.

## Ответ (дословно, сокращены только пустые строки)

Yes. In Laravel 12 and 13, an DB::afterCommit() callback registered inside a nested transaction is associated with that transaction level. If that savepoint is rolled back, the callback is discarded; callbacks registered in the still-open parent transaction remain. A successful nested “commit” does not run callbacks yet—they wait for the outermost commit.

DatabaseTransactionsManager tracks transactions and stages nested ones as commits occur. On rollback, it removes the rolled-back transaction and its descendants, which removes callbacks attached to those transactions. […]

RefreshDatabase tests: With the standard RefreshDatabase setup, Laravel runs the test inside a database transaction and rolls it back during teardown. The test’s outer transaction therefore normally never commits, so callbacks waiting for that commit do not run during the test. […] So a test using RefreshDatabase should not expect ordinary DB::afterCommit() callbacks to execute just because an application-level nested transaction committed.

## Проверка первичным источником (http-01 §3)

Первая часть подтверждена. **Вторая часть (RefreshDatabase) ОПРОВЕРГНУТА исходниками**: `Illuminate\Foundation\Testing\DatabaseTransactionsManager` пропускает обёрточную транзакцию теста (`callbackApplicableTransactions()` = `pendingTransactions->skip(count($connectionsTransacting))`), вызывает callback сразу, если открыта только обёртка, и исполняет callbacks при коммите уровня 1 (`afterCommitCallbacksShouldBeExecuted($level) { return $level === 1; }`). Т.е. в тестах с `RefreshDatabase` after-commit стадии **исполняются** при коммите операции.
