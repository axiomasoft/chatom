# Правило слоёв и направления зависимостей

> Развёртка философии («Слои: core → feature-пакеты → консьюмер», `brief/00-brief.md`)
> поверх состава ядра и feature-пакетов, зафиксированного P1.4 (`root/core-boundary.md`).
> Документ формулирует ПРОВЕРЯЕМОЕ правило, а не декларацию: каждый инвариант несёт
> способ проверки. Все числа и команды — на дереве `45e14d5`; неизменность кода
> относительно якоря подтверждена пустым выводом `git diff --stat 45e14d5 HEAD --
> packages`. Артефакт НЕ входит в `## 7. Contracts` плана и сам ничего не замораживает —
> каждое следствие адресовано дальше поимённо.
>
> `RAG:— (repo-grounded: brief/00-brief.md ФИЛОСОФИЯ «Слои: core → feature-пакеты →
> консьюмер», root/core-boundary.md, research/06-model-stress-test.md §5,
> findings/azguard-vaulter-conventions.md «Сводные конвенции» пп. 2, 5, 8, 11, 13,
> research/01-core-boundary-options.md §5–§6, findings/current-code-surface.md §2 §10)`

## 1. Слои и что каждому разрешено знать

| Слой | Разрешено знать | Не разрешено |
|---|---|---|
| **Ядро** (`packages/core`) | Laravel (`illuminate/*`) и собственные контракты (`src/Contracts/**`) | Ничего о namespace'ах feature-пакетов; ничего о конкретном хост-приложении |
| **Feature-пакет** (`packages/{forum,poll,voice}`, будущие `chatom-{attachments,presence,search,webhooks,push}`) | Публичная поверхность ядра (контракты, фасад, объявленные точки расширения из раздела 3) | Внутренние (неопубликованные) классы ядра; внутренности другого feature-пакета |
| **Консьюмер** | Публичная поверхность ВСЕХ установленных пакетов (контракты, фасады, конфиг, ресурсы) | Внутреннее устройство любого пакета — только то, что пакет объявил публичным |
| **Хост-приложение** | Источник `auth`/сущностей (`Chatable`, `UserResolver`), которые пакеты потребляют через контракт | — (хост не является пакетом chatom, направление обратное: пакеты читают хост через объявленный контракт, а не наоборот) |

Направление знания — строго вниз по списку; хост-приложение стоит вне пирамиды как
поставщик реализаций контрактов `Chatable`/`UserResolver`, а не как её слой.

## 2. Инварианты L1…L7

Минимальный обязательный набор (расширять можно, сокращать нельзя). «Статус» — ровно
одно значение из `соблюдается` / `нарушается: <кратко>` / `не проверялось`.

| # | Инвариант | Чем проверяется | Кем (фаза) | Статус на 45e14d5 |
|---|---|---|---|---|
| L1 | Ядро не содержит ни одного `use` из неймспейсов feature-пакетов | Команда direction-теста (см. «Команды» ниже, C1) → `0` | P5.2 (direction-тест, УСЛ-5) | соблюдается |
| L2 | Composer-требования ядра не содержат собственных feature-пакетов | Команда чтения `require` ядра (см. «Команды» ниже, C2) → `0` | P3.1 (композер-граф, КРИТ-1) | соблюдается |
| L3 | Feature-пакет обращается к ядру только через объявленную публичную поверхность (контракты, фасад, объявленные точки расширения) | `research/06-model-stress-test.md` §5 — команда даёт `14` уникальных обращений `forum`→ядро; классификация каждого против реестра `EXT-*` (`findings/current-code-surface.md` §10) — раздел 5 ниже; «законность» точки — семантическое свойство (назван ли механизм явно), не грамматическое, машинно считается только количество, класс — ревью против реестра | P2.1/P2.6 (вердикты по 21 контракту + реестр extension points) | нарушается: 9 из 14 обращений (`7` требуют контракта + `2` дефекта) не покрыты объявленной точкой расширения — раздел 5 |
| L4 | Ни один пакет не пишет в таблицы чужого пакета | Команды поиска сырых упоминаний таблиц ядра и ALTER'ов чужих таблиц (см. «Команды» ниже, C3, C4); регулярка не отличает комментарий от кода записи — окончательно подтверждается код-ревью миграций | P4.7 (миграционный контракт) | соблюдается |
| L5 | Порядок и позиции pipeline объявлены и не зависят от факта установки конкретного пакета | Реестр позиций документирован (`root/core-boundary.md` §4 — `5` внешних пайпов, якорь `after:<ядровый пайп>`, номер в якоре); arch-тест на детерминированный порядок ПРИ ДВУХ установленных пакетах ещё не спроектирован (форма реестра — предмет P2.6, сам тест — P5.1/P5.2) — до появления теста проверка ревью | P2.6 (форма реестра) / P5.1–P5.2 (arch-тест) | не проверялось |
| L6 | Ядро запускается и проходит свою сьюту при нуле установленных feature-пакетов | Отдельный бутстрап Testbench «ядро в одиночестве» (УСЛ-3): проверка каталога тестов (см. «Команды» ниже, C5) на `45e14d5` папки под изолированный core-only бутстрап не даёт (только `tests/{Arch,Feature,Unit,Fixtures,Support}`, все три `Feature/*`/`Unit/*`-поддиректории — под `Forum`/`Poll`/`Voice`, не под «core alone») — бутстрап ещё не существует | P5.1 (проектирует УСЛ-3, P7 включает в CI) | не проверялось |
| L7 | Консьюмер не обязан знать о внутреннем устройстве ни одного пакета (только публичная поверхность) | Ревью, потому что паритет фасада с публичным API — открытое решение P2.2 (состав фасада после переезда), а покрытие документации — P8.1; машинного гейта «консьюмер не видит внутренностей» сегодня нет | P2.2 (фасад) / P8.1 (покрытие документации) | не проверялось |

