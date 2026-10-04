# P00 design — retrieval captures (2026-09-26)

Сырые ответы внешних инструментов при дизайне P00. **Провенанс, не норматив и не
самопроверка.** Синтез — `research/P00-design-rag.md`. Каждое утверждение, изменившее
контракт, подтверждено первичным источником (`http-01`).

| Файл | Инструмент | Запрос (кратко) | Использовано в |
|:--|:--|:--|:--|
| `pplx-01-phpstan-strict-max.md` | perplexity search | strict-rules для PHPStan 2; `max` = 10? | P00.1 (PHPStan) |
| `pplx-02-pcov-php84.md` | perplexity search | pcov в `php:8.4-cli` | P00.1 (Dockerfile) |
| `pplx-03-php-parser-transitive.md` | perplexity search | `nikic/php-parser` транзитивно через phpunit | P00.2 (парсер) |
| `pplx-04-infection-pest.md` | perplexity search | Infection 0.31 + Pest 4 + PHP 8.4 | P00.1 (MSI) |
| `ctx7-01-pest-mutate.md` | context7 | Pest `--mutate` CLI | P00.1 (MSI fallback) |
| `http-01-primary-checks.md` | HTTP (Packagist, PECL, GitHub raw) | первичная проверка pplx-01…04 | P00.1, P00.2 |

Не требовали внешнего поиска (факты репозитория, `RAG:—`): изолированный worktree +
контейнер (хост PHP 8.3 без pcov/vendor, `composer.lock` gitignored), 9 пакетов с `src/`,
TS scope `@chatom/*`, `composer update` при отсутствии lock.
