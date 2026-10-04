# P00 design — examples (готовый код, эталонные выходы)

Код лежит файлами и копируется 1:1 (`research/P00-design.md` D-P00-02):

| Дизайн | → Files item | Item |
|:--|:--|:--|
| `artifacts/P00-design/code/P00/env/Dockerfile` | `artifacts/P00/env/Dockerfile` | P00.1 |
| `artifacts/P00-design/code/P00/phpstan/level-max.neon.dist` | `artifacts/P00/phpstan/level-max.neon.dist` | P00.1 |
| `artifacts/P00-design/code/P00/phpstan/level-max-strict.neon.dist` | `artifacts/P00/phpstan/level-max-strict.neon.dist` | P00.1 |
| `artifacts/P00-design/code/P00/scripts/baseline.sh` | `artifacts/P00/scripts/baseline.sh` | P00.1 |
| `artifacts/P00-design/code/P00/scripts/surface-catalog.php` | `artifacts/P00/scripts/surface-catalog.php` | P00.2 |
| `artifacts/P00-design/code/P00/scripts/ts-imports.mjs` | `artifacts/P00/scripts/ts-imports.mjs` | P00.2 |

## 1 Dockerfile (P00.1)

```dockerfile
FROM php:8.4-cli
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libzip-dev libicu-dev && rm -rf /var/lib/apt/lists/*
RUN docker-php-ext-install zip intl bcmath
RUN pecl install pcov-1.0.12 && docker-php-ext-enable pcov
RUN echo 'memory_limit=2G' > /usr/local/etc/php/conf.d/zz-memory.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
```

Проверка образа: `docker run --rm chatom-php84 php --ri pcov` → строки `PCOV support => Enabled`, `PCOV version => 1.0.12`.

## 2 PHPStan measurement configs (P00.1)

```neon
# level-max.neon.dist                     # level-max-strict.neon.dist = то же + strict rules
includes:                                 # includes:
    - vendor/larastan/larastan/extension.neon   #   - vendor/larastan/larastan/extension.neon
                                          #   - vendor/phpstan/phpstan-strict-rules/rules.neon
parameters:
    checkModelProperties: true
    checkPhpDocMissingReturn: true
    reportUnmatchedIgnoredErrors: false
```

Worked example (дизайн, host 8.3): `phpstan analyse -c phpstan-p00.neon packages/push/src --level=10 --error-format=json`
→ exit 0, `totals {"errors":0,"file_errors":0}` → фрагмент `{"status":"ok","errors":0,"file_errors":0,"top_identifiers":[]}`;
`packages/search/src` → exit 1, `file_errors: 4` → `status: ok` (exit 1 — найденные ошибки, не crash).

## 3 `baseline.sh` (P00.1) — структура и эталон dry-run

Функции (полный код — файл): `run_metric <log> <cmd…>` (RC, DURATION, raw-лог), `fragment <json.path> <json>`
(`$OUT/metrics/<path>.json`), `record` (= `{command, exit_code, duration_s, result}`), шаги `step_env`, `step_resolve`,
`step_tests`, `step_types`, `step_coverage`, `step_phpstan` (9 пакетов × `max`/`max_strict`), `step_infection`,
`step_mutation` (бюджет 1800 с), `step_js` (8 workspaces × typecheck/test/build + dist), `step_size`, `assemble` +
`render_md` (строят `findings/P00/baseline.{json,md}`; `drift` — размеры против F01).

Эталон `DRY_RUN=1` (58 строк; первые и ключевые):

```text
DRY: docker image inspect --format \{\{.Id\}\} chatom-php84
DRY: php_in php -v
DRY: php_in php --ri pcov
DRY: php_in composer -V
DRY: php_in composer update --no-interaction --prefer-dist --no-progress
DRY: php_in php -d memory_limit=1G vendor/bin/pest --log-junit var/p00-baseline/raw/junit.xml
DRY: php_in vendor/bin/pest --type-coverage --min=0
DRY: php_in php -d memory_limit=1G vendor/bin/pest --coverage-clover var/p00-baseline/raw/clover.xml
DRY: php_in vendor/bin/phpstan analyse -c phpstan-p00.neon packages/core/src --level=10 --no-progress --error-format=json --memory-limit=2G
…  (18 строк `vendor/bin/phpstan analyse`, все с `--level=10`; между сериями — `composer require --dev … phpstan-strict-rules:\^2.0`)
DRY: php_in composer install -d tools/quality --prefer-dist --no-interaction --no-progress
DRY: php_in bash -c cd\ tools/quality\ \&\&\ … composer\ exec\ infection\ --\ run …
DRY: php_in timeout 1800 vendor/bin/pest --mutate --everything --covered-only --parallel --class=Chatom\\Services\\ChannelTypes
…  (4 зоны)
DRY: npm --prefix <WT>/clients install --no-audit --no-fund
…  (24 строки `npm … run {typecheck,test,build} -w <workspace> --if-present`)
```

