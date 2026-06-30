---
title: Быстрый старт
description: Пятиминутный сквозной тур по chatom — сделать модель Chatable, создать канал, добавить участников, отправить сообщение, прочитать историю, поставить реакцию и закрепить — через PHP API и через REST.
---

# Быстрый старт

Это пятиминутный сквозной тур по chatom: вы делаете одну из своих моделей участником чата, создаёте канал, добавляете участника, отправляете сообщение, листаете историю, затем ставите реакцию и закрепляете сообщение. Всё ниже можно запустить, и оно использует настоящий API — фасад [`Chatom`](/ru/reference/rest-api) с его сервисами и DTO, а также эквивалентные вызовы [REST](/ru/reference/rest-api).

::: tip Перед началом
Эта страница предполагает, что пакет установлен и миграции выполнены. Если нет — сначала запустите `php artisan chatom:install`, см. [Установка](./installation). Панель по умолчанию использует стратегию идентификаторов `uuid7` и таблицы `chatom_*` — именно на это опирается каждый сниппет здесь.
:::

## 0. Сделать модель `Chatable`

chatom не владеет таблицей пользователей — любая модель, которая может участвовать в чате, реализует контракт [`Chatable`](/ru/concepts/members-and-grants). Это единственная связь между вашим слоем идентичности и доменом чата.

```php
use Chatom\Contracts\Chatable;
use Illuminate\Database\Eloquent\Model;

final class User extends Model implements Chatable
{
    public function getChatomId(): string|int
    {
        return $this->getKey();
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return $this->avatar_url;
    }
}
```

Это весь контракт — три метода. Дальше каждый вызов chatom, которому нужен актор, принимает объект `Chatable` (а не голый идентификатор), поэтому участники любой модели резолвятся единообразно.

