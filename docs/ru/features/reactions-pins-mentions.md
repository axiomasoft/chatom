---
title: Реакции, закрепления и упоминания
description: Эмодзи-реакции с денормализованной сводкой, закрепление сообщений и инбокс @-упоминаний — REST и использование сервисов, основанные на доменном ядре chatom.
---

# Реакции, закрепления и упоминания

Три небольшие фичи уровня сообщения, объединённые одной дисциплиной: **событие — это переход состояния, а не запрос.** Реакции добавляют эмодзи с денормализованной сводкой по каждому сообщению; закрепления выводят на первый план важные сообщения в рамках канала; упоминания разбираются из тела сообщения и сохраняются как долговечные строки инбокса внутри той же транзакции отправки. Каждая операция идемпотентна, а соответствующее доменное событие срабатывает только тогда, когда нижележащее состояние действительно изменилось.

[[toc]]

## Правило «событие = переход состояния»

Это контракт, связывающий три фичи воедино, поэтому стоит сформулировать его один раз в самом начале.

Каждая запись **идемпотентна** по естественному уникальному ключу, а доменное событие диспетчеризуется **только тогда, когда строка действительно была создана или удалена** — никогда на холостом повторе. Повторное добавление реакции, которая у вас уже есть, повторное закрепление закреплённого сообщения или открепление того, что никогда не было закреплено, — всё это **выполняется успешно**, но **не** перезапускает `ReactionAdded` / `MessagePinned` / `MessageUnpinned`. Поэтому подписчики (broadcast, вебхуки, push) видят одно событие на одно реальное изменение, а не одно на запрос.

::: tip Почему это важно
Клиенты могут безопасно повторять запросы, дважды тапать без последствий, а ваш realtime/webhook fan-out никогда не затопляет нижестоящих потребителей ложными дубликатами. Решение живёт в одном месте: сервис проверяет `wasRecentlyCreated` (флаг Eloquent `firstOrCreate`) при создании и результат `bool` «строки удалены» при удалении, прежде чем диспетчеризовать событие.
:::

```php
// ReactionService::add — event fires only on a real transition
$reaction = DB::transaction(/* repository firstOrCreate + refresh summary */);

if ($reaction->wasRecentlyCreated) {
    $this->events->dispatch(new ReactionAdded(message: $message, reaction: $reaction));
}

return $reaction;
```

## Где они находятся

| Фича      | Сервис                                    | Аксессор фасада        | Контроллер          |
| --------- | ----------------------------------------- | ---------------------- | ------------------- |
| Реакции   | `Chatom\Services\Reactions\ReactionService` | `Chatom::reactions()`  | `ReactionController` |
| Закрепления | `Chatom\Services\Pins\PinService`           | `Chatom::pins()`       | `PinController`      |
| Упоминания | `Chatom\Services\Mentions\MentionService`   | (через DI контроллера)    | `MentionController`  |

Все три сервиса учитывают панели: панель, на которой живёт сообщение или канал, читается из его дискриминатора `panel` (`null` для панели по умолчанию), поэтому автоматически используется правильная карта таблиц/моделей. Мультимодульную модель смотрите в разделе [Панели](/ru/concepts/panels).

Все REST-маршруты ниже находятся под настроенным префиксом (`api/v1/chatom` по умолчанию, `CHATOM_ROUTE_PREFIX`) и проходят базовый middleware плюс `chatom.user`, который резолвит действующий `Chatable` и возвращает **401**, если ни один не может быть разрешён. Смотрите [Справочник REST API](/ru/reference/rest-api).

---

## Реакции

Эмодзи-реакция — это одна строка с ключом `(message_id, user_id, emoji)`. Добавление или удаление реакции пересчитывает **денормализованную `reaction_summary`** (`emoji => count`) на самом сообщении, поэтому чтения никогда не агрегируют строки.

### Авторизация — грант `add_reaction`

