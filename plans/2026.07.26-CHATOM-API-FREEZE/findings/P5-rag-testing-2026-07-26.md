# RAG-заход фазы P5: тестирование пакета, гейты качества, матрица версий

> Слой 1 (внешнее сырьё). Дата обращения ко всем источникам — **2026-07-26**.
> Метод: context7 (`/websites/pestphp` — прямые цитаты доков Pest) + Perplexity (web) по
> релизному расписанию Laravel и матрице Testbench. Факты, взятые из сводки поисковика без
> сверки с первоисточником, помечены `[UNVERIFIED]`.
> Повод: `handoff.md` (Open risks, первая строка) зафиксировал RAG-долг ранних фаз — заход P4
> показал, что пересказ в `ref-*.md` может нести опровергаемую посылку (D26). Несущие внешние
> факты фазы P5 верифицированы здесь, а не переписаны из `ref-laravel-pkg-and-highload.md` A6.

---

## F1. Коридор поддерживаемых версий Laravel на 2026-07-26

- **Laravel 13 выпущен 2026-03-17**, требует **PHP ≥ 8.3** (официальная таблица — 8.3/8.4/8.5);
  bug-фиксы до Q3 2027, security до 2028-03-17.
- **Laravel 12**: bug-фиксы до 2026-08-13, security до 2027-02-24.
- **Laravel 11**: bug-фиксы завершены 2025-09-03, **security-фиксы завершены 2026-03-12** —
  на дату захода ветка вне поддержки.
- Политика поддержки одинакова для мажоров: 18 месяцев bug-фиксов, 2 года security; каденция
  релизов — годовая, ~Q1.
- Источник: https://laravel.com/docs/13.x/releases (Perplexity(web), 2026-07-26).
  `[UNVERIFIED: точные даты таблицы поддержки взяты из сводки поисковика, страница
  https://laravel.com/docs/13.x/releases#support-policy напрямую не открывалась]`

**Значение для плана.** `packages/*/composer.json` на `45e14d5` объявляет
`illuminate/*: ^11.0|^12.0` (`python3 -c "import json;print(json.load(open('packages/core/composer.json'))['require'])"`),
CI гоняет матрицу `PHP 8.2/8.3/8.4 × Laravel 11/12`. То есть половина заявленного коридора —
ветка вне поддержки, а текущий мажор фреймворка в коридор не входит вовсе. Это решение с
ценой для консьюмера (снятие `^11` = слом установки у тех, кто на 11; добавление `^13` = подъём
минимального PHP до 8.3 в соответствующей ветке матрицы), адресат — item P5.4.

## F2. Матрица Testbench ↔ Laravel

| Laravel | Testbench | Workbench | PHP |
|:--|:--|:--|:--|
| 11.x | 9.x | 9.x | ^8.2 |
| 12.x | 10.x | 10.x | ^8.2 |
| 13.x | 11.x | 11.x | ^8.3 |

- Источник: https://packages.tools/testbench (таблица совместимости) + релизная страница Laravel 13
  (Perplexity(web), 2026-07-26). Соответствие «major Laravel ↔ major Testbench» подтверждает и
  A6 `ref-laravel-pkg-and-highload.md` (9↔11, 10↔12) — новая строка здесь только 11↔13.
- Поддерживаемые ветки PHPUnit для Testbench 10/11 по сводке: 11.5.x / 12.5.x / 13.0.x
  `[UNVERIFIED: значения взяты из сводной таблицы поисковика, composer.json пакета не открывался]`.

**Значение:** CI обязан пинить Testbench по мажору Laravel через `include`-маппинг (в `ci.yml` на
`45e14d5` такой маппинг уже есть для 11→9 и 12→10); добавление ветки Laravel 13 тянет за собой
и строку Testbench 11, и подъём минимального PHP этой строки до 8.3.

## F3. Мутационное тестирование — нативная возможность Pest, отдельный пакет не нужен

- Запуск: `./vendor/bin/pest --mutate`, параллельно — `./vendor/bin/pest --mutate --parallel`.
- Порог: `./vendor/bin/pest --mutate --min=40` — «Enforces a minimum mutation testing score …
  If the score is below this threshold, Pest will report a failure».
- Требование к тестам: покрытие объявляется функцией `covers()` в тест-файле — мутации
  считаются по объявленному покрытию.
- Источник: https://pestphp.com/docs/mutation-testing и https://pestphp.com/docs/pest3-now-available
  (context7 `/websites/pestphp`, 2026-07-26).

**Значение:** в `composer.json` на `45e14d5` мутационного гейта нет (`grep -c mutate composer.json` → `0`),
но вводить Infection отдельной зависимостью не требуется — Pest 4 уже установлен (`pestphp/pest: ^4.0`).
Цена гейта — не новая зависимость, а обязательные `covers()` и время прогона. Адресат — P5.3.

## F4. Type coverage

- `./vendor/bin/pest --type-coverage --min=100` — падает, если покрытие типами ниже порога
  («ERROR Type coverage below expected: 91.6%. Minimum: 100.0%»).