**Команды** (дерево `45e14d5`, выполняются из корня репозитория):

```
C1) grep -rn 'Chatom\(Forum|Poll|Voice\)' packages/core/src | wc -l
    → 0
C2) grep -E '"(chatom|axioma-studio)/(forum|poll|voice)"' packages/core/composer.json | wc -l
    → 0
C3) grep -rn "chatom_\(channels|messages|members|reactions|mentions|pins\)" packages/{forum,poll,voice}/src --include=*.php
    → 3 совпадения, все в комментариях/докблоках (без Model::query()->create|update|insert рядом)
C4) grep -rn "Schema::table('chatom_" packages/{forum,poll,voice} --include=*.php
    (исключая собственные *_forum_*/*_poll_*/*_voice_*-таблицы) → 0 ALTER'ов на таблицах ядра
C5) find tests -maxdepth 2 -type d
    → tests/{Arch,Feature,Unit,Fixtures,Support} (+ Feature/{Forum,Poll,Voice}, Unit/{Forum,Voice}) — нет core-only
```

**Anti-подгонка (P1.3 vs здесь).** Число `14` воспроизводится тем же измерением, что и
`research/06-model-stress-test.md` §5 (P1.3), той же командой на том же дереве
`45e14d5` — расхождения между P1.3 и этим документом нет, обе величины совпадают.

## 3. Разрешённые механизмы расширения (снизу вверх)

Каждый — со ссылкой на фактический механизм в коде, не в общем виде
(`findings/current-code-surface.md` §10).

| Механизм | Как объявляется | Фактическая ссылка |
|---|---|---|
| **Manager/driver** (5 осей: broadcast, storage, push, search, presence) | `ChatManager` (Manager-pattern): `chatom.drivers.{type}` name → фабрика; runtime `ChatManager::extend(type, name, Closure)`; fail-fast на неизвестном имени | `Contracts\Drivers\{BroadcastDriver,PushDriver,SearchDriver,StorageDriver}`, `Contracts\Presence\PresenceStore` — встроенные реализации `Null*`/`ArrayPresenceStore` |
| **Panel-provider** | abstract `ChatPanelProvider` (переопределяемые `panel()`, `fillMessage()`, `presentMessage()`, `pipes()`, `booted()`); config `chatom.panels[]` — FQCN-список (config-cache safe); runtime `Chatom::registerPanel()` | `ForumPanelProvider extends ChatPanelProvider` — единственный доказательный потребитель (D1) |
| **Именованные позиции pipeline** | config `chatom.pipeline.send_message` (полный список) + `ChannelTypeDefinition.extra_pipes` + `Panel::pipes()` (append) / `Panel::pipeline()` (полная замена); контракт `MessagePipe` | `5` внешних пайпов на объявленных позициях `after:<ядровый пайп>` — `root/core-boundary.md` §4 |
| **Extension registry** (узлы документа) | `ExtensionRegistry::fromConfig` — presets + `chatom.extensions`; `ExtensionTypeDefinition` (handler FQCN `ExtensionHandler`, payload FQCN `ExtensionPayload`) | presets `chatom.image`, `chatom.link-card`; пакеты `chatom.poll` (interactive), `chatom.voice` (render-only) |
| **Config-swappable FQCN** | Контракт + `chatom.<ключ>` = FQCN реализации, с дефолтом | `UserResolver` (`chatom.user.resolver`, дефолт `AuthUserResolver`); `IdStrategy` (`chatom.ids.strategies` map + `ids.default`) |
| **Repository swap-seam** | `6` контрактов репозиториев биндятся `bind()` (не `singleton`) — заменяемо на не-Eloquent store | `Contracts\Channels\ChannelRepository` и остальные пять |
| **Container tags** | Конвенция экосистемы (`findings/azguard-vaulter-conventions.md` п. 11б, эталон — `GRANT_SOURCES_TAG` azguard) | На `45e14d5` в `packages/core/src` НЕ встречается: `grep -rn "->tag(\|tagged(" packages/core/src --include=*.php` → `0`. Механизм объявлен конвенцией, но ни одна ось пакета им сегодня не пользуется — доступный, не занятый семейством |

