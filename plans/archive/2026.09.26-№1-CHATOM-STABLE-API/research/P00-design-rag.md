# P00 design — синтез внешнего ресерча (2026-09-26)

Captures: `artifacts/P00-design-rag/`. Версии перепроверяются исполнителем на дату исполнения.

| # | Вопрос | Вывод | Статус | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | PHPStan `max` в PHPStan 2 | `max` = алиас высшего уровня, сейчас 10; может стать строже в будущих релизах | RAG:✅ pplx-01 (phpstan.org rule-levels) | P00.1 фиксирует `--level=10` явно, не `max` (baseline не должен «плыть») |
| E2 | `phpstan-strict-rules` | 2.0.12, требует `phpstan/phpstan ^2.1.52`; текущий PHPStan 2.2.16 | RAG:✅ http-01 (Packagist) | P00.1: `^2.0` в одноразовом worktree; версия — в baseline |
| E3 | pcov для PHP 8.4 | PECL `pcov` 1.0.12 (PHP 8.4 compat); `pecl install pcov-1.0.12 && docker-php-ext-enable pcov` | RAG:✅ pplx-02 + http-01 (PECL latest) | Dockerfile P00.1 пинит `pcov-1.0.12`; проверка `php --ri pcov` |
| E4 | `nikic/php-parser` без новой зависимости | приходит транзитивно через `phpunit/php-code-coverage` (`^5.x`), не через `sebastian/code-unit` | RAG:✅ pplx-03 + http-01 (php-code-coverage require) | P00.2: `composer why nikic/php-parser` в `surface-catalog.md §Reproduce`; token-fallback остаётся |
| E5 | Infection + Pest | Infection 0.31.9 (последний 0.31.x, `php ^8.2` — ставится на 8.4) **не имеет адаптера `pest`**: `testFramework` ∈ {phpunit, phpspec, codeception}, прочее — только через extension; Pest-адаптера Infection на Packagist нет. Текущий `tools/quality/infection.json5` (`"testFramework": "pest"`) и CI job «Run targeted Infection» поэтому, вероятно, не исполняются как задумано | RAG:✅ http-01 (исходники 0.31.9, schema.json) · pplx-04 (частично: вывод «0.31 не для 8.4» отклонён — противоречит Packagist) | P00.1: прогон as-configured фиксирует фактический исход; MSI меряется Pest-native `--mutate` (E6); факт → drift + вход P00.4/P12 |
| E6 | Pest-native mutation | Pest 4 требует `pestphp/pest-plugin-mutate ^4`; `pest --mutate --everything --covered-only --parallel --class=<ns>` | RAG:✅ ctx7-01 + http-01 | P00.1 MSI-метод по умолчанию; ограничение по классам вместо путей |
| E7 | Версия Pest | стабильный `pestphp/pest` v5.2.1 (PHPUnit 13); проект на `^4.0` | RAG:✅ http-01 | Не влияет на P00 (меряем текущее); подтверждает D18 `Pest ^5` для P01 |

Отклонено: pplx-04 «Infection 0.31 не подходит для PHP 8.4» — таблица на
`infection.github.io` описывает минимальные версии для старых PHP, а `0.31.9` объявляет
`php ^8.2`; итог определит фактический прогон P00.1.
