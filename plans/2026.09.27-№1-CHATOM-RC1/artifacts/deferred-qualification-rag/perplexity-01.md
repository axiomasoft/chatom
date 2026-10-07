# Perplexity capture

Date: 2026-10-07
Tool: perplexity.search

## Query

Мы проектируем финальную квалификацию Laravel package monorepo (PHP8.4, Laravel12/13, Testbench, Pest5/PHPUnit12/13, Infection0.35.6, Roave backward-compatibility-check8.23). Исходники ещё меняются: тяжёлые прогоны разрешены только после стабилизации; сейчас только подготовка/быстрые negatives. Сравни варианты и порекомендуй конкретную практику: (1) full PHP/package/JS suites и standalone reference consumers на source vs package artifacts; (2) PostgreSQL17/MySQL8.4 security sensitivity + natural EXPLAIN, isolated disposable *_test DB vs reused shared DB; (3) full-source mutation по отдельным security/consistency/general zones с total MSI и covered MSI, uncovered code, reused coverage привязанным к source/tests/env fingerprint, таймауты не превращать в killed; (4) Roave в отдельном Composer tools project с owning-package autoload, same-revision negatives, exit3 vs toolerror, проверка реального public release baseline vs HEAD^. Lock files library vs квалификационное evidence. Нужны ссылки только на первичные official docs/source для ключевых выводов; отдели наши policy-пороги95/90/75 от эмпирического доказательства. Ответ на русском до900слов; без совета запускать замеры/полные suites сейчас. Дополнительно PHP proc_open array command позволяет избежать shell interpolation для vendor-free launcher preflight?

## Tool response (verbatim)

Рекомендую двухфазную квалификацию: сейчас — подготовка конфигураций и быстрые negative-controls; после стабилизации — доказательства на неизменяемой ревизии и её package artifacts. Source-проверки, consumer-проверки, SQL sensitivity, mutation и BC-gate должны давать отдельные результаты: один общий «зелёный» статус скрывает пробелы.

## 1. Source и artifacts

Composer path по умолчанию может создавать symlink; symlink:false обеспечивает копирование, но это всё ещё не проверка release archive. Для archive repository Composer требует composer.json в корне архива.
Практика: подготовить full suites для source и независимые reference consumers для artifacts каждого owning package, включая совместную установку связанных пакетов. Consumer не должен видеть root autoload, root require-dev, исходники соседей или Testbench bootstrap; проверяет discovery/provider, migrations, config, публичные сценарии и JS assets, если они поставляются.
Матрица PHP8.4/Laravel12–13/Testbench/Pest5/PHPUnit12–13 — не слепое декартово произведение: каждая ячейка должна иметь разрешимый dependency graph. Зафиксировать exact versions; неподдерживаемая комбинация — явное исключение, не незаметный skip. Сейчас подготовить manifest ячеек и negatives: отсутствующий artifact-файл, неверный autoload, запрещённая source-ссылка.

## 2. SQL и изоляция

Рекомендую отдельные disposable PostgreSQL17/MySQL8.4 DB вида <run>_<worker>_test. Суффикс — только дополнительный guard: проверять host, фактическое имя DB, ownership/run token и ограниченные credentials; разрушительные операции запрещать при любом несоответствии. Shared server допустим, shared mutable database — нет.
Разделить два доказательства:
- Security sensitivity: контролируемое удаление tenant/scope/revocation predicate обязано ломать конкретный behavioral assertion на обеих СУБД, а не падать из-за синтаксиса или подключения.
- Natural EXPLAIN: реальный SQL и bindings, репрезентативные cardinality/selectivity и свежая статистика, без FORCE INDEX и отключения sequential scans.
PostgreSQL прямо предупреждает: план на игрушечной таблице нельзя экстраполировать на большую; статистика выборочная, поэтому точный snapshot costs хрупок. MySQL также связывает выбор плана со статистикой. Оба EXPLAIN ANALYZE действительно выполняют запрос.
Для будущего evidence сохранять SQL, bindings, dataset manifest, настройки и machine-readable plan; проверять содержательные свойства, а не обязательный index scan любой ценой.

## 3. Mutation и policy

Рекомендую полный production-source, разделённый на security/consistency/general zones: объединение зон покрывает весь source, пересечения явно учтены. Не использовать diff-only или --only-covered как финальную квалификацию: последний ограничивает mutation покрытыми файлами.
Для каждой зоны сохранять total MSI, covered MSI, generated/killed/escaped/uncovered/timeouts/errors и список исключений с обоснованием. Общий MSI считать по агрегированным числам мутантов, не усреднением процентов зон.
Пороги security95/consistency90/general75 — ваши policy, не научно установленная достаточность. Предлагаю применять их к total MSI, covered MSI показывать рядом; uncovered security-код и пережившие критические authorization negatives считать отдельными блокерами. Высокий MSI не доказывает отсутствие уязвимостей.
Infection поддерживает reused coverage через --coverage. По документации timeouts по умолчанию повышают результат как killed; --with-timeouts считает их escaped. Для закреплённой 0.35.6 подготовить проверку этого поведения: текущая документация не заменяет version-specific negative.
Coverage принимать только при совпадении fingerprint: source/tests/bootstrap/config, Composer locks, PHP/extensions/coverage driver, test runner, DB/schema/fixtures и значимые env settings. Fingerprint mismatch — отказ, не warning. Таймауты сохранять отдельно и не засчитывать в доказанные kills.

## 4. Roave и locks

Отдельный Composer tools project с собственным lock изолирует зависимости Roave от package test stack. Но проверяемый API определяется autoload owning package: Roave требует Composer autoload для source и committed Git changes.
Подготовить fixtures на одной исходной ревизии: unchanged сравнение — успешное; отдельный committed variant с удалённым public method/required parameter — обнаруженный BC-break; broken autoload/missing dependency — toolerror. «Same-revision negative» означает общий исходный snapshot, не сравнение идентичных SHA с ожиданием break.
exit3 принимать как BC-break только вместе с ожидаемой диагностикой fixture; любой nonzero не

Sources:
1. [getcomposer](https://getcomposer.org/doc/05-repositories.md)
2. [infection](https://infection.github.io/guide/command-line-options.html)
3. [github](https://github.com/Roave/BackwardCompatibilityCheck)

