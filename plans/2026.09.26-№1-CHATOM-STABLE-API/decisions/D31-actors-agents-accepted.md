---
id: D31
date: 2026-09-26
status: accepted
item: P00.4
items: [P00.3, P00.4, P00.5, P03.3, P04.2, P04.4, P06.4, P07.3, P08.9, P10.1, P10.4, P13.3]
supersedes: []
superseded_by: null
---
# D31 — typed actors and agent (bot) participants (accepted)

**Actor:** owner (требование) + author-choice по мандату «самые правильные» (детали).
Цитата владельца (2026-09-26): «запиши в план еще проработать, чтобы из этого чата, можно было
делать чат-бота, т.е. когда реальный пользователь-участник общается с ботом из другой сущности
в базе, чтобы как минимум было спроектировано под такую гибкость».
**Evidence:** RAG:— `packages/core/src/Contracts/{Chatable,ChatAgent,AgentHandler,UserResolver}.php`,
`packages/core/src/Events/EventEnvelope.php:51`, `docs/advanced/extending.md` §agent seam,
`docs/reference/events-wire.md:143`, `ROADMAP.md` (chatom-botkit),
`plans/archive/2026.07.26-CHATOM-API-FREEZE/findings/00-memory-canon.md` (прежний D10);
RAG:✅ `artifacts/research-rag/pplx-16-bot-actors.md`, `ctx7-03-laravel-morph-map.md`.

## Контекст (проверено 2026-09-26)

Идея была: прежний план (API-FREEZE D10) — «бот = `Chatable` в своей таблице; `ChatAgent`/
`AgentHandler`/`AgentRegistry` в ядре; триггер на `MessageSent` (mention или direct-канал, только
сообщения людей, анти-цикл, очередь); ответ через `MessageService::send()`; мозги — в отдельном
мосту `chatom-botkit`». Реализовано только два контракта:
- `ChatAgent extends Chatable { handlerKey() }`, `AgentHandler::handle(SendMessageData, channelId): ?string`
  — нигде не используются; реестра, триггера и диспетчеризации нет.
- Идентичность актора нетипизирована: колонки только `actor_id` (без `*_type`),
  `UserResolver::resolveById(string|int)` — одно пространство id. Пользователь `users.id=1` и
  бот `bots.id=1` неразличимы → «бот из другой сущности в базе» сейчас невозможен корректно.
- `EventEnvelope` `origin` всегда `'human'` (default); `machine` есть только в JSON Schema, а
  docs утверждают, что он вычисляется, — drift.

## Решение

Актор — типизированная ссылка `ActorRef{type,id}` во всех поверхностях (схема `<role>_type`+`<role>_id`, API, wire, TS) с `ActorProvider` по типу; в core — Agent SPI (`Agent`, реестр `AgentHandler`, `TriggerPolicy`, after-commit через очередь, анти-цикл, ответ через операцию send); «мозги» ботов — вне core и вне 1.0; доказательство — echo-bot из отдельной таблицы `bots` (P08.9).

1. **Типизированный актор везде.** Идентичность участника — `ActorRef{type, id}`; `type` —
   зарегистрированный стабильный alias (как morph map, не FQCN): `user`, `bot`, … В схеме каждая
   ссылка на актора — пара `<role>_type` + `<role>_id` (sender, member, reactor, mentioned,
   pinned_by, reader, receipt actor, attachment uploader …); уникальность членства —
   `(channel, actor_type, actor_id)`. Wire: `{type, id}` в `data` и `chatomactor: "<type>:<id>"`;
   TS — `ActorRef`. Закладывается в baseline-схему 1.0 (после 1.0 это необратимая миграция).
2. **Разрешение актора по типу.** `UserResolver` заменяется реестром `ActorProvider` по `type`
   (resolveMany для батч-гидрации, аутентификация запроса → `ActorRef` разрешённого типа);
   неизвестный/незарегистрированный тип — ошибка компиляции конфигурации. Поддержка разных
   id strategy per type.
3. **Вид актора** `human|agent` — свойство зарегистрированного типа (или контракта `Agent`);
   `origin` события вычисляется сервером из вида отправителя, клиентом не передаётся.
4. **Agent SPI в core** (`#[Spi]`, модуль `Chatom\Agents`): контракт `Agent` (заменяет
   `ChatAgent`), реестр `AgentHandler` по ключу, `TriggerPolicy` (mention, direct-канал,
   канал типа X, явная команда), вызов **after-commit через очередь**, анти-цикл (по умолчанию
   агент не реагирует на `origin=agent`; лимит глубины цепочки; идемпотентность по id
   триггерного сообщения), ответ — только через ту же операцию send (pipeline, авторизация как
   член канала, receipts), typing/presence — через существующие контракты. Интерфейс
   обработчика асинхронный и допускает поэтапный ответ (черновик → правки/финализация
   через revision), чтобы LLM-стриминг был реализуем без смены SPI; сам стриминг в 1.0 не
   обязателен.
5. **«Мозги» вне chatom.** Core не зависит ни от LLM, ни от botkit; мосты (`chatom-botkit` и
   т.п.) — отдельные пакеты после 1.0. Доказательство в 1.0: пример/testkit-сценарий — таблицы
   `users` и `bots` с совпадающими id в одном канале, бот отвечает на mention, цикла нет.

## Почему

Тип актора в схеме/wire — необратим после публикации 1.0 (D16: сейчас бесплатно). Полусырые
публичные контракты (`ChatAgent`/`AgentHandler` без реестра) хуже их отсутствия. Отраслевая
практика (Slack `bot_id`, Sendbird bot entity, Matrix appservice — pplx-16) — хранить тип актора
и различать «сервис-обработчик» и «участника-отправителя»; Laravel morph map (ctx7-03) — готовый
механизм стабильных alias вместо FQCN.

## Consequences

P00.3 (glossary: actor, actor type, actor ref, agent/bot, origin, trigger), P00.4 (сверка),
P00.5 (секция «Акторы и агенты» в `root/architecture.md`, rename-map `ChatAgent`→`Agent`,
`UserResolver`→`ActorProvider`), P03.3 (переименования), P04.2/P04.4 (`ActorRef` в Application
API, Agent SPI в инвентаре), P06.4 (send от агента через pipeline, after-commit trigger),
P07.3 (`*_type`+`*_id` в baseline v1, уникальность членства), новый P08.9 (Agent SPI + пример
бота), P10.1 (`origin`, `chatomactor`), P10.4 (TS `ActorRef`), P13.3 (docs «Building a bot»). D23 `Chatable`→`Actor`
уточняется: `Actor` — контракт модели-актора, `ActorRef` — значение-ссылка.