Авторизация реакций **не** переписывается заново в сервисе или контроллере. Она делегируется `SenderAuthorization::canReact`, который проверяет **оба** условия:

1. фича-флаг `reactions` типа канала, и
2. грант роли `ChannelAction::AddReaction`.

Не-участник или участник без гранта получает `ReactionNotAllowedException` (**403** `reaction_not_allowed`). Смотрите [Участники, роли и гранты](/ru/concepts/members-and-grants).

### Использование сервиса

::: code-group

```php [Добавить реакцию]
use Chatom\Chatom;

// Idempotent on (message, user, emoji). Fires ReactionAdded ONLY on create.
$reaction = Chatom::reactions()->add(
    message: $message,
    actor: $user,        // any Chatable
    emoji: '👍',
);

// Re-running the same call returns the existing row, no second ReactionAdded.
```

```php [Удалить реакцию]
// Idempotent: removing an absent reaction is a no-op (no ReactionRemoved fired).
Chatom::reactions()->remove(
    message: $message,
    actor: $user,
    emoji: '👍',
);
```

```php [Сводка]
use Illuminate\Support\Collection;

// emoji => ['count' => int, 'me' => bool]
// Pass $for to annotate which emojis the given actor reacted with.
$summary = Chatom::reactions()->summary(message: $message, for: $user);

// Collection {
//   '👍' => ['count' => 3, 'me' => true],
//   '🎉' => ['count' => 1, 'me' => false],
// }
```

:::

### Service API

| Метод | Сигнатура | Примечания |
| ------ | --------- | ----- |
| `add` | `add(Message $message, Chatable $actor, string $emoji): Reaction` | Идемпотентен; обновляет `reaction_summary`; запускает `ReactionAdded` только при создании. Бросает `ReactionNotAllowedException`. |
| `remove` | `remove(Message $message, Chatable $actor, string $emoji): void` | Идемпотентен; обновляет `reaction_summary`; запускает `ReactionRemoved` только при реальном удалении. |
| `summary` | `summary(Message $message, ?Chatable $for = null): Collection<string, array{count:int, me:bool}>` | Читает денормализованные счётчики; `$for` добавляет флаг `me` для конкретного актора. |

::: warning Читайте сводку из сообщения, а не агрегируя
Сводка денормализована в `message.reaction_summary` (`emoji => count` или `null`, когда пусто) и обновляется внутри той же транзакции, что и каждое добавление/удаление. Чтения списков/лент должны отдавать эту колонку напрямую; вызывайте `summary()` только тогда, когда вам также нужен флаг `me` для конкретного актора.
:::

### REST

| Метод | Путь | Имя маршрута | Тело |
| ------ | ---- | ---------- | ---- |
| `POST` | `messages/{message}/reactions` | `chatom.reactions.store` | `{ "emoji": "👍" }` |
| `DELETE` | `messages/{message}/reactions` | `chatom.reactions.destroy` | `{ "emoji": "👍" }` |

Единственное валидируемое поле тела — `emoji` (`required|string|max:64`); актор берётся из `chatom.user`, сообщение — из маршрута.

::: code-group

```http [Добавление — запрос]
POST /api/v1/chatom/messages/01J.../reactions
Content-Type: application/json

{ "emoji": "👍" }
```

```json [Добавление — 201 Created]
{
  "data": {
    "id": "01J...",
    "message_id": "01J...",
    "user_id": "42",
    "emoji": "👍",
    "created_at": "2026-06-30T09:15:00+00:00"
  }
}
```

```http [Удаление — 204 No Content]
DELETE /api/v1/chatom/messages/01J.../reactions
Content-Type: application/json

{ "emoji": "👍" }
```

:::

Отсутствующее сообщение даёт **404** `message_not_found`; запрещённая реакция даёт **403** `reaction_not_allowed`. Обратите внимание, что `POST` возвращает **201** даже когда реакция уже существовала (идемпотентность) — в ответе передаётся существующая строка.