## 4 `baseline.json` — форма (worked example с числами размеров на `18fdea8`)

```json
{
  "commit": "<git rev-parse HEAD>",
  "observed_at": "2026-..T..Z",
  "environment": {"image_id": "sha256:…", "php": "PHP 8.4.x (cli) …", "pcov": "1.0.12", "composer": "Composer version 2.x …", "node": "v22.11.0", "npm": "…"},
  "resolution": {"observed_at": "…", "lock_sha256": "…", "packages": {"laravel/framework": "v13.x", "pestphp/pest": "v4.x", "…": "…"},
                 "composer_update": {"command": "…", "exit_code": 0, "duration_s": 40, "result": null}},
  "php": {
    "tests": {"command": "…", "exit_code": 0, "duration_s": 0, "result": {"tests": 0, "failures": 0, "errors": 0, "skipped": 0, "first_failed": []}},
    "type_coverage": {"command": "vendor/bin/pest --type-coverage --min=0", "exit_code": 0, "duration_s": 0, "result": 98.1},
    "coverage_lines": {"command": "…", "exit_code": 0, "duration_s": 0, "result": "96.40"},
    "phpstan": {"core": {"max": {"command": "vendor/bin/phpstan analyse -c phpstan-p00.neon packages/core/src --level=10 …", "exit_code": 1, "duration_s": 0,
                                 "result": {"status": "ok", "errors": 0, "file_errors": 0, "top_identifiers": [{"identifier": "…", "count": 0}]}},
                         "max_strict": {"…": "…"}},
                "…8 пакетов…": {}},
    "infection_as_configured": {"command": "…", "exit_code": 1, "duration_s": 0, "result": {"first_error_line": "…pest…"}},
    "mutation": {"method": "pest --mutate --everything --covered-only --parallel --class=<zone>", "budget_s": 1800, "scope": "full|reduced",
                 "zones": [{"zone": "Chatom\\Services\\ChannelTypes", "status": "ok|timeout|skipped-budget", "exit_code": 0, "duration_s": 0, "msi": 0}]}
  },
  "js_install": {"command": "npm --prefix clients install --no-audit --no-fund", "exit_code": 0, "duration_s": 0, "result": null},
  "js": {"client": {"typecheck": {"exit_code": 0, "duration_s": 0}, "test": {"…": 0}, "build": {"…": 0}, "dist_bytes": 0, "entry_gzip_bytes": 0}, "…7 workspaces…": {}},
  "size": {"core": {"files": 342, "lines": 26855}, "delivery": {"files": 27, "lines": 3117}, "attachments": {"files": 8, "lines": 906},
           "presence": {"files": 5, "lines": 442}, "search": {"files": 4, "lines": 330}, "push": {"files": 1, "lines": 16},
           "forum": {"files": 136, "lines": 11332}, "poll": {"files": 9, "lines": 1205}, "voice": {"files": 5, "lines": 559},
           "clients_client": {"files": 0}, "…": {}},
  "drift": []
}
```

`drift` worked example: если бы `size.core` был `{files: 343, lines: 26900}`, то
`drift = [{"metric": "size.core", "f01": {"files": 342, "lines": 26855}, "measured": {"files": 343, "lines": 26900}}]`,
а `baseline.md §Drift vs F01` — строка ``- `size.core`: F01 {"files":342,"lines":26855} → measured {"files":343,"lines":26900}``.
Фактический JS/size-результат дизайна: `artifacts/P00-design/facts/baseline-host-size-js.json`.

## 5 `surface-catalog.php` + `ts-imports.mjs` (P00.2) — алгоритм

`collect()` — `git ls-files 'packages/*/src/*.php'` → парсинг (`ParserFactory::createForNewestSupportedVersion`) → `NameResolver` →
типы (`ClassLike` с именем: kind/final/abstract/readonly, пакет = 2-й сегмент пути) + строковые константы классов + ссылки
(все `Name\FullyQualified` + `use`/group-use); `resolveUsage()` — `used_by`, `imports.php`, `external_refs` (D-P00-05);
`ownership()` — по D-P00-09; затем `layer`/`in_api_snapshot`/`foreign_namespace` (D-P00-06…08); `emit()` — рекурсивная
сортировка, `JSON_PRETTY_PRINT|UNESCAPED_SLASHES|UNESCAPED_UNICODE`, без времени и абсолютных путей.
`ts-imports.mjs` — `git ls-files clients/*/src/*.{ts,tsx,vue}`, regex `import…from`/`export…from`/`import()`/`import '…'`;
`@chatom/<name>` → workspace по `package.json#name`; относительный путь за пределы workspace → ребро; self-рёбра не пишутся.

