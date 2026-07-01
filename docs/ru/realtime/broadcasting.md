---
title: Realtime-вещание
---

# Realtime-вещание

chatom держит каждого подключённого клиента в синхронизированном состоянии, рассылая каждый доменный факт через заменяемый [`BroadcastDriver`](/ru/reference/drivers). Создание сообщения проходит через send-пайплайн, любая другая мутация — через подписчик `BroadcastDomainEvents`; оба срабатывают **после коммита транзакции в базу данных** и **резолвят драйвер для конкретной [панели](/ru/concepts/panels)**.

[[toc]]

## Как это работает

chatom никогда не владеет socket-слоем. Он только *публикует* небольшие JSON-полезные нагрузки в логические имена каналов; broadcasting-стек приложения (Reverb, Pusher, Ably, soketi, Redis-подписчик) доставляет их в браузер. Есть два независимых производителя:

1. **`message.created`** — эмитируется пайпом `BroadcastMessage`, стадия 9 [пайплайна отправки сообщений](/ru/advanced/extending#custom-send-pipeline-pipes). Он выполняется после того, как сообщение сохранено, на стороне побочных эффектов от границы пайплайна.
2. **Любая другая мутация** — `message.updated`, `message.deleted`, `reaction.added`, `reaction.removed`, `extension.updated`, `member.added`, `member.removed`, `message.read` (плюс [привязанные к зрителю](#viewer-scoped-events) `viewer.read` / `viewer.extension_state`) — эмитируется подписчиком `Chatom\Broadcasting\BroadcastDomainEvents`, который слушает доменные события, уже диспатчируемые сервисами после коммита их работы со строками БД.

Оба производителя дают три гарантии:

- **После коммита.** Вызов транспорта обёрнут в `DB::afterCommit(...)`. Внутри транзакции он откладывается до коммита; вне транзакции выполняется немедленно. Таким образом, мутация, которую обрамляющая транзакция позднее откатит, никогда не будет разослана.
- **С учётом панели.** Драйвер резолвится из дискриминатора `panel` исходной модели (`panel-override ?? настроенный драйвер`), поэтому разные панели могут вещать через разные транспорты.
- **Best-effort.** С драйвером `null` (по умолчанию) каждый вызов молча проглатывается — домен работает без какого-либо WebSocket-шлюза, что как раз и используют тесты и CI.

::: tip Два производителя, один транспорт
`message.created` **не** обрабатывается `BroadcastDomainEvents` — им владеет send-пайплайн. Подписчик покрывает только мутации. Держите это разделение в голове, отслеживая, откуда приходит событие.
:::

## Контракт `BroadcastDriver`

Вся realtime-рассылка проходит через один транспортно-агностичный интерфейс, `Chatom\Contracts\Drivers\BroadcastDriver`:

```php
interface BroadcastDriver
{
    /** @param array<string, mixed> $payload */
    public function toChannel(string $channelId, string $event, array $payload): void;

    /** @param array<string, mixed> $payload */
    public function toUser(string|int $userId, string $event, array $payload): void;

    /** @param array<string, mixed> $payload */
    public function toPresence(string $channelId, string $event, array $payload): void;
}
```

| Метод | Для чего используется | Канал Laravel |
| --- | --- | --- |
| `toChannel` | события сообщений и мутаций (created/updated/deleted, реакции, участники, прочтения) | приватный `chatom.channel.{channelId}` |
| `toUser` | [привязанные к зрителю события](#viewer-scoped-events) (`viewer.read`, `viewer.extension_state`) | приватный `chatom.user.{userId}` |
| `toPresence` | индикаторы набора текста | presence `chatom.channel.{channelId}` |

Драйвер резолвится [`ChatManager`](/ru/reference/drivers) (паттерн Manager из Laravel: имя из конфига маппится на зарегистрированную фабрику; зарезолвленные экземпляры кешируются по типу и имени). Активный драйвер берётся из `chatom.drivers.broadcast`:

```php
// config/chatom.php
'drivers' => [
    'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo|redis|null
    // ...
],
```

::: warning Никакого тихого фолбэка
Резолвинг незарегистрированного имени драйвера выбрасывает исключение — флаги конфига означают именно то, что в них написано. Если `chatom.drivers.broadcast` пуст или указывает на драйвер, который никогда не регистрировался, вы получите `InvalidArgumentException` со списком доступных имён, а не тихий откат к `null`.
:::

### Встроенные драйверы

| Имя | Класс | Транспорт | Примечания |
| --- | --- | --- | --- |
| `null` | `NullBroadcastDriver` | нет | По умолчанию. No-op — используется в тестах, CI и развёртываниях «без realtime». |
| `echo` | `LaravelEchoBroadcastDriver` | Laravel broadcasting (Echo + Reverb/Pusher/Ably) | Строит анонимные события через фасад `Broadcast` — без классов на каждое событие. |
| `redis` | `RedisBroadcastDriver` | Redis pub/sub | Публикует JSON-конверт `{ event, data }`; внешний шлюз (laravel-echo-server, soketi, кастомный подписчик) ретранслирует его. |

::: code-group

```php [NullBroadcastDriver]
// Swallows every fan-out. Broadcasting is best-effort, so silence is correct.
final class NullBroadcastDriver implements BroadcastDriver
{
    public function toChannel(string $channelId, string $event, array $payload): void {}
    public function toUser(string|int $userId, string $event, array $payload): void {}
    public function toPresence(string $channelId, string $event, array $payload): void {}
}
```

```php [LaravelEchoBroadcastDriver]
// The Broadcast facade prepends `private-`/`presence-`, so we pass bare names.
public function toChannel(string $channelId, string $event, array $payload): void
{
    Broadcast::private(channel: 'chatom.channel.'.$channelId)
        ->as($event)
        ->with($payload)
        ->send();
}
```

```php [RedisBroadcastDriver]
// Mirrors Laravel's RedisBroadcaster envelope so any Echo + redis subscriber understands it.
private function publish(string $channel, string $event, array $payload): void
{
    Redis::connection($this->connection)->publish(
        $channel,
        (string) json_encode(['event' => $event, 'data' => $payload]),
    );
}
```

:::

Оба реальных драйвера используют одинаковое именование каналов, поэтому они взаимозаменяемы за одним Echo-клиентом:

- события каналов → `chatom.channel.{channelId}` (приватный)
- события пользователя → `chatom.user.{userId}` (приватный)
- presence (набор текста) → `chatom.channel.{channelId}` (presence)

С `echo` фасад `Broadcast` сам добавляет префикс `private-`/`presence-`. Драйвер `redis` записывает полностью префиксованное имя (`private-chatom.channel.{id}`, `presence-chatom.channel.{id}`) в само публикуемое имя канала.

## `message.created` через пайплайн

Пайп `Chatom\Pipeline\Pipes\BroadcastMessage` — это стадия 9 send-пайплайна, побочный эффект, который выполняется **после** `PersistMessage`. Он вещает только тогда, когда сообщение реально существует и **не является silent**:

```php
public function handle(SendMessageData $data, Closure $next): mixed
{
    if ($this->context->hasMessage() && ! $data->silent) {
        $message = $this->context->message();
        $broadcastDriver = $this->panels->get($data->panel ?? 'default')->driverOverride('broadcast');

        DB::afterCommit(fn () => $this->broadcast($data, $message, $broadcastDriver));
    }

    return $next($data);
}
```

Он резолвит драйвер из panel-override сообщения (с откатом к настроенному драйверу, когда у панели его нет) и эмитирует `message.created` в канал:

```json
{
  "id": "0191e8c0-...",
  "channel_id": "0191e7aa-...",
  "sender_id": "42",
  "type": "regular",
  "body": "hello",
  "client_message_id": "optimistic-1"
}
```

`client_message_id` повторяет idempotency-ключ отправителя (или `null`, если он не передавался). Эхо безопасно: клиент дедуплицирует оптимистичное сообщение с broadcast по `client_message_id`, поэтому сверка не зависит от REST `201` и мерцания нет.

::: tip Silent-сообщения
Сообщение, отправленное с `silent: true` в `SendMessageData`, сохраняется, но **никогда не рассылается** — полезно для системного учёта, который не должен «подсвечивать» клиентов.
:::

## Мутации через `BroadcastDomainEvents`

`Chatom\Broadcasting\BroadcastDomainEvents` регистрируется как подписчик событий в сервис-провайдере:

```php
// ChatomServiceProvider::boot()
Event::subscribe(BroadcastDomainEvents::class);
```

Его метод `subscribe()` маппит каждый доменный факт на обработчик:

```php
public function subscribe(Dispatcher $events): array
{
    return [
        MessageEdited::class    => 'handleMessageEdited',
        MessageDeleted::class   => 'handleMessageDeleted',
        ReactionAdded::class    => 'handleReactionAdded',
        ReactionRemoved::class  => 'handleReactionRemoved',
        ExtensionUpdated::class => 'handleExtensionUpdated',
        MemberAdded::class      => 'handleMemberAdded',
        MemberRemoved::class    => 'handleMemberRemoved',
        MessagesRead::class     => 'handleMessagesRead',
    ];
}
```

Каждый обработчик делегирует одному приватному `fanOut()`, который резолвит panel-aware драйвер и откладывает вызов транспорта:

```php
private function fanOut(Model $model, string $channelId, string $event, array $payload): void
{
    $driver = $this->panelOf($model)->driverOverride('broadcast');

    DB::afterCommit(fn () => $this->manager->broadcastDriver($driver)->toChannel(
        channelId: $channelId,
        event: $event,
        payload: $payload,
    ));
}
```

`panelOf()` читает атрибут `panel` модели; неизвестное или отсутствующее значение откатывается к панели **default** (по аналогии с резолвингом политик), поэтому broadcast-override всегда резолвится в реальный драйвер.

### Read-receipts фильтруются по типу канала

`message.read` особенный: он рассылается **только когда тип канала включает события прочтения** (`ChannelTypeDefinition::readEvents`, по умолчанию `true`). Неизвестный тип канала здесь не выбрасывает исключение — это просто означает, что рассылки прочтений не будет:

```php
public function handleMessagesRead(MessagesRead $event): void
{
    $channel = $event->channel;

    if (! $this->readEventsEnabled($channel->getAttribute('type'))) {
        return; // channel type opted out, or stray/unknown type
    }

    $this->fanOut(/* ... event: 'message.read' ... */);
}
```

::: tip Идемпотентные источники
Сами события мутаций эмитируются сервисами идемпотентно: `ReactionAdded`/`MessagePinned` срабатывают только при создании, `ReactionRemoved` — только при реальном удалении, `MessagesRead` — только когда курсор прочтения действительно продвигается. Поэтому дублирующий API-вызов не порождает дублирующую рассылку.
:::

## Имена и полезные нагрузки broadcast-событий

| Событие | Производитель | Вызов драйвера | Ключи payload |
| --- | --- | --- | --- |
| `message.created` | пайп `BroadcastMessage` | `toChannel(channelId, ...)` | `id`, `channel_id`, `sender_id`, `type`, `body`, `client_message_id` (idempotency-ключ или `null`) |
| `message.updated` | `BroadcastDomainEvents` (`MessageEdited`) | `toChannel` | `id`, `channel_id`, `type`, `body`, `edited_at` (ISO-8601 или `null`) |
| `message.deleted` | `BroadcastDomainEvents` (`MessageDeleted`) | `toChannel` | `id`, `channel_id`, `scope` (`self`/`everyone`) |
| `reaction.added` | `BroadcastDomainEvents` (`ReactionAdded`) | `toChannel` | `message_id`, `channel_id`, `emoji`, `user_id`, `actor_id` |
| `reaction.removed` | `BroadcastDomainEvents` (`ReactionRemoved`) | `toChannel` | `message_id`, `channel_id`, `emoji`, `user_id`, `actor_id` |
| `extension.updated` | `BroadcastDomainEvents` (`ExtensionUpdated`) | `toChannel` | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `data` (общий tally), `actor_id`, `idempotency_key` |
| `member.added` | `BroadcastDomainEvents` (`MemberAdded`) | `toChannel` (channel id) | `channel_id`, `user_id`, `role` |
| `member.removed` | `BroadcastDomainEvents` (`MemberRemoved`) | `toChannel` (channel id) | `channel_id`, `user_id` |
| `message.read` | `BroadcastDomainEvents` (`MessagesRead`) | `toChannel` (channel id) | `channel_id`, `reader_id`, `last_read_message_id` |
| `viewer.read` | `BroadcastDomainEvents` (`MessagesRead`) | `toUser` (читатель) | `channel_id`, `reader_id`, `last_read_message_id`, `unread_count` |
| `viewer.extension_state` | `BroadcastDomainEvents` (`ExtensionUpdated`) | `toUser` (актор) | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `viewer_state`, `actor_id`, `idempotency_key` |
| `typing.started` | `TypingService::start` | `toPresence` | `channel_id`, `user_id` |
| `typing.stopped` | `TypingService::stop` | `toPresence` | `channel_id`, `user_id` |

::: warning channel id против message id
`member.*` и `message.read` вещают на канал **самого канала** (`toChannel(channelId: channel id, ...)`), где `channel_id` равен ключу канала. `reaction.*` несут затронутый `message_id`, но всё равно вещают на `channel_id` сообщения. Все значения в payload приводятся к строкам.
:::

### Примеры payload

::: code-group

```json [message.updated]
{
  "id": "0191e8c0-...",
  "channel_id": "0191e7aa-...",
  "type": "regular",
  "body": "edited body",
  "edited_at": "2026-06-30T10:15:00+00:00"
}
```

```json [reaction.added]
{
  "message_id": "0191e8c0-...",
  "channel_id": "0191e7aa-...",
  "emoji": "👍",
  "user_id": "42"
}
```

```json [member.added]
{
  "channel_id": "0191e7aa-...",
  "user_id": "57",
  "role": "member"
}
```

```json [message.read]
{
  "channel_id": "0191e7aa-...",
  "reader_id": "42",
  "last_read_message_id": "0191e8c0-..."
}
```

:::

## Привязанные к зрителю события {#viewer-scoped-events}

Большинство событий рассылаются на **канал** (`toChannel`) — их видят все подписчики. Два события вместо этого рассылаются на приватный **пользовательский канал** одного зрителя (`toUser` → приватный `chatom.user.{userId}`) и несут состояние, значимое только *для этого зрителя*. Они идут **рядом** с канальным событием, поэтому подписчик, которому нужен только общий факт, может их игнорировать.

Их цель — согласование между сессиями: они позволяют **другим** сессиям зрителя — включая те, что не подписаны на исходный канал, например список каналов или глобальный бейдж непрочитанного — согласовать своё состояние без повторного запроса.

| Событие | Срабатывает вместе с | Кому рассылается | Что несёт |
| --- | --- | --- | --- |
| `viewer.read` | `message.read` (на реальном продвижении курсора) | читателю (`toUser`) | `channel_id`, `reader_id`, `last_read_message_id`, `unread_count` |
| `viewer.extension_state` | `extension.updated` (на реальном переходе инстанса) | актору (`toUser`) | `message_id`, `channel_id`, `instance_id`, `type`, `version`, `viewer_state`, `actor_id`, `idempotency_key` |

- **`viewer.read`** несёт свежевычисленный для читателя `unread_count` на момент действия прочтения. Оно фильтруется тем же флагом типа канала `readEvents` и тем же реальным продвижением курсора, что и `message.read` — повторное прочтение той же позиции остаётся тихим.
- **`viewer.extension_state`** несёт **собственное** спроецированное [пер-зрительское состояние](/ru/features/per-viewer-projection) актора для инстанса (например, `voted` / `option_ids` опроса), которое общий payload `extension.updated` намеренно опускает (он несёт только общий tally `data`). Оно эмитируется **только когда обработчик вида реализует `ProvidesViewerProjection`** — иначе честный пропуск: нет события, нет выдуманного состояния. Фильтруется тем же условием реального перехода, что и `extension.updated`.

::: tip Переход-или-ноуп, и `null` молчит
Оба привязанных к зрителю события срабатывают только на **реальном** переходе (курсор реально сдвинулся, инстанс расширения реально изменился) — никогда на повторе-ноупе. И, как любая рассылка, с драйвером `null` они молча проглатываются.
:::

::: warning `/broadcasting/auth` — забота хоста
chatom рассылает `viewer.*` на приватный канал `chatom.user.{userId}`, но **не** поставляет авторизацию канала. Хост-приложение отвечает за авторизацию `chatom.user.{id}` для зарезолвленного chatom-актора, чей id равен `{id}` (обычно одна строка в `routes/channels.php`). Broadcasting-транспорт и его auth-эндпоинт — транспортно-агностичные заботы хоста, которыми пакет никогда не владеет.
:::

На клиенте подпишитесь на пользовательский канал, чтобы согласовать бейдж или голос в опросе между вкладками:

```js
window.Echo.private(`chatom.user.${myActorId}`)
    .listen('.viewer.read', (e) => setUnreadBadge(e.channel_id, e.unread_count))
    .listen('.viewer.extension_state', (e) => reconcileMyPollVote(e.instance_id, e.viewer_state))
```

## Подключение Reverb / Echo

Драйвер `echo` — это тонкая прослойка над нативным broadcasting Laravel: chatom никогда не трогает ваше broadcasting-соединение. Вы настраиваете Reverb (или Pusher/Ably) стандартным для Laravel способом и просто указываете chatom на драйвер `echo`.

::: code-group

```bash [.env]
CHATOM_BROADCAST=echo

BROADCAST_CONNECTION=reverb

REVERB_APP_ID=...
REVERB_APP_KEY=...
REVERB_APP_SECRET=...
REVERB_HOST=localhost
REVERB_PORT=8080
REVERB_SCHEME=http
```

```php [config/chatom.php]
'drivers' => [
    'broadcast' => env('CHATOM_BROADCAST', 'null'), // set to 'echo'
],
```

```bash [serve]
php artisan reverb:start
php artisan queue:work   # if you queue broadcast events
```

:::

На клиенте подпишитесь на те же логические каналы, в которые публикуют драйверы (Echo сам снимает префикс `private-`/`presence-`):

```js
import Echo from 'laravel-echo'

window.Echo.private(`chatom.channel.${channelId}`)
    .listen('.message.created', (e) => appendMessage(e))
    .listen('.message.updated', (e) => patchMessage(e))
    .listen('.message.deleted', (e) => removeMessage(e))
    .listen('.reaction.added', (e) => addReaction(e))
    .listen('.reaction.removed', (e) => removeReaction(e))
    .listen('.member.added', (e) => addMember(e))
    .listen('.member.removed', (e) => removeMember(e))
    .listen('.message.read', (e) => advanceReadCursor(e))
```

::: tip Ведущая точка
chatom именует события через билдер `as($event)` (например, `message.created`). Laravel Echo добавляет префикс к событиям из неймспейса приложения; ведущая `.` в `listen('.message.created', ...)` говорит Echo использовать сырое имя как при вещании.
:::

### Использование Redis вместо этого

Установите `CHATOM_BROADCAST=redis` и запустите шлюз, который подписывается на публикуемые каналы. Драйвер `redis` публикует тот же конверт `{ event, data }`, что эмитирует `RedisBroadcaster` из Laravel, поэтому существующая связка `laravel-echo-server` / soketi + redis понимает события chatom без дополнительного связующего кода.

## Presence-каналы

chatom использует presence-каналы **только** для индикаторов набора текста. `TypingService::start` / `stop` трогают ключ с коротким TTL в [`PresenceStore`](/ru/reference/drivers) и вещают через `toPresence` на presence-канале этого канала:

```php
$this->manager->broadcastDriver()->toPresence(
    channelId: (string) $channel->getKey(),
    event: $event, // 'typing.started' | 'typing.stopped'
    payload: [
        'channel_id' => (string) $channel->getKey(),
        'user_id' => (string) $actor->getChatomId(),
    ],
);
```

::: warning Набор текста не учитывает панель
В отличие от путей сообщений и мутаций, broadcast набора текста резолвит **default**-драйвер вещания: typing-API не несёт контекста панели, поэтому нет панели, из которой можно было бы прочитать `driverOverride('broadcast')`. Если вы запускаете broadcast-транспорты для конкретных панелей, набор текста сейчас идёт через глобально настроенный драйвер.
:::

Онлайн-присутствие (`heartbeat`, `markOffline`, `lastSeen`, `onlineInChannel`) отслеживается в `PresenceStore` и порождает доменные события `PresenceChanged`, но оно **не** вещает через `BroadcastDriver` — это вопрос read-стороны, доступный через presence-эндпоинты и `PresenceService`. Про эту сторону см. [presence](/ru/features/presence).

На клиенте подпишитесь на presence-канал, чтобы отрисовать индикатор набора текста:

```js
window.Echo.join(`chatom.channel.${channelId}`)
    .here((members) => { /* current presence membership */ })
    .listen('.typing.started', (e) => showTyping(e.user_id))
    .listen('.typing.stopped', (e) => hideTyping(e.user_id))
```

::: tip Авторизация каналов на вашей стороне
chatom headless: он никогда не регистрирует broadcast-auth коллбэки. Авторизуйте `chatom.channel.{id}`, `chatom.user.{id}` и presence-каналы в собственном `routes/channels.php`, обычно проверяя, что аутентифицированный пользователь является активным участником канала.
:::

## Тестирование

Поскольку драйвер по умолчанию — `null`, домен работает end-to-end без какого-либо шлюза, а рассылки молча отбрасываются — тестам никогда не нужен запущенный socket-сервер. Чтобы проверить, что рассылка произошла, зарегистрируйте кастомный драйвер, который записывает вызовы:

```php
app(ChatManager::class)->extend('broadcast', 'spy', fn () => $spy = new SpyBroadcastDriver);
config()->set('chatom.drivers.broadcast', 'spy');
```

Полный контракт `ChatManager::extend()` и переопределения драйвера по панелям см. в [справочнике по драйверам](/ru/reference/drivers).

## Связанное

- [Справочник по драйверам](/ru/reference/drivers) — `ChatManager`, `BroadcastDriver` и другие заменяемые транспорты
- [Панели](/ru/concepts/panels) — переопределения драйвера для конкретной панели
- [Send-пайплайн](/ru/advanced/extending#custom-send-pipeline-pipes) — где `BroadcastMessage` стоит среди стадий
- [Вебхуки и outbox](/ru/realtime/webhooks) — надёжный канал доставки at-least-once (отличный от best-effort realtime)