### События

| Событие | Когда | Несёт |
| ----- | ---- | ------- |
| `ReactionAdded` | только при реальном создании | `Message $message`, `Reaction $reaction` |
| `ReactionRemoved` | только при реальном удалении | `Message $message`, `string $userId`, `string $emoji` |

---

## Закрепления

Закрепление помечает сообщение как важное в рамках его канала. Закрепление идемпотентно по уникальному ключу `(channel_id, message_id)`; факт закрепления/открепления диспетчеризуется только **после** того, как запись закоммичена, и только при реальном переходе состояния.

### Авторизация — грант `pin_message`

Как и у реакций, авторизация закрепления живёт в `SenderAuthorization`, здесь через `allows(..., ChannelAction::PinMessage, ...)`. Два разных провала, оба **403**, но с разными кодами ошибок:

- актор **не является участником** → `NotAMemberException` (`not_a_member`);
- у участника **нет гранта** → `ActionNotAllowedException` (`action_not_allowed`).

Просмотр списка закреплений — более лёгкая проверка: контроллер требует лишь, чтобы актор мог **просматривать** канал (политика панели `view`), а не обладать грантом на закрепление.

### Использование сервиса

::: code-group

```php [Закрепить]
use Chatom\Chatom;

// Idempotent on (channel, message). Fires MessagePinned ONLY on create.
$pin = Chatom::pins()->pin(message: $message, actor: $user);
```

```php [Открепить]
// Idempotent: unpinning a non-pinned message is a no-op (no MessageUnpinned).
Chatom::pins()->unpin(message: $message, actor: $user);
```

```php [Список закреплений (новые сверху)]
use Illuminate\Contracts\Pagination\CursorPaginator;

// Cursor-paginated, newest pin first, each Pin's message eager-loaded.
$pins = Chatom::pins()->pinsFor(
    channel: $channel,
    cursor: $cursor,   // ?string
    limit: 50,         // ?int — defaults to the configured page size
);
```

:::

### Service API

| Метод | Сигнатура | Примечания |
| ------ | --------- | ----- |
| `pin` | `pin(Message $message, Chatable $actor): Pin` | Идемпотентен; запускает `MessagePinned` только при создании. Бросает `NotAMemberException` / `ActionNotAllowedException`. |
| `unpin` | `unpin(Message $message, Chatable $actor): void` | Идемпотентен; запускает `MessageUnpinned` только при реальном удалении. Та же авторизация. |
| `pinsFor` | `pinsFor(Channel $channel, ?string $cursor = null, ?int $limit = null): CursorPaginator<Pin>` | Новые сверху, сообщение eager-loaded. Авторизация на просмотр — предусловие вызывающей стороны. |

### REST

| Метод | Путь | Имя маршрута | Примечания |
| ------ | ---- | ---------- | ----- |
| `POST` | `messages/{message}/pin` | `chatom.pins.store` | Без тела. **201** с закреплением. |
| `DELETE` | `messages/{message}/pin` | `chatom.pins.destroy` | Без тела. **204**. |
| `GET` | `channels/{channel}/pins` | `chatom.channels.pins` | Курсорная пагинация; требует `view` для канала. |

::: code-group

```http [Закрепление — 201 Created]
POST /api/v1/chatom/messages/01J.../pin
```

```json [Закрепление — тело]
{
  "data": {
    "id": "01J...",
    "channel_id": "01J...",
    "message_id": "01J...",
    "pinned_by": "42",
    "pinned_at": "2026-06-30T09:20:00+00:00"
  }
}
```

```http [Список — запрос]
GET /api/v1/chatom/channels/01J.../pins?limit=20&cursor=...
```

```json [Список — форма элемента]
{
  "data": [
    {
      "id": "01J...",
      "channel_id": "01J...",
      "message_id": "01J...",
      "message": { "id": "01J...", "body": "Ship it 🚀", "...": "..." },
      "pinned_by": "42",
      "pinned_at": "2026-06-30T09:20:00+00:00"
    }
  ],
  "links": { "...": "cursor links" }
}
```

