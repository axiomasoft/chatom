---
id: D07
date: 2026-10-02
status: accepted
item: P08.2
items: [P08.2, P08.3, P08.6]
supersedes: []
superseded_by: null
---
# D07 — P08.2: отклонения от §Ex-7 (D-P08-X7…X11)

**Actor:** executor claude-code/claude-sonnet-5-5/xhigh (`task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.2`), по правилу item-контракта
«отклонение сигнатуры — только через новый `decisions/D##-*.md` с пометкой `D-P08-X`».
**Evidence:** RAG:— `tests/Arch/CoreCompanionResidueTest.php` + `tests/Arch/core-companion-residue.json` (гейт ловит `/attachment|webhook/i` в строках
`packages/core/src/**` и запрещает рост инвентаря: «residue inventory growth»); `packages/core/src/Schema/Contracts/SchemaComponent.php` (`id()` —
метод экземпляра) и `packages/forum/src/Internal/Schema/ForumSchemaComponent.php` (конструктор с обязательным аргументом);
`tests/Arch/Support/ApiSurface.php::leak()` (R5: `#[Spi]/#[Api]`-тип не называет `\Internal\`-тип в конструкторе);
`artifacts/P08-design/examples.md` §Ex-7, `phases/P08/P08.3.md`, `phases/P08/P08.4.md`.

## Solution

1. **D-P08-X7 — `NodeStorage::External` вместо `NodeStorage::Attachment`.** Гейт residue запрещает любое новое упоминание «attachment» в core
   (инвентарь только сокращается), а `case Attachment = 'attachment'` — именно такая строка; записи для нового файла гейт не принимает.
   Нейтральный `External` (данные хранятся вне узла, например медиа сообщения; ни строки, ни join) сохраняет смысл. Значения enum:
   `inline`, `child_state`, `external`. P08.3 (`chatom.image`, `chatom.voice-message`) использует `NodeStorage::External`; значения
   `storage` в legacy-массивах companions теперь — значения `NodeStorage` (`child_state`, `external`).
2. **D-P08-X8 — `schemaComponent` — id компонента, проверка «тем же плагином» после сборки компонентов.** Контракт §Ex-7 называет id
   (`storage(ChildState, PollExtension::class, 'poll')` в P08.4). Компилятор графа чистый и не может получить id (метод экземпляра; у forum — обязательный
   аргумент конструктора), поэтому `PluginGraphCompiler` проверяет форму id (`NODE_CHILD_STATE`), а принадлежность id компонентам того же плагина
   проверяет `PluginGraphCompiler::assertNodeSchemas()` в `DefinitionsLoader::prepare()` после сборки компонентов (граф хранит `nodeOwners`,
   `schemaOwners`). Узел legacy-псевдоплагина от правила освобождён (мост исчезает в P08.5).
3. **D-P08-X9 — мост и публичная поверхность.** `NodeDefinition::fromLegacyArray()` не добавляется в SPI-класс: перевод массива —
   `Documents\Internal\LegacyNodeDefinition::fromArray()`; класс payload legacy-узла хранится в графе (`nodePayloads`), а не в `NodeDefinition`;
   `NodeRegistry::decode()` берёт codec либо legacy-payload. `ViewerProjection` (`#[Spi(CALL)]`) больше не принимает `NodeRegistry` в конструкторе
   (R5), а получает его из контейнера. Формат кэша определений — 5 (граф получил поля; старый кэш с тем же ключом графа дал бы пустой реестр узлов).
4. **D-P08-X10 — read-контракт `nodes[]`.** `ResolvedExtension` получает `status` (`ok|unknown`) и `reason` (`unregistered|future_version|
   invalid_version|upgrade_failed|null`): поля добавлены в REST (golden `chatom.messages.index.success`, `json-schema/extension.json`),
   в TS-тип `MessageExtension` — необязательными (старый сервер их не шлёт). Использование `status:'unknown'` клиентами — P10.5.

5. **D-P08-X11 — `ChildState` остаётся на версии 1 без upgraders.** Цепочка upgraders переписывает `data` узла, но не строки child-таблицы
   (reviewer P08.2: смесь ключей v1/v2 в чтении, устаревший `data` строки при новой `version`). Пока нет апгрейда строк (кандидат — P10+),
   компилятор отвергает `ChildState` с `version > 1` или upgraders (`NODE_CHILD_STATE`); действие над узлом, который реестр показывает
   как `unknown` (`future_version`, `invalid_version`, `upgrade_failed`, `unregistered`), отклоняется (`extension_not_interactive`).

## Why

Residue-гейт и R5 — нормативные инварианты PLAN2/PLAN3 (граница core ↔ companions, SemVer-поверхность); их обход через allowlist запрещён
(`research/P08-design.md` §4.10). Поведенческий acceptance §Ex-7 (таблица версий/unknown, upgraders, eager-команда) не меняется.

## Consequences

`phases/P08/P08.3.md`: заменить `NodeStorage::Attachment` на `NodeStorage::External` в `ImageNode`/`VoiceMessageNode`; `phases/P08/P08.4.md`:
`NodeDefinition::storage(NodeStorage::ChildState, PollExtension::class, 'poll')` проходит как есть (id компонента `PollSchemaComponent::id()`);
`phases/P08/P08.6.md`: фронтенд-тип `ExtensionRegistry` (карта рендереров, TS) заменяется `registerNodeRenderer` и не относится к PHP-классу этого имени;
`php-api.json`, `docs/advanced/plugins.md` §Nodes.
