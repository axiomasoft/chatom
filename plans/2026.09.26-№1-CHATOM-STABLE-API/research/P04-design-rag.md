# P04 design — синтез внешнего ресерча (2026-09-27)

Captures: `artifacts/P04-design-rag/` (индекс — `README.md`). Ответ поисковика — провенанс; вывод, меняющий контракт,
подтверждён первичным источником (`http-01`) или экспериментом дизайнера в scratch (прототип гейта/манифеста/ядра DTO —
`artifacts/P04-design/code/`, `facts/kernel-worked-example.out`, фикстуры с эталонным выводом). Версии перепроверяются исполнителем
на дату исполнения (`composer show phpstan/phpdoc-parser nikic/php-parser`).

| # | Вопрос | Вывод | Статус | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | Семантика SemVer для интерфейсов: «вызывать» vs «реализовывать»; эволюция без BC-break | Symfony BC promise: для реализаторов «Add method — No», добавление аргумента (даже с default) и return type — No; parent interface — только без новых методов; эволюция — новым отдельным интерфейсом; `@internal` вне обещания | RAG:✅ pplx-01 + `http-01` §1 (symfony.com bc.html) | `#[Spi(kind: IMPLEMENT|CALL)]`: добавление метода в IMPLEMENT-тип = MAJOR, расширение — новый capability-интерфейс (`…Aware`/`Supports…`), не абстрактный класс с default-методами (D-P04-05); `#[Api]`-интерфейсы приложение не реализует → новый метод = MINOR; semver-policy (P04.5) — таблица по слоям |
| E2 | Разбор generics/phpdoc в гейте | `phpstan/phpdoc-parser` 2.3.5 (2026-08-31, MIT, `php ^7.4\|^8.0`); API 2.x: `ParserConfig` → `Lexer`/`ConstExprParser`/`TypeParser`/`PhpDocParser` → `TokenIterator`; tag-accessors, `GenericTypeNode`; **имена не резолвит** | RAG:✅ pplx-02 + ctx7-01 + `http-01` §2 + прототип в scratch | Гейт R5/R6 резолвит имена сам по use-map файла (nikic/php-parser); `@template*`-имена исключаются (найдено прототипом: `getTemplateTagValues()` не видит `@template-covariant`). `require-dev`: `phpstan/phpdoc-parser ^2.3`, `nikic/php-parser ^5.4` явно (сейчас транзитивны) |
| E3 | `with*()` у `final readonly` DTO на PHP ^8.4 | clone-with (`clone($o, [...])`) — только PHP 8.5; в 8.3/8.4 readonly-свойство меняется лишь внутри `__clone()` | RAG:✅ pplx-03 (wiki.php.net readonly_amendments, clone_with_v2) | Платформа D18 = PHP ^8.4 → `with*()` строит `new self(...)` с именованными аргументами (повторная валидация инвариантов — плюс); clone-with — кандидат после подъёма минимума до 8.5 (не в 1.0) |
| E4 | Аргументы атрибутов и момент валидации | Аргументы — литералы/константные выражения (константы классов, named args); конструктор атрибута вызывается при `ReflectionAttribute::newInstance()` | RAG:✅ `http-01` §3 (php.net attributes syntax) + прототип (R3 `invalid-marker`) | `Spi::IMPLEMENT/CALL` — строковые константы класса атрибута; валидация `kind`/`since` в конструкторе → гейт вызывает `newInstance()` и сообщает R3 |
| E5 | Исключение internal из Roave BC-check; PHPStan `@internal` | Roave: только regex-baseline; PHPStan: граница `@internal` — корневой namespace, не пакет | RAG:✅ переиспользованы `artifacts/research-rag/pplx-02-roave-bc.md`, `pplx-03-phpstan-internal.md` | Собственный гейт по пакетам обязателен (R6); semver-policy фиксирует regex `#\\Internal\\#` для Roave (PLAN3.P12.5/P14 настраивают) |

Отклонено/уточнено:
- Каркас фазы допускал «абстрактные базовые классы с default-методами» для расширения SPI — отклонено E1: добавление метода в
  расширяемый класс конфликтует с одноимёнными методами наследников; выбран новый интерфейс (D-P04-05).
- Каркас предлагал `MemberId` — отклонено дизайном (членство идентифицируется `ChannelId + ActorRef`, отдельного id в API нет; D-P04-10).
- Внешний факт, найденный прототипом (не поиском): у `ReflectionMethod` методы трейта считаются объявленными в классе → гейт отсекает
  члены, чей файл вне `packages/` (API фреймворка, например `Dispatchable::broadcast()`).


## Design remediation 2026-09-27

DA-01–05: новые внешние утверждения не добавлены. Проверка по локальному vendor, реальным design code и собственным Docker-контейнерам; provenance, версии, команды и границы — `artifacts/design-remediation-2026-09-27/README.md`. Исторические captures сохраняются.
