# P00.1 — Baseline @ `87417ea685d767e56146960c192af407a801e52b`

Observed: 2026-09-27T11:06:46Z · image `sha256:8c49553e926aaa79e2fab3eb7c3ff22fea64116872daef820189543ae90fb997` · PHP 8.4.25 (cli) (built: Sep 15 2026 21:23:51) (NTS) · pcov 1.0.12 · Composer version 2.10.3 2026-08-27 13:34:23 · node v24.12.0 / npm 11.6.2

Resolution: composer.lock sha256 `de17683235be202a7a649cbe8b60151c97b6c83b1e7ebbc45142f2a2f353e35a`; packages: `larastan/larastan` v3.12.2, `laravel/framework` v13.33.0, `nikic/php-parser` v5.9.0, `orchestra/testbench` v11.3.0, `pestphp/pest` v4.7.8, `pestphp/pest-plugin-mutate` v4.0.1, `phpstan/phpstan` 2.2.16, `phpunit/phpunit` 12.5.33, `rector/rector` 2.6.7

## PHP

| Metric | Result | Exit | Reproduce |
|:--|:--|--:|:--|
| tests | {"errors":20,"failures":2,"first_failed":["FAILED \u001b[49;22m \u001b[1mTests\\Unit\\Voice\\FfprobeAttachmentProbeTest\u001b[22m \u001b[90m>\u001b[39m it…  \u001b[41;1m LogicException \u001b[49;22m  ","FAILED \u001b[49;22m \u001b[1mTests\\Feature\\AttachmentUploadTest\u001b[22m \u001b[90m>\u001b[39m it accepts a… \u001b[41;1m LogicException \u001b[49;22m  ","FAILED \u001b[49;22m \u001b[1mTests\\Feature\\AttachmentUploadTest\u001b[22m \u001b[90m>\u001b[39m it applies channel membershi…   "],"skipped":36,"tests":1763} | 2 | `php -d memory_limit=1G vendor/bin/pest --log-junit <raw>/junit.xml` |
| type coverage % | 99.8 | 0 | `vendor/bin/pest --type-coverage --min=0` |
| coverage lines % | 89.62 | 2 | `php -d memory_limit=1G vendor/bin/pest --coverage-clover <raw>/clover.xml` |
| infection as-configured | {"first_error_line":"Script infection handling the __exec_command event returned with error code 1"} | 1 | `cd tools/quality && composer exec infection -- run --configuration=infection.json5 --only-covered --min-msi=0 --no-progress` |
| phpstan attachments max | {"errors":0,"file_errors":10,"status":"ok","top_identifiers":[{"count":5,"identifier":"cast.string"},{"count":2,"identifier":"method.nonObject"},{"count":1,"identifier":"argument.type"},{"count":1,"identifier":"encapsedStringPart.nonString"},{"count":1,"identifier":"property.notFound"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/attachments/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan attachments max_strict | {"errors":0,"file_errors":23,"status":"ok","top_identifiers":[{"count":7,"identifier":"staticMethod.dynamicCall"},{"count":5,"identifier":"cast.string"},{"count":3,"identifier":"cast.useless"},{"count":2,"identifier":"method.nonObject"},{"count":1,"identifier":"argument.type"},{"count":1,"identifier":"booleanNot.exprNotBoolean"},{"count":1,"identifier":"encapsedStringPart.nonString"},{"count":1,"identifier":"property.notFound"},{"count":1,"identifier":"ternary.shortNotAllowed"},{"count":1,"identifier":"varTag.type"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/attachments/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan core max | {"first_line":"{\"totals\":{\"errors\":1,\"file_errors\":0},\"files\":{},\"errors\":[\"Internal error: Chatom\\\\Support\\\\Config::table(): Return value must be of type string, null returned while analysing file /app/packages/core/src/Models/Messages/Message.php\\n\\nRun PHPStan with -v option and post the stack trace to:\\nhttps:","status":"crash"} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/core/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan core max_strict | {"errors":0,"file_errors":599,"status":"ok","top_identifiers":[{"count":172,"identifier":"cast.string"},{"count":106,"identifier":"argument.type"},{"count":74,"identifier":"staticMethod.dynamicCall"},{"count":58,"identifier":"cast.useless"},{"count":53,"identifier":"cast.int"},{"count":49,"identifier":"return.type"},{"count":17,"identifier":"encapsedStringPart.nonString"},{"count":14,"identifier":"binaryOp.invalid"},{"count":13,"identifier":"method.nonObject"},{"count":7,"identifier":"function.alreadyNarrowedType"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/core/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan delivery max | {"errors":0,"file_errors":62,"status":"ok","top_identifiers":[{"count":45,"identifier":"cast.string"},{"count":5,"identifier":"cast.int"},{"count":3,"identifier":"argument.type"},{"count":3,"identifier":"offsetAccess.nonOffsetAccessible"},{"count":2,"identifier":"binaryOp.invalid"},{"count":2,"identifier":"return.type"},{"count":1,"identifier":"foreach.nonIterable"},{"count":1,"identifier":"property.notFound"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/delivery/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan delivery max_strict | {"errors":0,"file_errors":91,"status":"ok","top_identifiers":[{"count":45,"identifier":"cast.string"},{"count":25,"identifier":"cast.useless"},{"count":5,"identifier":"cast.int"},{"count":3,"identifier":"argument.type"},{"count":3,"identifier":"offsetAccess.nonOffsetAccessible"},{"count":3,"identifier":"staticMethod.dynamicCall"},{"count":2,"identifier":"binaryOp.invalid"},{"count":2,"identifier":"return.type"},{"count":1,"identifier":"booleanNot.exprNotBoolean"},{"count":1,"identifier":"foreach.nonIterable"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/delivery/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan forum max | {"errors":0,"file_errors":162,"status":"ok","top_identifiers":[{"count":123,"identifier":"cast.string"},{"count":15,"identifier":"cast.int"},{"count":11,"identifier":"method.nonObject"},{"count":6,"identifier":"argument.type"},{"count":4,"identifier":"offsetAccess.nonOffsetAccessible"},{"count":2,"identifier":"cast.double"},{"count":1,"identifier":"return.type"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/forum/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan forum max_strict | {"errors":0,"file_errors":330,"status":"ok","top_identifiers":[{"count":123,"identifier":"cast.string"},{"count":103,"identifier":"staticMethod.dynamicCall"},{"count":65,"identifier":"cast.useless"},{"count":15,"identifier":"cast.int"},{"count":11,"identifier":"method.nonObject"},{"count":6,"identifier":"argument.type"},{"count":4,"identifier":"offsetAccess.nonOffsetAccessible"},{"count":2,"identifier":"cast.double"},{"count":1,"identifier":"return.type"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/forum/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan poll max | {"errors":0,"file_errors":25,"status":"ok","top_identifiers":[{"count":11,"identifier":"cast.string"},{"count":5,"identifier":"argument.type"},{"count":3,"identifier":"cast.int"},{"count":2,"identifier":"method.nonObject"},{"count":2,"identifier":"offsetAccess.nonOffsetAccessible"},{"count":2,"identifier":"return.type"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/poll/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan poll max_strict | {"errors":0,"file_errors":37,"status":"ok","top_identifiers":[{"count":11,"identifier":"cast.string"},{"count":7,"identifier":"staticMethod.dynamicCall"},{"count":5,"identifier":"argument.type"},{"count":4,"identifier":"cast.useless"},{"count":3,"identifier":"cast.int"},{"count":2,"identifier":"method.nonObject"},{"count":2,"identifier":"offsetAccess.nonOffsetAccessible"},{"count":2,"identifier":"return.type"},{"count":1,"identifier":"notEqual.notAllowed"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/poll/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan presence max | {"errors":0,"file_errors":2,"status":"ok","top_identifiers":[{"count":1,"identifier":"cast.int"},{"count":1,"identifier":"cast.string"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/presence/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan presence max_strict | {"errors":0,"file_errors":2,"status":"ok","top_identifiers":[{"count":1,"identifier":"cast.int"},{"count":1,"identifier":"cast.string"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/presence/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan push max | {"errors":0,"file_errors":0,"status":"ok","top_identifiers":[{"count":1,"identifier":"none"}]} | 0 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/push/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan push max_strict | {"errors":0,"file_errors":0,"status":"ok","top_identifiers":[{"count":1,"identifier":"none"}]} | 0 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/push/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan search max | {"errors":0,"file_errors":4,"status":"ok","top_identifiers":[{"count":2,"identifier":"argument.type"},{"count":1,"identifier":"cast.string"},{"count":1,"identifier":"return.type"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/search/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan search max_strict | {"errors":0,"file_errors":8,"status":"ok","top_identifiers":[{"count":4,"identifier":"staticMethod.dynamicCall"},{"count":2,"identifier":"argument.type"},{"count":1,"identifier":"cast.string"},{"count":1,"identifier":"return.type"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/search/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan voice max | {"errors":0,"file_errors":8,"status":"ok","top_identifiers":[{"count":2,"identifier":"cast.int"},{"count":2,"identifier":"method.nonObject"},{"count":2,"identifier":"offsetAccess.nonOffsetAccessible"},{"count":1,"identifier":"argument.type"},{"count":1,"identifier":"cast.double"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00.neon packages/voice/src --level=10 --no-progress --error-format=json --memory-limit=2G` |
| phpstan voice max_strict | {"errors":0,"file_errors":9,"status":"ok","top_identifiers":[{"count":2,"identifier":"cast.int"},{"count":2,"identifier":"method.nonObject"},{"count":2,"identifier":"offsetAccess.nonOffsetAccessible"},{"count":1,"identifier":"argument.type"},{"count":1,"identifier":"cast.double"},{"count":1,"identifier":"ternary.shortNotAllowed"}]} | 1 | `vendor/bin/phpstan analyse -c phpstan-p00-strict.neon packages/voice/src --level=10 --no-progress --error-format=json --memory-limit=2G` |

## Mutation (Pest-native, scope: full)

| Zone | Status | MSI | Exit | Duration s |
|:--|:--|--:|--:|--:|
| `Chatom\Services\ChannelTypes` | ok | null | 2 | 11 |
| `Chatom\Pipeline\Pipes` | ok | null | 2 | 12 |
| `Chatom\Http\Resources` | ok | null | 2 | 12 |
| `Chatom\Services\Extensions` | ok | null | 2 | 13 |

Reproduce: `pest --mutate --everything --covered-only --parallel --class=<zone>`

## JS (`npm --prefix clients run <script> -w <workspace> --if-present`)

| Workspace | typecheck | test | build | dist bytes | entry gzip |
|:--|--:|--:|--:|--:|--:|
| client | 0 | 0 | 0 | 738655 | 17109 |
| forum | 0 | 0 | 0 | 313980 | 2599 |
| playground | 0 | 0 | 0 | 293688 | null |
| poll | 0 | 0 | 0 | 34224 | 2106 |
| react | 0 | 0 | 0 | 147425 | 5840 |
| voice | 0 | 0 | 0 | 37535 | 2379 |
| vue | 0 | 0 | 0 | 484309 | 17022 |
| widget | 0 | 0 | 0 | 2325647 | 77685 |

## Size (`git ls-files packages/<p>/src/*.php | xargs cat | wc -l`)

| Package | Files | Lines |
|:--|--:|--:|
| attachments | 8 | 906 |
| core | 342 | 26855 |
| delivery | 27 | 3117 |
| forum | 136 | 11332 |
| poll | 9 | 1205 |
| presence | 5 | 442 |
| push | 1 | 16 |
| search | 4 | 330 |
| voice | 5 | 559 |

## Drift vs F01

Нет расхождений по размерам с F01 (`findings/01-repo-baseline.md`).

## Limits

- phpstan core max: crash — {"totals":{"errors":1,"file_errors":0},"files":{},"errors":["Internal error: Chatom\\Support\\Config::table(): Return value must be of type string, null returned while analysing file /app/packages/core/src/Models/Messages/Message.php\n\nRun PHPStan with -v option and post the stack trace to:\nhttps:
- infection as-configured: exit 1 — Script infection handling the __exec_command event returned with error code 1
- coverage lines — только `packages/core/src` (`phpunit.xml` `<source>`); СУБД — только SQLite in-memory (PostgreSQL/MySQL — PLAN2.P01.4); performance suite не запускается (PLAN3.P11).

Уточнения фактического прогона (готовый measurement script сохранён 1:1):

- 22 падения serial tests (20 errors + 2 failures) связаны с отсутствием GD в заданном образе; 1705 tests passed, 36 skipped. Line coverage 89.62% получен при этих падениях и не представляет полностью успешный прогон.
- MSI не измерен: во всех четырёх Pest-native зонах начальные parallel tests завершились с exit 2, score отсутствует. `scope: full` означает, что запущены все зоны; `status: ok` у готового скрипта означает отсутствие timeout, а не успешные тесты.
- Infection as-configured остановился на неизвестной опции `--only-covered`, до проверки Pest adapter. `first_error_line` готового скрипта содержит итоговую строку Composer; первичная ошибка: `The "--only-covered" option does not exist.`
- Обычный Pest command использует все suites из `phpunit.xml`, включая Performance; отдельный performance benchmark не выполнялся. Строка выше о незапуске performance suite — ограничение шаблона renderer, не фактическое исключение suite.
- Host Node v24.12.0/npm 11.6.2 отличается от design-time Node 22; npm install exit 0 с EBADENGINE warnings. Все 24 workspace checks завершились с exit 0, размеры dist совпали с design-time measurements.
- Девять версий `resolution.packages` совпали с design §3.1; strict-rules 2.0.12 и Infection 0.31.9 совпали с research E2/E5. Lock SHA фиксирует первоначальный resolve; strict-rules устанавливался позднее в disposable worktree.

Self-check (seed 87417, random sample of strict-mode rows): `presence`: 2 errors, exit 1, `search`: 8 errors, exit 1, `core`: 599 errors, exit 1. Все три повторных измерения совпали. Disposable baseline worktree удалён.