:::

::: tip Вложенное сообщение только при загрузке
`PinResource` встраивает закреплённое `message` **только когда оно было eager-loaded** — чтение списка (`GET .../pins`) его загружает, тогда как голый ответ на запись `POST .../pin` его опускает, чтобы оставаться дешёвым.
:::

Запрещённое закрепление возвращает **403**; коды различают два случая (`not_a_member` против `action_not_allowed`).

### События

| Событие | Когда | Несёт |
| ----- | ---- | ------- |
| `MessagePinned` | только при реальном создании | `Channel $channel`, `Message $message`, `Pin $pin` |
| `MessageUnpinned` | только при реальном удалении | `Channel $channel`, `Message $message`, `string $userId` |

---

## Упоминания

Упоминания **не** являются отдельным вызовом API. Они разбираются из тела сообщения во время конвейера отправки и **сохраняются как строки `Mention` внутри той же транзакции отправки**, поэтому коммитятся атомарно вместе со своим сообщением. Затем каждый упомянутый актор читает их из своего персонального инбокса.

### Поток: разбор → сохранение (в транзакции) → инбокс

```
SendMessageData ─▶ … ─▶ ParseMentions (pipe 2) ──┐  fills $data->mentions
                                                  │  from @-tokens + caller-supplied ids
                                                  ▼
                  PersistMessage (boundary) ─▶ PersistMentions (pipe 7b)
                                                  │  writes Mention rows
                                                  │  SYNCHRONOUSLY, same transaction
                                                  ▼
                        ── side-effect pipes (broadcast, webhooks, push) ──
```

Полный [конвейер отправки](/ru/reference/rest-api) смотрите в разделе [Каналы и сообщения](/ru/concepts/channels-and-messages).

#### 1. `ParseMentions` — извлечение `@`-токенов (pipe 2, до сохранения)

`ParseMentions` прогоняет regex по телу и сливает совпавшие токены с любыми упоминаниями, которые вызывающая сторона уже передала в `SendMessageData::$mentions`, убирая дубликаты:

```php
// Matches @handle / @user_id tokens (letter/underscore/digit start, then
// word chars, dots or hyphens). Excludes a leading word char or '@'.
private const MENTION_PATTERN = '/(?<![\w@])@([a-zA-Z0-9_][\w.\-]*)/';

$mentions = array_values(array_unique([...$data->mentions, ...$parsed]));

return $next($data->with(mentions: $mentions));
```

::: warning Headless-упоминания — токен ЕСТЬ идентификатор
chatom не зависит от identity (identity-headless): разобранный токен **является** идентификатором упомянутой цели, **без** обращения к директории. Записываемые упоминания — это в точности `$data->mentions`. Если ваши `@handle` не равны идентификаторам chatom, разрешите их в идентификаторы в кастомном pipe (или передайте разрешённые идентификаторы напрямую в `SendMessageData::$mentions`) до того, как отработает `PersistMentions`.
:::

#### 2. `PersistMentions` — запись долговечных строк (pipe 7b, после границы сохранения)

`PersistMentions` отрабатывает **после** `PersistMessage`, но **до** конвейеров побочных эффектов — то есть всё ещё **внутри** транзакции отправки. Он пишет по одной строке на упомянутого пользователя через `MentionRepository::storeForMessage`, который **идемпотентен по `unique(message_id, user_id)`**:

```php
if ($this->context->hasMessage() && $data->mentions !== []) {
    $this->mentions->storeForMessage(
        messageId: (string) $this->context->message()->getKey(),
        userIds: $data->mentions,
        panel: $data->panel,
    );
}
```