::: tip Типы каналов
`create()` принимает строку `type` — ключ в реестре типов каналов. В примерах ниже используется `'group'`; используйте те типы, которые вы зарегистрировали, или встроенный тип `direct` через [`channels()->direct()`](#bonus-direct-1-1-channels). См. [Типы каналов и гранты](/ru/concepts/channels-and-messages#the-type-discriminator).
:::

## 1. Создать канал

Канал создаётся из команды [`CreateChannelData`](/ru/reference/rest-api#create-channel). Создатель занимает место `Owner`, любые переданные вами `memberIds` занимают места `Member`, всё в одной транзакции; `ChannelCreated` и по одному `MemberAdded` на каждого занявшего место участника срабатывают **после** коммита транзакции.

::: code-group

```php [PHP]
use Chatom\Facades\Chatom;
use Chatom\Data\Channels\CreateChannelData;

$alice = User::find(1);

$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'group',
    createdBy: $alice->getChatomId(),
    name: 'Launch team',
    memberIds: [],            // extra initial members, beyond the creator
    settings: [],             // overrides on top of the channel-type definition
    extraData: [],            // free-form JSON escape hatch
));

$channel->getKey(); // the channel id (a uuid7 on the default panel)
```

```bash [REST]
curl -X POST https://app.test/api/v1/chatom/channels \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{
    "type": "group",
    "name": "Launch team",
    "member_ids": []
  }'
```

```json [201 Created]
{
  "data": {
    "id": "0190f0c2-1a2b-7c3d-9e4f-aa11bb22cc33",
    "type": "group",
    "name": "Launch team",
    "frozen": false,
    "member_count": 1,
    "settings": null,
    "extra_data": null,
    "last_message_at": null,
    "archived_at": null,
    "created_at": "2026-06-30T07:00:00+00:00",
    "updated_at": "2026-06-30T07:00:00+00:00"
  }
}
```

:::

::: tip Кто является актором в REST?
Каждый REST-маршрут проходит сконфигурированный базовый middleware (`api` по умолчанию) плюс `chatom.user`, который резолвит действующий `Chatable` из вашего настроенного резолвера — по умолчанию это аутентифицированный пользователь guard — и возвращает `401`, когда не может его определить. Поле `created_by` канала — это всегда зарезолвленный актор, а не поле тела запроса, поэтому его нельзя подделать. Префикс маршрута по умолчанию — `api/v1/chatom` (`CHATOM_ROUTE_PREFIX`).
:::

## 2. Добавить участника

Добавление (или реактивация) участника — это один вызов; он срабатывает `MemberAdded` после записи строки. Роль по умолчанию — `Member`.

::: code-group

```php [PHP]
use Chatom\Enums\Members\MemberRole;

$bob = User::find(2);

$member = Chatom::channels()->addMember(
    channel: $channel,
    actor: $bob,
    role: MemberRole::Member,   // Owner | Moderator | Member | Guest
);
```

```bash [REST]
curl -X POST https://app.test/api/v1/chatom/channels/{channel}/members \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "user_id": "2", "role": "member" }'
```

:::

::: warning Авторизация
В REST `addMember` авторизуется политикой канала панели (грант `addMember`) — участник без гранта получает `403 action_not_allowed`. Сам PHP-вызов сервиса эту проверку политики **не** выполняет; это ответственность вызывающего кода (за вас это делает контроллер). См. [Участники и гранты](/ru/concepts/members-and-grants).
:::

## 3. Отправить сообщение

`send()` — это **единственный** способ, которым сообщение попадает в систему. Вы собираете команду [`SendMessageData`](/ru/reference/rest-api#send-message) и передаёте её сервису, который срабатывает отменяемым `MessageSending`, прогоняет команду через [пайплайн отправки](/ru/advanced/extending#custom-send-pipeline-pipes) (нормализация → разбор упоминаний → авторизация → валидация вложений → контент-фильтры → rate limit → **сохранение** → упоминания → broadcast → вебхуки → push), затем срабатывает `MessageSent`.

::: code-group

```php [PHP]
use Chatom\Data\Messages\SendMessageData;

$message = Chatom::messages()->send(new SendMessageData(
    channelId: (string) $channel->getKey(),
    sender: $alice,
    body: 'Hello team 👋',
));

$message->getKey();        // the new message id
$message->getAttribute('body'); // 'Hello team 👋'
```

```php [PHP — with options]
use Chatom\Data\Messages\SendMessageData;

$reply = Chatom::messages()->send(new SendMessageData(
    channelId: (string) $channel->getKey(),
    sender: $bob,
    body: 'Welcome aboard, @alice!',
    replyToId: (string) $message->getKey(), // quote/reply
    mentions: [$alice->getChatomId()],      // durable mention targets
    silent: false,                          // true = no unread bump / no push
    extraData: ['source' => 'web'],         // free-form JSON
));
```

```bash [REST]
curl -X POST https://app.test/api/v1/chatom/channels/{channel}/messages \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "body": "Hello team 👋" }'
```

```json [201 Created]
{
  "data": {
    "id": "0190f0c3-44d5-7a6b-8c9d-ee55ff6600aa",
    "channel_id": "0190f0c2-1a2b-7c3d-9e4f-aa11bb22cc33",
    "sender_id": "1",
    "type": "regular",
    "status": "sent",
    "body": "Hello team 👋",
    "silent": false,
    "reply_to_id": null,
    "parent_id": null,
    "reply_count": 0,
    "reaction_summary": null,
    "client_message_id": null,
    "extra_data": null,
    "edited_at": null,
    "created_at": "2026-06-30T07:01:00+00:00",
    "updated_at": "2026-06-30T07:01:00+00:00",
    "extra": null
  }
}
```

:::

::: tip DTO иммутабельна
`SendMessageData` — это `readonly`-команда, единственная форма входных данных для пайплайна. Пайпы, которые обогащают сообщение (например, разбор упоминаний, переписывающий тело), создают свежую копию через `->with(...)`, а не мутируют её. В REST `body` имеет правило `required_without:attachments`, поэтому сообщение только с вложениями допускается.
:::

Если слушатель ветирует `MessageSending` (возвращает `false`), `send()` выбрасывает `MessageRejectedException` (`422 message_rejected` в REST). Это единственное место, где можно отклонить отправку до её сохранения.

## 4. Прочитать историю (курсор)

История **пагинируется по курсору, сначала самые новые** (без offset-пагинации). `history()` возвращает Laravel `CursorPaginator`; передайте обратно его `nextCursor()`, чтобы листать более старые сообщения. Лимит ограничивается сверху сконфигурированным максимумом.

::: code-group

```php [PHP]
$page = Chatom::messages()->history(
    channel: $channel,
    cursor: null,   // null = first (newest) page
    limit: 50,      // clamped to pagination.max_limit (default 100)
);

foreach ($page as $message) {
    echo $message->getAttribute('body'), PHP_EOL;
}

// Next (older) page:
$next = $page->nextCursor()?->encode();

if ($next !== null) {
    $older = Chatom::messages()->history(channel: $channel, cursor: $next);
}
```

```bash [REST]
# first page
curl https://app.test/api/v1/chatom/channels/{channel}/messages \
  -H 'Authorization: Bearer <token>'

# next (older) page — pass the cursor from the previous response's meta
curl 'https://app.test/api/v1/chatom/channels/{channel}/messages?cursor=eyJpZCI6...' \
  -H 'Authorization: Bearer <token>'
```

```json [200 OK]
{
  "data": [
    { "id": "0190f0c3-44d5-...", "body": "Hello team 👋", "...": "..." }
  ],
  "links": { "first": null, "last": null, "prev": null, "next": "...?cursor=eyJpZCI6..." },
  "meta": { "path": "https://app.test/api/v1/chatom/channels/{channel}/messages" }
}
```

:::

::: tip Отметить как прочитанное
Чтение истории не двигает курсор непрочитанного. Продвигайте указатель прочтения читателя явно через `Chatom::readReceipts()->markRead(channel: $channel, reader: $alice)` (по умолчанию до последнего сообщения канала). Состояние непрочитанного — это единственный курсор на участника, а не строка на каждое сообщение, поэтому `unreadCount($channel, $actor)` и `totalUnread($actor)` дёшевы. См. [Отметки о прочтении](/ru/features/presence#read-receipts-a-cursor-not-a-fan-out).
:::

## 5. Реакция и закрепление

### Реакция

Реакции идемпотентны по `message + user + emoji`. Добавление обновляет денормализованный `reaction_summary` сообщения (поэтому чтения никогда не агрегируют) и срабатывает `ReactionAdded` **только** тогда, когда строка действительно создаётся — повторное добавление того же эмодзи является тихим no-op.

::: code-group

```php [PHP]
$reaction = Chatom::reactions()->add(
    message: $message,
    actor: $bob,
    emoji: '👍',
);

// emoji => { count, me } for the viewer
$summary = Chatom::reactions()->summary(message: $message, for: $bob);
// e.g. ['👍' => ['count' => 1, 'me' => true]]

// idempotent remove (fires ReactionRemoved only if a row was deleted)
Chatom::reactions()->remove(message: $message, actor: $bob, emoji: '👍');
```

```bash [REST]
# add
curl -X POST https://app.test/api/v1/chatom/messages/{message}/reactions \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "emoji": "👍" }'

# remove
curl -X DELETE https://app.test/api/v1/chatom/messages/{message}/reactions \
  -H 'Authorization: Bearer <token>' \
  -H 'Content-Type: application/json' \
  -d '{ "emoji": "👍" }'
```

```json [201 Created]
{
  "data": {
    "id": "0190f0c4-77e8-7b9c-...",
    "message_id": "0190f0c3-44d5-...",
    "user_id": "2",
    "emoji": "👍",
    "created_at": "2026-06-30T07:02:00+00:00"
  }
}
```

:::

::: warning Авторизация реакций
`add()` проверяет одновременно флаг `reactions` типа канала и грант роли `AddReaction`. Не-участник или участник без гранта выбрасывает `ReactionNotAllowedException` (`403 reaction_not_allowed`).
:::

### Закрепление

Закрепление идемпотентно по `channel + message` и требует, чтобы актор был участником с грантом `ChannelAction::PinMessage`. `MessagePinned` срабатывает только на реальном переходе.

::: code-group

```php [PHP]
$pin = Chatom::pins()->pin(message: $message, actor: $alice);

// cursor-paginated pins, newest first, each with its message eager-loaded
$pins = Chatom::pins()->pinsFor(channel: $channel);

// idempotent unpin
Chatom::pins()->unpin(message: $message, actor: $alice);
```

```bash [REST]
# pin
curl -X POST https://app.test/api/v1/chatom/messages/{message}/pin \
  -H 'Authorization: Bearer <token>'

# list a channel's pins
curl https://app.test/api/v1/chatom/channels/{channel}/pins \
  -H 'Authorization: Bearer <token>'

# unpin
curl -X DELETE https://app.test/api/v1/chatom/messages/{message}/pin \
  -H 'Authorization: Bearer <token>'
```

:::

::: warning Авторизация закрепления
Не-участник выбрасывает `NotAMemberException` (`403 not_a_member`); участник без гранта `PinMessage` выбрасывает `ActionNotAllowedException` (`403 action_not_allowed`).
:::

## Бонус: прямые (1:1) каналы {#bonus-direct-1-1-channels}

Для разговора один-на-один полностью пропустите `create()`. `direct()` — это детерминированный, идемпотентный get-or-create: идентификатор канала — это стабильный `UUIDv5`-хэш отсортированной пары участников, поэтому конкурентные или повторные вызовы сходятся ровно к одному замороженному каналу.

```php
$dm = Chatom::channels()->direct($alice, $bob);
// calling it again with the same pair returns the same channel — no duplicate
```

::: warning Только uuid
Детерминированные direct-идентификаторы требуют стратегии идентификаторов uuid. Панель по умолчанию — `uuid7`, поэтому это работает из коробки. На панели с ключами `bigint` или `ulid` `direct()` выбрасывает `DirectChannelsUnsupportedException` (`422 direct_channels_unsupported`).
:::

## Собираем всё вместе

```php
use Chatom\Facades\Chatom;
use Chatom\Data\Channels\CreateChannelData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;

$alice = User::find(1);
$bob   = User::find(2);

// 1. create
$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'group',
    createdBy: $alice->getChatomId(),
    name: 'Launch team',
));

// 2. add a member
Chatom::channels()->addMember(channel: $channel, actor: $bob, role: MemberRole::Member);

// 3. send
$message = Chatom::messages()->send(new SendMessageData(
    channelId: (string) $channel->getKey(),
    sender: $alice,
    body: 'Hello team 👋',
));

// 4. read history (newest first)
$history = Chatom::messages()->history(channel: $channel);

// 5. react + pin
Chatom::reactions()->add(message: $message, actor: $bob, emoji: '👍');
Chatom::pins()->pin(message: $message, actor: $alice);

// mark Bob caught up
Chatom::readReceipts()->markRead(channel: $channel, reader: $bob);
```

## Что дальше

- [Конфигурация](./configuration) — стратегия идентификаторов, драйверы, таблицы, фиче-флаги.
- [Панели](/ru/concepts/panels) — встроить несколько изолированных чатов в одно приложение.
- [Пайплайн отправки](/ru/advanced/extending#custom-send-pipeline-pipes) — одиннадцать стадий, через которые проходит каждое сообщение, и как их расширять.
- [Справочник REST API](/ru/reference/rest-api) — каждый эндпоинт, форма запроса и маппинг доменное-исключение → HTTP-статус.
- [Realtime-вещание](/ru/realtime/broadcasting) — after-commit, panel-aware fan-out поверх сменного драйвера.

::: tip Ответы с ошибками
Каждое доменное исключение маппится в стабильную JSON-ошибку: `{ "error": "<error_code>", "message": "<human-readable>" }` с соответствующим HTTP-статусом (404 `channel_not_found`, 403 `not_a_member`, 422 `message_rejected`, 429 `rate_limit_exceeded`, …). См. [Справочник REST API](/ru/reference/rest-api#error-contract).
:::
