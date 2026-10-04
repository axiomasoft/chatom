# P03 design — синтез внешнего ресерча (2026-09-26)

Captures: `artifacts/P03-design-rag/` (индекс — `README.md`). Ответ поисковика — провенанс;
каждый вывод, меняющий контракт, подтверждён первичным источником (`http-01`) или экспериментом
дизайнера в scratch (`artifacts/P03-design/facts/dryrun-P03.md`). Версии перепроверяются исполнителем
на дату исполнения.

| # | Вопрос | Вывод | Статус | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | Rector: переименование методов/свойств/параметров и именованных аргументов | Правила Renaming в rector-src@main: `RenameClassRector`, `RenameMethodRector` (конфиг `MethodCallRename(class, old, new)` — по классу), `RenamePropertyRector`, `RenameStaticMethodRector`, `RenameClassConstFetchRector`, `RenameStringRector`, … — **правила переименования параметра с правкой именованных аргументов нет**; `RenameParamToMatchTypeRector` — эвристика по типу, не карта; latest `rector/rector` 2.6.7 | RAG:✅ pplx-01 + исходник/листинг `http-01` | Переименования терминов (P03.3/P03.4) — не Rector, а `rename-terms.php`: согласованная текстовая замена всех форм термина во всех поверхностях сразу (объявления, вызовы, `name:`-аргументы, строки, docs) → именованные аргументы консистентны по построению; коллизии ловит `collide-scope.php` (php-parser). Rector остаётся только для **перемещений классов** (P03.1/P03.2, как в P02 E2) |
| E2 | ts-morph `rename()` | Семантический rename по language service; строки и комментарии — только opt-in (`renameInStrings`/`renameInComments`, по умолчанию `false`), ключи объектов (wire-поля) не следуют за переменной; `.vue` SFC не поддерживаются нативно (нужны Vue language tools) | RAG:✅ pplx-02 + docs `http-01` | JS/TS/Vue/CSS — тем же `rename-terms.php` (канал `js`), с таблицей исключений UI-смысла «panel» (`term-exceptions-p03.tsv`); доказательство — `pnpm -r typecheck test build` + client-surface snapshot. ts-morph не вводится (не видит `.vue` и wire-строки `?panel=`) |
| E3 | Токенизация PHP для инструмента | `PhpToken::tokenize()` (PHP ≥ 8.0) возвращает токены без потерь; но для терминов, удаляемых из **всех** поверхностей, токенная и текстовая замена эквивалентны (все классы токенов включаются) — выбран текстовый уровень + исключения по строкам | RAG:✅ php.net (`http-01`) + эксперимент (dry run A: 525 файлов, suite зелёный кроме известных) | `rename-terms.php` — текстовый; области действия правил — каналы `php|js|docs` и `scope`-глобы; `exact` не соседствует с `[A-Za-z0-9_-]`; `regex` для контекстных ключей (`X01`) |

Отклонено/уточнено:
- Каркас фазы (Design Guidance) предлагал `RenameMethodRector`/`RenamePropertyRector`/`RenameParamRector` и ts-morph —
  отклонено E1/E2: нужна конфигурация на каждый класс×метод (сотни строк), нет правила параметров, нет `.vue`.
- Внешний факт, найденный экспериментом (не поиском): `git grep -F` (git 2.43, PCRE `\Q…\E`) **молча** не находит
  строки с `\E` (например `Chatom\Enums\…`) → `verify` инструментов P02/P03 переписан на PHP-скан (`dryrun-P03.md`).
