# P04 design — retrieval captures (2026-09-27)

Сырые ответы внешних инструментов при дизайне P04. **Провенанс, не норматив и не
самопроверка.** Синтез — `research/P04-design-rag.md`. Переиспользованы (не устарели) captures верхнего слоя:
`artifacts/research-rag/pplx-02-roave-bc.md` (Roave: исключение internal только regex-baseline), `pplx-03-phpstan-internal.md`
(PHPStan `@internal` — граница по корневому namespace, не по пакету).

| Файл | Инструмент | Запрос (кратко) | Использовано в |
|:--|:--|:--|:--|
| `pplx-01-symfony-bc-interfaces.md` | perplexity search | Symfony BC: use vs implement interface, add method, abstract, @internal | E1 |
| `pplx-02-phpdoc-parser-2x.md` | perplexity search | phpstan/phpdoc-parser 2.x API, версия, generics | E2 |
| `ctx7-01-phpdoc-parser.md` | context7 | phpdoc-parser 2.3.x: ParserConfig, tag values, type nodes | E2 |
| `pplx-03-readonly-clone-with.md` | perplexity search | readonly withers: __clone 8.3/8.4, clone-with 8.5 | E3 |
| `http-01-primary-checks.md` | WebFetch | symfony bc.html, Packagist phpdoc-parser, php.net attributes syntax | E1, E2, E4 |
