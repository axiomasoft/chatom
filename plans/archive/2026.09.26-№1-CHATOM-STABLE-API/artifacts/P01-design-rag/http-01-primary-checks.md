# http-01 — первичные источники (HTTP), 2026-09-26

Проверка утверждений pplx-01…03 и VERIFY-пометок верхнего слоя (`research-rag/pplx-01`,
`pplx-04`, `pplx-15`). Команды — `curl` из сессии дизайна P01; вывод дословно (сокращён до
значимых полей).

## Packagist (`repo.packagist.org/p2/<pkg>.json`, первая стабильная версия ветки)

| Пакет | Версия, дата | require (значимое) |
|:--|:--|:--|
| `pestphp/pest` v5 | `v5.2.1 2026-09-17` | `php ^8.4`, `phpunit/phpunit ^13.3.4`, `pest-plugin-arch ^5.0.0`, `pest-plugin-mutate ^5.0.2` |
| `pestphp/pest` v4 | `v4.7.8 2026-08-03` | `php ^8.3.0`, `phpunit/phpunit ^12.5.33` |
| `pestphp/pest-plugin-type-coverage` | `v5.0.2 2026-08-04` | `php ^8.4`, `pest-plugin ^5.0.0`, `phpstan/phpstan ^2.2.7` |
| `pestphp/pest-plugin-mutate` | `v5.0.2 2026-08-10` | `php ^8.4`, `nikic/php-parser ^5.8.0`, `phpunit/php-code-coverage ^14.3.0` |
| `pestphp/pest-plugin-arch` | `v5.0.0 2026-07-21` | `php ^8.4` |
| `orchestra/testbench` v11 | `v11.3.0 2026-09-24` | `php ^8.3`, `laravel/framework ^13.32.0`, `testbench-core ^11.5.0`, `phpunit/phpunit ^11.5.50\|^12.5.8\|^13.0.0` |
| `orchestra/testbench` v10 | `v10.12.0 2026-09-24` | `php ^8.2`, `laravel/framework ^12.69.2`, `testbench-core ^10.15.0`, `phpunit/phpunit ^11.5.3\|^12.0.1\|^13.0.0` |
| `shipmonk/composer-dependency-analyser` | `1.8.4 2025-11-25` | `php ^7.2 \|\| ^8.0` |
| `phpstan/phpstan` | `2.2.16 2026-09-25` | — |
| `larastan/larastan` | `v3.12.2 2026-09-19` | `illuminate/support ^11.44.2 \|\| ^12.4.1 \|\| ^13`, `phpstan/phpstan ^2.2.14` |
| `laravel/framework` v13 | `v13.33.0 2026-09-22` | `php ^8.3` |
| `laravel/framework` v12 | `v12.69.2 2026-09-08` | `php ^8.2` |

Вывод: Pest 5 (PHPUnit 13) совместим с обоими Testbench 10 (L12) и 11 (L13) → D18 `Pest ^5`
реализуем на всей матрице L12/L13. Метаданные shipmonk из `research-rag/pplx-04`
(«1.8.4 от 2026-09-11») неточны: 1.8.4 от 2025-11-25.

## Laravel support policy (`raw.githubusercontent.com/laravel/docs/12.x/releases.md`)

```
| 11      | 8.2 - 8.4 | March 12th, 2024    | September 3rd, 2025 | March 12th, 2026     |
| 12      | 8.2 - 8.5 | February 24th, 2025 | August 13th, 2026   | February 24th, 2027  |
| 13      | 8.3 - 8.5 | Q1 2026             | Q3 2027             | Q1 2028              |
```

Вывод: PHP 8.5 официально поддержан L12 и L13 → полная матрица PHP 8.4/8.5 × L12/L13.

## setup-php (`raw.githubusercontent.com/shivammathur/setup-php/main/README.md`)

Строки таблицы раннеров содержат `PHP 8.5` (ubuntu-26.04, windows-2025, macos-26) — 8.5
устанавливается `shivammathur/setup-php@v2` на `ubuntu-latest`.

