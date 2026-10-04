# http-01 — первичные источники (HTTP), 2026-09-26

Проверка утверждений pplx-01…04 по реестрам и исходникам. Команды и вывод дословно.

| Запрос | Вывод |
|:--|:--|
| `repo.packagist.org/p2/phpstan/phpstan-strict-rules.json` [0] | `2.0.12 2026-07-19T07:24:06+00:00 {'php': '^7.4 \|\| ^8.0', 'phpstan/phpstan': '^2.1.52'}` |
| `repo.packagist.org/p2/phpstan/phpstan.json` [0] | `2.2.16 2026-09-25T09:31:51+00:00` |
| `pecl.php.net/rest/r/pcov/latest.txt` | `1.0.12` |
| `repo.packagist.org/p2/phpunit/php-code-coverage.json` [0] | `14.3.5 ^5.9.0` (require `nikic/php-parser`) |
| `repo.packagist.org/p2/pestphp/pest.json` первая `v4.*` | `v4.7.8 {'pestphp/pest-plugin-mutate': '^4.0.1', 'phpunit/phpunit': '^12.5.33'}` |
| `repo.packagist.org/p2/pestphp/pest.json` [0] | `v5.2.1 {'pestphp/pest-plugin-mutate': '^5.0.2', 'phpunit/phpunit': '^13.3.4'}` |
| `repo.packagist.org/p2/infection/infection.json` | `0.35.4 2026-09-02 ^8.3`; `0.31.9 2025-10-27 ^8.2` (последний 0.31.x) |
| `raw.githubusercontent.com/infection/infection/0.31.9/src/TestFramework/TestFrameworkTypes.php` | константы только `PHPUNIT`, `PHPSPEC`, `CODECEPTION` |
| `…/0.31.9/resources/schema.json` `testFramework.anyOf` | `["phpunit", "phpspec", "codeception"]` |
| `…/0.31.9/src/TestFramework/Factory.php` | не-phpunit адаптеры — только через installed extensions (`TestFrameworkAdapterFactory::getAdapterName()`) |
| `…/master/src/TestFramework/TestFrameworkTypes.php` | `phpunit`, `phpspec`, `codeception`, `testo`, `debug` |
| `packagist.org/search.json?q=infection+pest` | Pest-адаптера Infection в выдаче нет (есть `infection/codeception-adapter`) |
| `infection.github.io/guide/installation.html` | таблица «PHP version / Infection version»: `8.3.0 >= 0.32.7`, `8.2.0 >= 0.29.10` … (смысл таблицы — для старых PHP; трактовка pplx-04 «0.31 не для 8.4» противоречит `require php ^8.2` у 0.31.9 → не принимается) |