## 4. Запрещённые формы связи

| # | Форма | Почему запрещена | Фактические примеры на 45e14d5 |
|---|---|---|---|
| F1 | Обращение к неопубликованному классу ядра (класс вне `Contracts/**`, вне фасада, вне реестра `EXT-*`) | Ломает L3 — feature-пакет становится зависимым от внутренней детали, которую ядро вправе менять без учёта SemVer | `7` из `14` обращений форума классифицированы «требует контракта» — раздел 5, строки 6–12 |
| F2 | Запись в таблицы чужого пакета | Ломает L4 — владелец таблицы теряет контроль над её инвариантами (кто и как пишет) | Не обнаружено (L4 — соблюдается); `3` упоминания имён таблиц ядра в forum/poll — все в комментариях, не в коде записи |
| F3 | Кросс-пакетный `FK`, добавленный МИГРАЦИЕЙ другого пакета (`ALTER TABLE` чужой таблицы) | Ломает КРИТ-4 (`root/core-boundary.md` §6) — «ноль ALTER'ов на таблицах ядра» перестаёт быть верным при установке пакета | Не обнаружено: `grep -rn "Schema::table('chatom_" packages/{forum,poll,voice} --include=*.php`, исключая собственные `*_forum_*`/`*_poll_*`-таблицы, → `0` |
| F4 | Наследование от классов ядра, не объявленных точками расширения (переопределение `protected`-методов вместо композиции через объявленный контракт) | Обходит L3 «через объявленную поверхность» скрытно — наследование от `@internal`-класса ломается любым рефакторингом ядра без предупреждения | Обращение №13 раздела 5: все `7` контроллеров форума наследуют `Chatom\Http\Controllers\Controller` и переопределяют `protected panel()` через трейт `ResolvesForumPanel` — классифицировано «дефект» (антипаттерн, конвенция 11 `root/philosophy.md`) |
| F5 | Чтение config чужого (не своего дерева зависимостей) пакета напрямую, минуя объявленный контракт/типизированную обёртку | Ломает предсказуемость конфигурации — пакет читает ключи, за форму которых не отвечает и о смене которых не узнает | Ни одного обращения feature↔feature (forum не читает `chatom.poll.*`/`chatom.voice.*` и наоборот); единственное сырое `config('chatom.ids.default', …)` — `ForumPanelProvider.php:54` — читает ПУБЛИЧНЫЙ корневой ключ общего ядра, от которого форум и так зависит (`require: axioma-studio/chatom`), а не «чужой» независимый пакет; форма 5 адресует горизонтальные обращения между feature-пакетами, не вертикальную зависимость от ядра |

## 5. Фактическое состояние на `45e14d5`: 14 обращений `forum` → ядро

