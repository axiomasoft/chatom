Для AzGuard я бы выбрал зоны: каталоги тестов по подсистемам, группы как алиасы этих каталогов, полный обязательный CI без выборочного фильтра. Скрипт git diff → зоны → зависимые зоны — небольшое дополнение для локального цикла, если ручного выбора групп недостаточно. Coverage-based TIA сейчас не внедрял бы.
Это рекомендация для твоего проекта, не «стандарт Laravel». В проверенных OSS-конфигурациях видны обычные полные запуски и матрицы совместимости; доказательств, что coverage-based TIA — распространённая практика крупных Laravel-пакетов, эти источники не дают.

## 1. Что реально делают OSS-проекты

Важно различать три задачи:
- Организация тестов: где лежат тесты подсистемы.
- Выбор тестов: что запускать после изменения.
- Распределение исполнения: как быстрее выполнить уже выбранный набор.
Группы и suites решают первые две задачи вручную; sharding и ParaTest — третью. TIA пытается автоматизировать вторую.

## Проверенные примеры, без обобщения на весь ecosystem

Практический вывод: обычная организация по каталогам, конфигурациям и матрицам имеет прямые OSS-примеры. Автоматическую карту «изменённый production-файл → затронутые тесты» не стоит считать обязательным признаком зрелости пакета.
Path-фильтр GitHub Actions тоже не TIA: он решает, запускать ли job вообще, а не какие тесты внутри job выполнять. Это хорошо видно в шаблоне Spatie.

## 2. Что означают конкретные механизмы

Особенно важны две границы:
- --dirty не означает «тесты, затронутые изменениями production-кода».
- --covers не означает «все тесты, транзитивно зависящие от класса». Это декларативный фильтр; Datadog TIA, напротив, использует сведения о фактически исполнявшихся файлах для каждого теста или suite.

## 3. Минимальная структура для AzGuard

Не обязательно

Sources:
1. [github](https://github.com/spatie/package-skeleton-laravel/blob/main/.github/workflows/run-tests.yml)
2. [github](https://github.com/filamentphp/filament/actions/runs/19642139234/workflow?pr=18592)
3. [github](https://github.com/filamentphp/filament/actions/runs/9946782790/workflow)
4. [github](https://github.com/spatie/laravel-permission/issues/2691)
5. [phpunit](https://docs.phpunit.de/en/12.5/organizing-tests.html)
6. [pestphp](https://pestphp.com/docs/grouping-tests)
7. [phpunit](https://docs.phpunit.de/en/12.5/attributes.html)
8. [pestphp](https://pestphp.com/docs/filtering-tests)
9. [pestphp](https://pestphp.com/docs/cli-api-reference)
10. [pestphp](https://pestphp.com/docs/continuous-integration)