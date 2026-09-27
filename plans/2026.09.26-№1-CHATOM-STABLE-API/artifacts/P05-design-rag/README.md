# P05 design — retrieval captures (2026-09-27)

Сырые ответы внешних инструментов при дизайне P05. **Провенанс, не норматив и не самопроверка.**
Синтез — `research/P05-design-rag.md`. Переиспользован (не устарел) capture верхнего слоя R-10 (Octane: «persist definitions; scope context»)
из `research/01-external-research.md`.

| Файл | Инструмент | Запрос (кратко) | Использовано в |
|:--|:--|:--|:--|
| `pplx-01-optimizes.md` | perplexity search | `ServiceProvider::optimizes()` — версия, сигнатура, optimize/optimize:clear | E1 |
| `pplx-02-scoped-reset.md` | perplexity search | сброс scoped-инстансов: queue worker, Octane; `forgetScopedInstances` | E2 |
| `pplx-03-testbench-caches.md` | perplexity search | config/route/event cache в Testbench, путь bootstrap/cache | E4 |
| `ctx7-01-testbench-migrations.md` | context7 | Testbench `WithMigration('queue')` / таблица jobs | E3 |
| `http-01-laravel-sources.md` | curl raw GitHub | laravel/framework 12.x/13.x: ServiceProvider, Optimize*, Worker, QueueServiceProvider, Application; testbench-core 10.x/11.x WithMigration | E1–E4 |
