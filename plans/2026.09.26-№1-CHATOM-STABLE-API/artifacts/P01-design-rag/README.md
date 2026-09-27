# P01 design — retrieval captures (2026-09-26)

Сырые ответы внешних инструментов при дизайне P01. **Провенанс, не норматив и не
самопроверка.** Синтез — `research/P01-design-rag.md`. Каждое утверждение, изменившее
контракт, подтверждено первичным источником (`http-01`).

| Файл | Инструмент | Запрос (кратко) | Использовано в |
|:--|:--|:--|:--|
| `pplx-01-phpstan-baseline.md` | perplexity search | формат baseline PHPStan 2, запрет роста в CI | P01.1 |
| `pplx-02-dependency-analyser.md` | perplexity search | composer-dependency-analyser в монорепо | P01.2 |
| `pplx-03-pest5-upgrade.md` | perplexity search | Pest 4→5, PHPUnit 13, плагины | P01.1 |
| `http-01-primary-checks.md` | HTTP (Packagist, Docker Hub, GitHub raw) | первичная проверка pplx-01…03 и VERIFY верхнего слоя | P01.1–P01.4 |

Переиспользовано без повторного поиска (не устарело): `research-rag/pplx-01` (даты поддержки
Laravel), `ctx7-02` (Testbench `WithWorkbench`/`testbench.yaml`), `pplx-15` (версии СУБД),
`P00-design-rag` E5/E6 (Infection без адаптера pest; Pest-native `--mutate`).

Не требовали внешнего поиска (факты репозитория, `RAG:—`): состав 9 пакетов с `src/` + metapackage
`full`; `phpstan.neon` level 6 на 4 пакетах; `TestDatabaseGuard` знает только sqlite/pgsql;
CI-матрица PHP 8.3/8.4 × L11–13 и PG16; 52 `Route::` в 5 файлах маршрутов; `clients/` — npm
workspaces (pnpm появляется в P02.7); механизмы `scripts/test-quality-sensitivity.sh`,
`tests/Regression/run-baseline.py`, `scripts/docs-claim-gate.php`.