## 6 Эталонные выходы на `18fdea8` (worked example «репозиторий → каталог»)

- Полный эталон: `artifacts/P00-design/facts/surface-catalog.expected.json` (= вывод без `generator`), TS: `facts/ts-imports.expected.json`.
- Сводка: `facts/surface-catalog.summary.json` — её команда (для сравнения, если продукт изменился после `18fdea8`):

```bash
jq -S '{types:(.types|length), by_package:([.types[]|.package]|group_by(.)|map({(.[0]):length})|add),
  foreign_namespace:(.foreign_namespace|map(.package)|group_by(.)|map({(.[0]):length})|add),
  imports_php:(.imports.php|map_values(map_values(.count))), in_api_snapshot:([.types[]|select(.in_api_snapshot)]|length),
  ownership:(.ownership|map_values(length)), unresolved:(.unresolved|group_by(.kind)|map({(.[0].kind):length})|add)}' cat.json
```

- Выдержки из эталона:

```json
{"fqcn": "Chatom\\Models\\Attachments\\Attachment", "package": "attachments", "kind": "class", "layer": "implementer-public", "used_by": ["core", "forum"], "…": "…"}
{"fqcn": "Chatom\\Support\\PanelTransaction", "package": "core", "layer": "implementer-public", "used_by": ["attachments", "delivery", "forum"], "…": "…"}
"imports": {"php": {"core": {"attachments": {"count": 4, "fqcns": ["Chatom\\Models\\Attachments\\Attachment"]}},
                    "forum": {"attachments": {"count": 1, "fqcns": ["Chatom\\Models\\Attachments\\Attachment"]}, "core": {"count": 225, "…": []}}},
            "ts": {"react": {"vue": {"count": 1, "specifiers": ["@chatom/vue/style.css"]}, "client": {"count": 17, "…": []}}}}
"ownership": {"tables": {"outbox": {"owners": ["core"], "declared_in": [{"package": "core", "at": "packages/core/src/Schema/PanelTablesBuilder.php:468"}], "used_in": []}}}
"unresolved": [{"kind": "table", "at": "packages/delivery/database/migrations/2024_01_01_000008_create_chatom_outbox_table.php:14"}, "…"]
```

## 7 Шаблон `findings/P00/surface-catalog.md` (P00.2 шаг 9; каждое число — из указанной команды над `surface-catalog.json`)

```markdown
# P00.2 — Surface catalog @ `<generator.commit>`

## Reproduce
<команды §4 P00.2 шаги 3–6 дословно>; `composer why nikic/php-parser` → <вывод, 5 строк>; parser `<generator.parser>`,
script sha256 `<generator.script_sha256>`; `cmp` двух прогонов = 0; сравнение с эталоном дизайна: <пусто | объяснение>.

## Сводка
<таблица из jq §6: типы по пакетам и видам, final/non-final, in_api_snapshot, layer>

## Матрица пакет→пакет (PHP)        ← `.imports.php | map_values(map_values(.count))`
## Матрица workspace→workspace (TS) ← `.imports.ts | map_values(map_values(.count))`

## Топ-30 межпакетных core-типов (кандидаты #[Spi] для P04)
← `[.types[]|select(.package=="core" and (.used_by|length)>0)] | sort_by(-(.used_by|length), .fqcn) | .[:30] | .[] | "\(.fqcn) \(.used_by|join(","))"`

## Foreign namespace (полный список)   ← `.foreign_namespace[] | "\(.package) \(.fqcn)"`
## Владельцы поверхностей и конфликты  ← `.ownership | to_entries[] | .key as $k | .value | to_entries[] | select((.value.owners|length)!=1) | "\($k) \(.key) \(.value.owners)"`
   + явная строка: таблицы delivery/attachments объявлены в core (`PanelTablesBuilder`), миграции delivery — unresolved.
## Unresolved                          ← `.unresolved[] | "\(.kind) \(.at)"`
## Расхождения                         ← ADR-0004/`ArchitectureGateScanner` (правила layer — D-P00-06, не дублируются) и F01
   (537 типов, 44 foreign, ~60 core-типов в companions: `[.imports.php | to_entries[] | select(.key|IN("forum","poll","voice")) | .value.core.fqcns[]] | unique | length`).
```