::: tip Идемпотентная повторная отправка
При идемпотентной повторной отправке (тот же `clientMessageId`, когда `PersistMessage` вернул **существующее** сообщение) `storeForMessage` перезаписывает те же строки без дублирования — уникальный ключ поглощает повтор. Поэтому строки упоминаний никогда не расходятся со своим сообщением и никогда не задваиваются.
:::

### Чтение инбокса

Каждый актор читает **свои собственные** упоминания, новые сверху. Ограничение по `user_id = актор` **и есть** авторизация — отдельного гранта нет, потому что инбокс — это собственные данные актора. `MentionService` — тонкий делегатор только для чтения поверх `MentionRepository` (без сохранения, без `Request`).

```php
use Chatom\Services\Mentions\MentionService;
use Illuminate\Contracts\Pagination\CursorPaginator;

$inbox = app(MentionService::class)->forActor(
    actor: $user,
    cursor: $cursor,   // ?string
    limit: 50,         // ?int — clamped to the configured max by the repository
    panel: null,       // ?string
);
// CursorPaginator<Mention>, each with its message eager-loaded.
```

| Метод | Сигнатура | Примечания |
| ------ | --------- | ----- |
| `forActor` | `forActor(Chatable $actor, ?string $cursor = null, ?int $limit = null, ?string $panel = null): CursorPaginator<Mention>` | Новые сверху; ограничено актором; сообщение eager-loaded; лимит зажимается репозиторием. |

### REST

| Метод | Путь | Имя маршрута | Примечания |
| ------ | ---- | ---------- | ----- |
| `GET` | `mentions` | `chatom.mentions.index` | Собственный инбокс действующего Chatable, курсорная пагинация. |

Инбокс неявно ограничен тем, кого разрешил `chatom.user` — авторизовывать больше нечего.

::: code-group

```http [Запрос]
GET /api/v1/chatom/mentions?limit=20&cursor=...
```

```json [Ответ — форма элемента]
{
  "data": [
    {
      "id": "01J...",
      "message_id": "01J...",
      "message": { "id": "01J...", "body": "ping @42 take a look", "...": "..." },
      "created_at": "2026-06-30T09:25:00+00:00"
    }
  ],
  "links": { "...": "cursor links" }
}
```

:::

`MentionResource` отдаёт только `id`, `message_id`, eager-loaded `message` и `created_at` — внутренние колонки не утекают.

::: tip Нет отдельного эндпоинта «создать упоминание»
Упоминания — это побочный эффект отправки сообщения. Чтобы упомянуть кого-то, включите `@id` в тело сообщения (или передайте идентификаторы в `SendMessageData::$mentions`); эндпоинта `POST /mentions` нет.
:::

---

## С первого взгляда

| | Реакции | Закрепления | Упоминания |
| --- | --- | --- | --- |
| **Грант** | `add_reaction` (флаг + грант) | `pin_message` | нет (свой инбокс) |
| **Ключ идемпотентности** | `(message, user, emoji)` | `(channel, message)` | `(message_id, user_id)` |
| **Как создаётся** | `add()` / `POST .../reactions` | `pin()` / `POST .../pin` | разбирается в конвейере отправки |
| **Событие при создании** | `ReactionAdded` | `MessagePinned` | — (нет события на упоминание) |
| **Событие при удалении** | `ReactionRemoved` | `MessageUnpinned` | — |
| **Денормализованное чтение** | `message.reaction_summary` | `GET .../pins` | `GET /mentions` |

## Смотрите также

- [Участники, роли и гранты](/ru/concepts/members-and-grants) — откуда берутся `add_reaction` и `pin_message`.
- [Каналы и сообщения](/ru/concepts/channels-and-messages) — конвейер отправки, который разбирает и сохраняет упоминания.
- [Справочник REST API](/ru/reference/rest-api) — полный список маршрутов, коды ошибок и middleware `chatom.user`.
- [События и консольные команды](/ru/reference/events-and-commands) — каждое доменное событие и его payload.