## Docker Hub (`hub.docker.com/v2/repositories/library/<repo>/tags/<tag>` → HTTP code)

```
postgres:17 200
postgres:18 200
mysql:8.4 200
mysql:9.7 200
```

## composer-dependency-analyser README (`raw.githubusercontent.com/shipmonk-rnd/composer-dependency-analyser/master/README.md`)

- L52: «This tool reads your `composer.json` and scans all paths listed in `autoload` & `autoload-dev` sections»
- L65: «this is detected from `vendor/composer/installed.php`, so it requires installed dependencies»
- L77: «Any class that cannot be autoloaded gets reported as we cannot say if that one is shadowed or not»
- L83/L85: `--composer-json path/to/composer.json`; `--config path/to/config.php`
- L118: `->disableComposerAutoloadPathScan()`; L122–127: `ignoreErrors*` API с `ErrorType::…`;
  L130 `->ignoreUnknownClasses(['Memcached'])`, L131 `->ignoreUnknownClassesRegex(…)`
- L173: «Scanning codebase located elsewhere: … pointing `--composer-json` to `composer.json` of the other codebase»

Вывод: анализ пакета требует установленного vendor этого пакета (в CI — per-package `composer install` из P01.2).

## PHPStan baseline

- `phpstan.org/user-guide/baseline`: пример записи `message` + `count` + `path`; «If some of the ignored
  errors do not occur in the result anymore, PHPStan will let you know… `reportUnmatchedIgnoredErrors`».
- `raw.githubusercontent.com/phpstan/phpstan-src/2.2.x/src/Command/ErrorFormatter/BaselineNeonErrorFormatter.php`:
  L45 `$messageKey = $this->useRawMessage ? 'rawMessage' : 'message';` L85–87 `'identifier' => $identifier, 'count' => $identifierCount, 'path' => …`;
  L93–94 записи без identifier: `'count' => $totalCount, 'path' => …`.

Вывод: запись генерируемого baseline в PHPStan 2 = (`message`|`rawMessage`, `identifier`?, `count`, `path`).

## Pest upgrade guide (`raw.githubusercontent.com/pestphp/docs/5.x/upgrade-guide.md`)

```
## Upgrading To 5.x From 4.x
> **Estimated Upgrade Time**: 2 minutes
### Updating Dependencies — Pest 5 now requires PHP 8.4.0 or greater … update `pestphp/pest` to `^5.0` …
All other Pest-maintained plugins should be updated to version `^5.0`
### PHPUnit 13 Changes — Likelihood Of Impact: Medium … consult the PHPUnit 13 changelog
```

## Node release schedule (`raw.githubusercontent.com/nodejs/Release/main/schedule.json`)

```
v20 lts 2023-10-24 maintenance 2024-10-22 end 2026-04-30
v22 lts 2024-10-29 maintenance 2025-10-21 end 2027-04-30
v24 lts 2025-10-28 maintenance 2026-10-20 end 2028-04-30
```

## PHPUnit 13.0.0 changelog (`raw.githubusercontent.com/sebastianbergmann/phpunit/13.0.0/ChangeLog-13.0.md`)

Removed: `Assert::isType()` (#6054); `assertContainsOnly()`/`assertNotContainsOnly()` (#6057); `containsOnly()` (#6061);
support for PHP 8.3 (#6076); `testClassName()` on hook event VOs (#6141); `Configuration::includeTestSuite()/excludeTestSuite()` (#6230);
`--dont-report-useless-tests` (#6241); `#[CoversNothing]` on a test method (#6247); `#[RunClassInSeparateProcess]` (#6285);
version constraint string without operator (#6356). Deprecated (hard): `any()` matcher (#6461).
Репозиторий: `grep -rnE "isType\(|ContainsOnly|->any\(\)|RunClassInSeparateProcess|CoversNothing" tests` → 0.