- Источник: https://pestphp.com/docs/type-coverage (context7, 2026-07-26).

**Значение:** скрипт `test:types` (`--min=98`) в корневом `composer.json` на `45e14d5` есть, но в
`ci.yml` он не вызывается (`grep -cE 'test:types|--type-coverage' .github/workflows/ci.yml` → `0`) —
гейт существует только как локальная команда. Адресаты — P5.3 (порог) и P5.4 (место в пайплайне).

## F5. Arch-пресеты Pest

- Пресеты: `arch()->preset()->php()`, `->security()`, `->laravel()`; исключения — через
  `->ignoring(...)`: `arch()->preset()->security()->ignoring('md5')`,
  `arch()->preset()->laravel()->ignoring(User::class)`.
- Источник: https://pestphp.com/docs/arch-testing, https://pestphp.com/docs/pest3-now-available
  (context7, 2026-07-26).

**Значение:** на `45e14d5` в `tests/Arch/` — 3 файла и **5** вызовов `arch(`
(`grep -rc "arch(" tests/Arch/*.php` → `ArchTest.php:2`, `ContractsTest.php:3`, `ForumStructureTest.php:0`),
пресеты не используются ни разу (`grep -rc "preset()" tests/Arch` → `0`). Эталон экосистемы
(`azguard`, конвенция 9) пресеты применяет. Адресат — P5.2.

## F6. Привязка TestCase к путям в Pest (механика вариантных бутстрапов)

- Базовая форма: `pest()->extend(Tests\TestCase::class)->in('Feature');` — меняет класс, к
  которому привязан `$this`, для всех тестов каталога.
- Поддерживаются **glob-паттерны**: `pest()->extend(Tests\TestCase::class)->in('Feature/*Job*.php');`
- Группы: `pest()->extend(TestCase::class)->group('feature')->in('Feature');` — медленные контуры
  выделяются в группу и запускаются отдельно.
- Источник: https://pestphp.com/docs/configuring-tests, https://pestphp.com/docs/grouping-tests
  (context7, 2026-07-26).

**Значение:** приём vaulter'а «вариантный бутстрап = отдельная top-level папка со своим TestCase»
(`findings/azguard-vaulter-conventions.md` п.13) обусловлен привязкой ОДНОГО TestCase к пути;
glob-форма даёт вторую механику (файловый суффикс вместо папки), а `group()` — третью
(отдельная лента для тяжёлых бутстрапов). Выбор механики — решение P5.1, а не данность.

## F7. Workbench как стенд для живого e2e

- Workbench — часть Packages Toolkit: `vendor/bin/testbench workbench:install` скаффолдит
  мини-приложение вокруг пакета; `vendor/bin/testbench serve` его поднимает.
- Источник: https://packages.tools/workbench (A6 `ref-laravel-pkg-and-highload.md`, повторно
  подтверждён Perplexity(web) 2026-07-26 в связке с матрицей Testbench).
- Прецедент экосистемы: vaulter держит workbench отдельным e2e-стендом (`testbench.yaml` в корне,
  Hocuspocus, docker pgsql) и прямо фиксирует «НЕ участвует в обычных тестах»
  (`findings/azguard-vaulter-conventions.md` п.7); azguard workbench не использует вовсе.

**Значение:** у chatom на `45e14d5` ни `testbench.yaml`, ни каталога `workbench/` нет
(`ls testbench.yaml workbench` → оба отсутствуют). Значит live-харнес P5.5 — это новый стенд,
а не настройка существующего; цена включает и его появление. Адресат — P5.5.

## F8. Pest 4 browser testing (для полноты картины по «живому» контуру)

- Браузерный контур Pest 4 требует плагина Pest Browser + Playwright (npm) и каталога
  `tests/Browser/Screenshots` в `.gitignore`.
- Источник: https://pestphp.com/docs/browser-testing (context7, 2026-07-26).

**Значение:** браузерный контур в скоуп P5 НЕ входит (публичной вёрстки у PHP-пакетов нет;
трек `clients/*` вне скоупа по D1) — факт зафиксирован, чтобы решение «не делаем» было
записанным, а не забытым.

---

## Сводка «что этот заход изменил во входных допущениях»

1. **F1 — новое.** Коридор `^11|^12` на дату захода наполовину состоит из ветки вне поддержки,
   а текущий мажор (13) в него не входит. Ни одна фаза до P5 этого факта не несёт: `ref-*.md`
   A6 писан по матрице 11/12 и о ветке 13 не знает. Решение о коридоре — item P5.4, с ценой.
2. **F3 — уточнение.** Мутационный гейт не требует новой зависимости (Pest 4 нативно), значит
   аргумент «дорого, тянет Infection» при обсуждении порога в P5.3 недействителен; настоящая
   цена — обязательные `covers()` и время прогона.
3. **F6 — уточнение.** «Отдельная папка на вариантный бутстрап» — не единственная механика;
   у P5.1 три варианта (папка / glob / группа), и выбор надо обосновать, а не унаследовать.