Команда (дословно из спеки item'а, `research/06-model-stress-test.md` §5):

```
grep -rhoE '^use Chatom\\(Services|Repositories|Pipeline|Support|Presence|Content|Schema|Panels|Policies|Http)\\[^;]+;' packages/forum/src | sort -u | wc -l
```

Результат — `14`. Классификация: `станет контрактом` — адресат `P2.6`; `законная точка
расширения` — уже покрыта реестром `EXT-*`, адресат `P5.2` (arch-тест закрепляет порог);
`дефект` — адресат `P7`.

| Обращение | Пакет-источник | Класс ядра | Класс обращения | Адресат |
|---|---|---|---|---|
| use Chatom\Panels\ChatPanelProvider; | ForumPanelProvider | abstract panel-provider (`EXT-02`) | законная точка расширения | P5.2 |
| use Chatom\Panels\Panel; | ForumPanelProvider | fluent VO панели (`EXT-02`) | законная точка расширения | P5.2 |
| use Chatom\Policies\Panels\PanelPolicyResolver; | ForumTopicController | резолвер политик (`EXT-11`) | законная точка расширения | P5.2 |
| use Chatom\Schema\IdStrategyResolver; | 6 schema-классов форума | резолвер ID-стратегии (`EXT-06`) | законная точка расширения | P5.2 |
| use Chatom\Support\ChannelTypeRegistry; | ForumTopicAuthorization | реестр типов каналов (`EXT-03`) | законная точка расширения | P5.2 |
| use Chatom\Panels\PanelRegistry; | 5 репозиториев форума + миграция 100004 | реестр-singleton панелей (внутренний, публичен косвенно через `FAC-09`) | требует контракта | P2.6 |
| use Chatom\Content\ChatomDocument; | пайп лимитов, команда создания темы, инвентаризация (5 файлов) | доменный объект документа | требует контракта | P2.6 |
| use Chatom\Http\Resources\MessageResource; | ForumTopicController, ForumModerationController | wire-ресурс сообщения | требует контракта | P2.6 |
| use Chatom\Services\ChannelTypes\SenderAuthorization; | 5 сервисов авторизации форума | сервис-эвалюатор | требует контракта | P2.6 |
| use Chatom\Services\Extensions\MessageExtensionResolver; | ForumTopicController | сервис ядра без контракта | требует контракта | P2.6 |
| use Chatom\Services\Viewer\ViewerProjection; | ForumTopicController | сервис-вызыватель проекции | требует контракта | P2.6 |
| use Chatom\Support\Config; | ForumTopic | типизированная обёртка конфигурации | требует контракта | P2.6 |
| use Chatom\Http\Controllers\Controller; | все 7 контроллеров форума | базовый класс, наследование `protected panel()` | дефект | P7 |
| use Chatom\Http\Resources\Concerns\FormatsTimestamps; | 5 ресурсов форума | внутренний трейт `Concerns/` | дефект | P7 |

Итог: `5` законных / `7` требует контракта / `2` дефекта — совпадает с
`research/06-model-stress-test.md` §5 (замер не повторно подгонялся, воспроизведён той
же командой на том же дереве).

## 6. Composer-граф и метапакет (кратко — детали P3.1)

Направление, зафиксированное разделом 1, уже физически выражено в composer-графе:
`packages/forum/composer.json` требует `axioma-studio/chatom` (`require`), обратной
записи в `packages/core/composer.json` нет и быть не должно (L2). Метапакет
«батарейки включены» (`УСЛ-1`, `root/core-boundary.md` §5) обязан требовать ядро и три
пакета доставки/вложений/presence через `self.version` — сегодня это заблокировано
только именем (`axioma-studio/chatom` занято самим ядром), не правилом слоёв: правило
уже соблюдается, метапакет лишь материализует его в отдельном composer.json. Полная
раскладка, вендор, версионные констрейнты и split-workflow — P3.1.

## 7. Процедура исключения

Молчаливое нарушение любого инварианта `L1…L7` запрещено. Исключение оформляется ТОЛЬКО
тремя обязательными артефактами одновременно:

1. **ADR** — фиксирует, какой инвариант нарушается, зачем и какова цена альтернативы.
2. **D-запись** в `plan.md` § 5 Decision Log — ссылается на ADR; если исключение
   затрагивает границу ядра из D11, запись обязана нести `supersedes D11` (правило
   Execution Rules § 2).
3. **Запись в arch-тесте** — исключение выражается явным allowlist-элементом
   (не отключением всей проверки): тест продолжает ловить ЛЮБОЕ ДРУГОЕ нарушение того же
   инварианта, кроме поимённо разрешённого случая.

Отсутствие любого из трёх — не исключение, а нарушение правила слоёв.
