# P01 design — синтез внешнего ресерча (2026-09-26)

Captures: `artifacts/P01-design-rag/`. Версии перепроверяются исполнителем на дату исполнения
(`composer show`, `docker pull`), но контракт на них уже опирается.

| # | Вопрос | Вывод | Статус | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | Pest 5 на матрице L12/L13 | `pestphp/pest` v5.2.1: `php ^8.4`, `phpunit ^13.3.4`; Testbench v10.12 (L12 `^12.69.2`) и v11.3 (L13 `^13.32.0`) оба допускают `phpunit ^13.0.0` | RAG:✅ http-01 (Packagist) | P01.1 переводит dev-стек на Pest ^5 (D18) во всех ячейках; Testbench `^10.12\|^11.3` |
| E2 | Плагины Pest 5 | `pest-plugin-type-coverage` v5.0.2 (`phpstan ^2.2.7`), `pest-plugin-mutate` v5.0.2 (зависимость самого Pest), `pest-plugin-arch` v5.0.0; upgrade guide: «все Pest-maintained плагины → ^5.0», основной риск — изменения PHPUnit 13 | RAG:✅ pplx-03 + http-01 (Packagist, docs 5.x) | P01.1: `pest-plugin-type-coverage ^5`; отдельного `pest-plugin-mutate` не добавлять; поломки PHPUnit 13 чинятся в тестах, не в продукте |
| E3 | PHP 8.5 × Laravel | Laravel support policy: L12 PHP 8.2–8.5, L13 PHP 8.3–8.5; L11 security до 2026-03-12 (EOL) | RAG:✅ http-01 (laravel/docs 12.x releases.md) | P01.4: полная матрица 8.4/8.5 × L12/L13, L11 и 8.3 удаляются |
| E4 | PHP 8.5 в CI | `shivammathur/setup-php@v2` README перечисляет PHP 8.5 для текущих раннеров | RAG:✅ http-01 | P01.4: `php-version: '8.5'` без nightly-флагов |
| E5 | Образы СУБД | Docker Hub: `postgres:17`, `postgres:18`, `mysql:8.4`, `mysql:9.7` существуют (HTTP 200) | RAG:✅ http-01 · закрывает VERIFY `research-rag/pplx-15` | P01.4: service images пинятся major/minor-тегами |
| E6 | Формат baseline PHPStan 2 | генератор пишет записи `message` (или `rawMessage`), `identifier` (если есть), `count`, `path`; несовпавшие записи репортятся при `reportUnmatchedIgnoredErrors` (включён в `phpstan.neon`); PHPStan сам не мешает PR расширить baseline | RAG:✅ pplx-01 + http-01 (исходник `BaselineNeonErrorFormatter` 2.2.x) | P01.1: отдельный guard сравнивает мультимножество `(path, identifier, message)` с merge-base; рост любого ключа = fail, сокращение разрешено |
| E7 | composer-dependency-analyser в монорепо | 1.8.4 (2025-11-25); сканирует `autoload`/`autoload-dev` указанного `--composer-json`; требует **установленного vendor** (`vendor/composer/installed.php`); неавтозагружаемый класс → «unknown class» | RAG:✅ pplx-02 + http-01 (README) | P01.2: запуск только из per-package установки (свой vendor), конфиг `packages/<p>/composer-dependency-analyser.php`; в корневом vendor не гонять |
| E8 | Testbench per package | `WithWorkbench` + `testbench.yaml` (providers), `RefreshDatabase` гоняет миграции провайдера пакета | RAG:✅ `research-rag/ctx7-02` (переиспользовано) | P01.2: каркас TestCase + `testbench.yaml` в каждом пакете |
| E9 | Мутационный job CI | Infection 0.31 не имеет адаптера `pest` (`P00-design-rag` E5); Pest-native `--mutate` поставляется с Pest 5 | RAG:✅ переиспользовано `P00-design-rag` E5/E6 + http-01 (pest v5 require mutate) | P01.4: если P00.1 подтвердил неработающий job — заменить на `pest --mutate` (schedule, без порога); пороги — PLAN3.P12.3 |
| E10 | Node в CI | Node 20 EOL 2026-04-30; 22 maintenance до 2027-04-30; 24 LTS до 2028-04-30 | RAG:✅ http-01 (nodejs/Release schedule.json) | P01.4: support matrix `22`/`24`, CI на 24 (+22 в js-матрице); Node 20 удаляется |
| E11 | PHPUnit 13 удалённые API | `isType`, `assertContainsOnly`, `containsOnly`, `#[RunClassInSeparateProcess]`, `#[CoversNothing]` на методе, `any()` hard-deprecated; в `tests/` — 0 вхождений | RAG:✅ http-01 (ChangeLog-13.0.md) + `RAG:—` grep | P01.1: апгрейд ожидается без правок тестов; playbook на случай плагинов |

Отклонено: `research-rag/pplx-04` «shipmonk 1.8.4 от 2026-09-11» — Packagist даёт 2025-11-25
(на контракт не влияет, версия пинится `^1.8`).


## Design remediation 2026-09-27

DA-01–05: новые внешние утверждения не добавлены. Проверка по локальному vendor, реальным design code и собственным Docker-контейнерам; provenance, версии, команды и границы — `artifacts/design-remediation-2026-09-27/README.md`. Исторические captures сохраняются.
