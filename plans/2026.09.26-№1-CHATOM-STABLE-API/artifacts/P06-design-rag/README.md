# P06 design — retrieval captures (2026-09-27)

Сырые ответы внешних инструментов при дизайне P06. **Провенанс, не норматив и не самопроверка.** Синтез — `research/P06-design-rag.md`.
Переиспользованы (не устарели): P05 `http-01` (lifecycle/scoped), P02 D-P02-08 (семантика outbox) — внутренние решения.

| Файл | Инструмент | Запрос (кратко) | Использовано в |
|:--|:--|:--|:--|
| `pplx-01-aftercommit-savepoints.md` | perplexity search | afterCommit + savepoint rollback; afterCommit в RefreshDatabase | E1, E3 (вторая часть ответа опровергнута `http-01` §3) |
| `pplx-02-aftercommit-exception.md` | perplexity search | исключение в afterCommit-callback | E2 |
| `pplx-03-toposort.md` | perplexity search | детерминированный topo-sort, tie-break по id, prior art | E4 |
| `http-01-laravel-transactions.md` | curl raw GitHub | laravel/framework 12.x/13.x: ManagesTransactions, DatabaseTransactionsManager, TransactionRecord, Testing\DatabaseTransactionsManager, RefreshDatabase | E1–E3 |
