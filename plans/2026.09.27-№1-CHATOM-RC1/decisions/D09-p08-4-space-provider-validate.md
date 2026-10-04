---
id: D09
date: 2026-10-03
status: accepted
item: P08.4
items: [P08.4]
supersedes: []
superseded_by: null
---
# D09 — D-P08-X: `ChatSpaceProvider::validate()` проверяет набор скомпилированных пространств

**Actor:** executor claude-code/claude-sonnet-5-5/xhigh; правило «Барьер SPI → правка SPI в core в этом item + `D##` + тест барьера» (`phases/P08/P08.4.md` Implementation Rules).
**Evidence:** RAG:— `packages/forum/src/Internal/Services/ForumCompanionContext.php` (`assertSingleContext` читал реестр и модель `ForumTopic` из `booted`-hook), `packages/core/src/Configuration/Internal/Services/ConfigurationCompiler.php` (`compileSpaces`: провайдер видит только своё пространство), `packages/core/src/Spaces/ChatSpaceProvider.php` (хук `booted(Space)` нигде не вызывается), `research/P08-design.md` §4.4 п.3.

## Solution

В `ChatSpaceProvider` добавлен публичный хук `validate(array $spaces): void` (`#[Spi(IMPLEMENT)]`, по умолчанию no-op). `ConfigurationCompiler::compileSpaces`
вызывает его один раз у каждого провайдера, участвовавшего в компиляции, после того как все пространства созданы и заморожены (после `assertStorageIsolation`);
`$spaces` — все скомпилированные пространства по id. Провайдер отказывает набору исключением (`InvalidConfigurationException` или собственным).

`ForumSpaceProvider::validate()` вызывает `ForumCompanionContext::assertCompiled()` и тем самым превращает `FORUM_MULTIPLE_CONTEXTS` из boot-assert в ошибку компиляции;
тот же инвариант виден в `chatom:doctor` (слайс `forum.context`). Хук `booted(Space)` не тронут (он по-прежнему не вызывается и не входит в этот item).

## Why

Инвариант «одна вставка forum-таблицы на соединение» связывает **пары** пространств, а плагину (по P08-дизайну) доступны только `#[Spi]`/`#[Api]` типы: `SpaceProviders` и
`RuntimeDefinitions` — `Internal`. Варианты: (a) оставить boot-assert — нарушает рунбук §4.4 п.3 и читает контейнер до готовности определений; (b) allowlist internal-импортов —
запрещён правилом item; (c) новый метод-регистратор в `PluginRegistrar` — тянет за собой DTO набора пространств и второй путь регистрации. Хук на уже существующем
`#[Spi(IMPLEMENT)]`-классе — минимальное расширение с одной точкой вызова.

## Consequences

`packages/core/resources/contracts/php-api.json` (+`validate`), `docs/reference/public-api.md` (сгенерировано). Тест барьера: `tests/Integration/SpaceProviderValidationTest.php`
(провайдер получает все пространства один раз; отказ ломает компиляцию определений) и `ForumPluginTest` (`FORUM_MULTIPLE_CONTEXTS` при втором пространстве, занявшем таблицу).
P08.5 переводит остальные companions и может использовать хук без новых решений; P09 (security) читает его как точку для проверок набора пространств.
