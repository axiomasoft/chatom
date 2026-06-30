---
title: Справочник по драйверам
description: Паттерн Manager + Driver, лежащий в основе сменяемой инфраструктуры chatom — broadcast, storage, search, push и presence — со всеми контрактами, встроенными драйверами, регистрацией собственных и переопределением на уровне панели.
---

# Справочник по драйверам

chatom держит доменное ядро свободным от инфраструктуры, направляя любую заботу транспортного уровня — realtime-рассылку, хранение вложений, полнотекстовый поиск, push-уведомления и эфемерное присутствие — через небольшой набор **контрактов драйверов**, разрешаемых единым реестром **`ChatManager`** (паттерн Laravel Manager, ADR-004). Вы выбираете драйвер по имени в конфиге, меняете его на разных окружениях, переопределяете его для конкретной [панели](/ru/concepts/panels) или регистрируете собственный — а неизвестное имя **падает сразу (fail fast)**, а не тихо деградирует.

[[toc]]

## Паттерн Manager + Driver

Есть две половины:

- **Контракт драйвера** (интерфейс) для каждой подключаемой заботы. Домен зависит только от интерфейса, никогда — от конкретного транспорта.
- **`ChatManager`** (`Chatom\ChatManager`) — реестр, который сопоставляет ключевое *имя* из конфига (`echo`, `flysystem`, `database`, `redis`, …) с зарегистрированной фабрикой, лениво строит экземпляр и **кэширует разрешённые экземпляры по типу + имени** (так что каждый драйвер фактически является синглтоном на время жизни менеджера).

`ChatManager` привязан как синглтон в сервис-провайдере, поэтому кэш действует на весь процесс:

```php
// ChatomServiceProvider
$this->app->singleton(
    ChatManager::class,
    static fn (Application $app): ChatManager => new ChatManager(container: $app),
);
```

Существует ровно **пять типов драйверов**, каждый привязан к одному контракту:

| Ключ типа  | Контракт                                          | Ключ конфига              | По умолчанию |
| ---------- | ------------------------------------------------- | ------------------------- | ------------ |
| `broadcast`| `Chatom\Contracts\Drivers\BroadcastDriver`        | `chatom.drivers.broadcast`| `null`       |
| `storage`  | `Chatom\Contracts\Drivers\StorageDriver`          | `chatom.drivers.storage`  | `flysystem`  |
| `push`     | `Chatom\Contracts\Drivers\PushDriver`             | `chatom.drivers.push`     | `null`       |
| `search`   | `Chatom\Contracts\Drivers\SearchDriver`           | `chatom.drivers.search`   | `database`   |
| `presence` | `Chatom\Contracts\Presence\PresenceStore`         | `chatom.drivers.presence` | `cache`      |

Драйвер вы разрешаете через менеджер. Передайте `null` (или опустите аргумент), чтобы использовать настроенный драйвер по умолчанию; передайте имя, чтобы принудительно выбрать конкретный драйвер:

```php
use Chatom\ChatManager;

$manager = app(ChatManager::class);

$manager->broadcastDriver();          // chatom.drivers.broadcast (настроенный по умолчанию)
$manager->broadcastDriver('redis');   // принудительно выбрать драйвер redis
$manager->storageDriver();            // chatom.drivers.storage
$manager->searchDriver('database');
$manager->pushDriver();
$manager->presenceStore('array');
```

Методы-резолверы такие:

```php
public function broadcastDriver(?string $name = null): BroadcastDriver;
public function storageDriver(?string $name = null): StorageDriver;
public function pushDriver(?string $name = null): PushDriver;
public function searchDriver(?string $name = null): SearchDriver;
public function presenceStore(?string $name = null): PresenceStore;
```

::: tip Менеджер напрямую вы вызываете редко
Конвейер, сервисы и broadcast-подписчик разрешают драйверы за вас. К `ChatManager` вы обращаетесь только при регистрации собственного драйвера или в продвинутом коде, которому нужен конкретный транспорт. Для типичного использования вы просто задаёте `chatom.drivers.*` в конфиге.
:::

## Контракты драйверов

Каждый контракт транспортно-независим и работает со **скалярными идентификаторами**, никогда с Eloquent-моделями, так что реализация может быть нацелена на любой бэкенд (или ни на какой).

### BroadcastDriver

`Chatom\Contracts\Drivers\BroadcastDriver` — realtime-рассылка в приватный канал, конкретному пользователю или в presence-канал.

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

Вещание **по замыслу выполняется по принципу best-effort** — потеря события никогда не должна ломать доменный поток, поэтому драйвер `null` является допустимым выбором. См. [Realtime-вещание](/ru/realtime/broadcasting) про именование каналов и авторизацию.

### StorageDriver

`Chatom\Contracts\Drivers\StorageDriver` — хранит бинарные данные вложений; домен сохраняет только возвращаемый URL/локатор, а байты остаются за драйвером.

```php
use Illuminate\Http\UploadedFile;

interface StorageDriver
{
    public function store(UploadedFile $file, string $path): string; // возвращает сохранённый url/локатор

    public function delete(string $url): bool;

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string;
}
```

::: warning Хранилище не работает по принципу best-effort
В отличие от broadcast/search/push, подделка локатора хранилища сохранила бы ссылку на байты, которые так и не были записаны. Поэтому драйвер хранилища `null` **бросает исключение** в `store()` (см. ниже), а не возвращает фантомный URL.
:::

### SearchDriver

`Chatom\Contracts\Drivers\SearchDriver` — полнотекстовая индексация и поиск по телам сообщений. Работает со скалярными ID; `search()` возвращает `Collection` либо моделей `Message`, либо скалярных идентификаторов — в зависимости от реализации.

```php
use Illuminate\Support\Collection;

interface SearchDriver
{
    /** @param array<string, mixed> $meta */
    public function indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void;

    public function deleteMessage(string $messageId): void;

    /** @return Collection<int, mixed> */
    public function search(string $channelId, string $query, int $limit = 20): Collection;
}
```

См. [Вложения и поиск](/ru/features/attachments-and-search) о том, как `SearchService` потребляет результат.

### PushDriver

`Chatom\Contracts\Drivers\PushDriver` — push-уведомления получателям, находящимся офлайн, несущие payload `PushNotificationData` (`title`, `body`, провайдер-независимое `data`).

```php
use Chatom\Data\Messages\PushNotificationData;

interface PushDriver
{
    public function send(string|int $userId, PushNotificationData $notification): void;

    /** @param array<int, string|int> $userIds */
    public function sendBulk(array $userIds, PushNotificationData $notification): void;
}
```

Push — это опциональный канал best-effort; его потеря никогда не должна ломать поток, поэтому по умолчанию выбран `null`.

### PresenceStore

`Chatom\Contracts\Presence\PresenceStore` — **эфемерное хранилище на основе TTL** для состояния «онлайн» и «печатает». На бэкенде Redis / Cache / Array — никогда база данных. Ключи представляют собой голые логические строки; каждое хранилище внутри отображает их в собственное пространство имён.

```php
use Carbon\CarbonInterface;

interface PresenceStore
{
    public function touch(string $key, int $ttlSeconds): void;

    public function forget(string $key): void;

    public function exists(string $key): bool;

    /** @return array<int, string> */
    public function keys(string $pattern): array; // glob/fnmatch шаблон

    public function lastTouchedAt(string $key): ?CarbonInterface;
}
```

::: tip Presence живёт в `chatom.drivers.presence`, TTL живут в `chatom.presence`
Бэкенд хранилища выбирается через `chatom.drivers.presence`; TTL для heartbeat (`30s`) и для печати (`5s`) — это отдельные ключи в `chatom.presence`. См. [Отметки о прочтении, печать и присутствие](/ru/features/presence).
:::

## Встроенные драйверы

Каждый контракт поставляется с дефолтом без зависимостей и, где это имеет смысл, с настоящими production-драйверами. Имена ниже — это значения, которые вы кладёте в `chatom.drivers.*`.

### Broadcast

| Имя     | Класс                                                | Поведение |
| ------- | ---------------------------------------------------- | --------- |
| `null`  | `Chatom\Drivers\Broadcast\NullBroadcastDriver`       | No-op — проглатывает каждое событие. Тесты, CI, развёртывания «без realtime». **По умолчанию.** |
| `echo`  | `Chatom\Drivers\Broadcast\LaravelEchoBroadcastDriver`| Рассылает через broadcasting-стек Laravel (Echo + Reverb/Pusher/Ably) с помощью анонимных событий. Соединение (reverb/pusher/redis-через-Echo) — это *ваш* `config/broadcasting.php`. |
| `redis` | `Chatom\Drivers\Broadcast\RedisBroadcastDriver`      | Публикует JSON-конверт `{ event, data }` в Redis pub/sub, повторяя формат `RedisBroadcaster` из Laravel, чтобы существующий подписчик Echo + redis его понимал. |

Оба настоящих драйвера используют приватные каналы `chatom.channel.{id}` / `chatom.user.{id}` и presence-канал `chatom.channel.{id}`. chatom никогда не владеет колбэками авторизации каналов — вы авторизуете их в собственном `routes/channels.php`.

### Storage

| Имя         | Класс                                          | Поведение |
| ----------- | ---------------------------------------------- | --------- |
| `flysystem` | `Chatom\Drivers\Storage\FlysystemStorageDriver`| Пишет на настроенный `chatom.attachments.disk` (любой адаптер Flysystem: local, S3, …) и возвращает его публичный URL. `temporaryUrl()` деградирует до обычного URL на дисках, которые не умеют его подписывать. **По умолчанию.** |
| `null`      | `Chatom\Drivers\Storage\NullStorageDriver`     | Fail-fast: `store()` бросает `StorageDriverUnavailableException`; `delete()` возвращает `false`; `temporaryUrl()` — это сквозной проброс без изменений. |

### Search

| Имя        | Класс                                         | Поведение |
| ---------- | --------------------------------------------- | --------- |
| `database` | `Chatom\Drivers\Search\DatabaseSearchDriver`  | Без инфраструктуры: таблица сообщений *и есть* индекс. `indexMessage`/`deleteMessage` — no-op; `search()` выполняет переносимый, регистронезависимый `LIKE` по телам сообщений, ограниченный каналом, и учитывает панель при чтении. **По умолчанию.** |
| `null`     | `Chatom\Drivers\Search\NullSearchDriver`      | No-op: индексация отбрасывается, любой запрос возвращает пустую коллекцию. Деградирует мягко (нет совпадений, никогда нет ошибки). |

Драйвер `database` построен с `PanelRegistry`, поэтому он разрешает модель `Message` панели по умолчанию — подкласс `Message` для конкретной панели на своей таблице ищется корректно.

### Push

| Имя    | Класс                                  | Поведение |
| ------ | -------------------------------------- | --------- |
| `null` | `Chatom\Drivers\Push\NullPushDriver`   | No-op: тихо отбрасывает уведомления. Драйверы FCM/APNs — это дополнения, которые вы регистрируете сами. **По умолчанию и единственный встроенный.** |

### Presence

| Имя     | Класс                                     | Поведение |
| ------- | ----------------------------------------- | --------- |
| `cache` | `Chatom\Presence\CachePresenceStore`      | TTL делегируется cache-хранилищу; поддерживает вспомогательный индекс, чтобы `keys()` мог перечислять ключи. Работает на любом cache-бэкенде. **По умолчанию.** |
| `array` | `Chatom\Presence\ArrayPresenceStore`      | В памяти, однопроцессный; состояние живёт только на время жизни экземпляра. Тесты / однопроцессное использование. |
| `redis` | `Chatom\Presence\RedisPresenceStore`      | Каждый ключ — это Redis-строка с самоистечением через `SET … EX`; соединение разрешается лениво на каждую команду. Многопроцессные / многосерверные развёртывания. |

## Ключи конфига

Вся обвязка драйверов живёт под `chatom.drivers` в `config/chatom.php`, каждый подкреплён env-переменной:

```php
// config/chatom.php
'drivers' => [
    'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo | redis | null
    'storage'   => env('CHATOM_STORAGE',   'flysystem'),// flysystem | null
    'push'      => env('CHATOM_PUSH',       'null'),     // null | <custom>
    'search'    => env('CHATOM_SEARCH',    'database'),  // database | null
    'presence'  => env('CHATOM_PRESENCE',  'cache'),     // cache | array | redis
],

// TTL для presence-хранилища (секунды) — отдельно от выбора драйвера
'presence' => [
    'heartbeat_ttl' => 30,
    'typing_ttl'    => 5,
],
```

```ini
# .env — realtime-развёртывание на базе S3
CHATOM_BROADCAST=echo
CHATOM_STORAGE=flysystem
CHATOM_PRESENCE=redis
CHATOM_SEARCH=database
CHATOM_PUSH=null
```

::: tip Имя драйвера vs. соединение бэкенда
*Имя* драйвера выбирает драйвер chatom. Там, где этот драйвер оборачивает подсистему Laravel, фактическое соединение — это конфиг вашего собственного приложения: вещание через `config/broadcasting.php`, диск хранилища через `chatom.attachments.disk`, presence-cache/redis через ваш конфиг cache/redis. chatom владеет *чем*, ваше приложение владеет *где*.
:::

См. [Конфигурация](/ru/guide/configuration) для полного справочника по конфигу.

## Регистрация собственного драйвера

Зарегистрируйте свой транспорт через `ChatManager::extend(string $type, string $name, Closure $factory)`. Фабрика получает контейнер и возвращает экземпляр контракта для данного `$type`. Собственный драйвер **переопределяет любой встроенный с тем же именем** и очищает его закэшированный экземпляр, так что следующее разрешение пересоберёт его. `extend()` возвращает менеджер (можно вызывать цепочкой).

```php
public function extend(string $type, string $name, Closure $factory): static;
```

Подключите его в `boot()` сервис-провайдера, *после* того как `ChatManager` привязан (это синглтон, так что его разрешение даёт общий реестр):

```php
use Chatom\ChatManager;
use Chatom\Contracts\Drivers\PushDriver;
use Chatom\Data\Messages\PushNotificationData;
use Illuminate\Contracts\Container\Container;

final class FcmPushDriver implements PushDriver
{
    public function __construct(private readonly FcmClient $client) {}

    public function send(string|int $userId, PushNotificationData $notification): void
    {
        $this->client->push($userId, $notification->title, $notification->body, $notification->data);
    }

    public function sendBulk(array $userIds, PushNotificationData $notification): void
    {
        foreach ($userIds as $userId) {
            $this->send($userId, $notification);
        }
    }
}

// AppServiceProvider::boot()
$this->app->make(ChatManager::class)->extend(
    type: 'push',
    name: 'fcm',
    factory: static fn (Container $container): PushDriver => new FcmPushDriver(
        client: $container->make(FcmClient::class),
    ),
);
```

Затем выберите его в конфиге:

```ini
CHATOM_PUSH=fcm
```

Та же форма работает для `broadcast`, `storage`, `search` и `presence` — верните из фабрики соответствующий контракт. Замыкание-фабрика выполняется **один раз** (результат кэшируется по `type` + `name`), поэтому делайте настройку соединения лениво внутри драйвера, а не в фабрике, если вам нужно сохранить безопасность для тестов.

::: warning Неизвестный `$type` отвергается немедленно
`extend()` валидирует тип по пяти известным ключам (`broadcast`, `storage`, `push`, `search`, `presence`). Неизвестный тип бросает `InvalidArgumentException` со списком допустимых типов — нет шестой категории драйверов, которую можно было бы выдумать.
:::

См. [Расширение chatom](/ru/advanced/extending) о более широкой поверхности расширения (пайпы, панели, типы каналов).

## Переопределение драйвера на уровне панели

[Панель](/ru/concepts/panels) может переопределить драйвер для своего собственного встраивания, не трогая глобальный конфиг. Правило: **переопределение-панели ?? глобальный**: панель называет драйвер, и он используется вместо настроенного по умолчанию; если панель ничего не задаёт, применяется глобальный `chatom.drivers.*`.

Задавайте переопределения текуче при настройке панели:

```php
use Chatom\Panels\Panel;

public function panel(Panel $panel): Panel
{
    return $panel
        ->id('support')
        ->driver('broadcast', 'redis')        // один вид
        ->drivers([                            // или несколько сразу
            'storage' => 'flysystem',
            'search'  => 'database',
        ]);
}
```

Переопределение читается обратно через `Panel::driverOverride(string $kind): ?string`, который возвращает имя панели для этого вида или `null`. Потребители передают его прямо в менеджер, где `null` откатывается к настроенному по умолчанию — двухстрочный паттерн, который вы увидите по всему ядру:

```php
// напр., пайп BroadcastMessage
$driver = $this->panels->get($data->panel ?? 'default')->driverOverride('broadcast');

$this->manager->broadcastDriver($driver)->toChannel(/* … */);
```

Какие виды сегодня реально подключены к потребителю:

| Вид         | Потребитель, учитывающий переопределение                            |
| ----------- | ------------------------------------------------------------------- |
| `broadcast` | пайп `BroadcastMessage` и подписчик `BroadcastDomainEvents`         |
| `push`      | пайп `NotifyOfflineMembers`                                         |
| `storage`   | `AttachmentService`                                                 |
| `search`    | `SearchService` (бездействует, пока активен `null`-драйвер поиска)  |

::: warning У `presence` нет переопределения на уровне панели
У состояния presence/печати нет контекста панели в момент, когда оно затрагивается, поэтому `Panel::driverOverride('presence')` не запрашивается — всегда применяется глобальный `chatom.drivers.presence`. Вы всё ещё можете *сохранить* переопределение `presence` на панели, но сегодня его ничто не читает.
:::

## Fail-fast при неизвестном драйвере

chatom никогда не откатывается тихо к no-op, когда настроенный драйвер неверен — флаги конфига означают ровно то, что в них написано (F4). Разрешение падает сразу тремя разными способами:

**1. Настроенное имя не зарегистрировано** — вы задали `chatom.drivers.broadcast=pusher`, но никогда не регистрировали broadcast-драйвер `pusher`:

```
Chatom [broadcast] driver [pusher] is not registered. Available: null, echo, redis.
Register it via ChatManager::extend('broadcast', 'pusher', ...) or fix chatom.drivers.broadcast.
```

**2. Ничего не настроено** — `chatom.drivers.<type>` пуст или не является строкой:

```
No chatom [broadcast] driver configured. Set chatom.drivers.broadcast to one of: null, echo, redis.
```

**3. Неизвестный *тип* драйвера** — вы вызвали `extend()` (или иначе разрешили) с типом за пределами пяти:

```
Unknown chatom driver type [sms]. Available: broadcast, storage, push, search, presence.
```

Все три бросают `InvalidArgumentException`. Отдельно, **драйвер хранилища `null` бросает** `Chatom\Exceptions\Drivers\StorageDriverUnavailableException` в `store()` — сохранение вложения без настоящего бэкенда хранилища является ошибкой целостности данных, а не no-op, поэтому оно всплывает как явный сбой, а не фантомный URL:

```
Cannot store attachment: chatom storage driver is [null].
Configure a real driver (e.g. flysystem) via chatom.drivers.storage.
```

::: tip Почему fail-fast важен
Тихий откат позволил бы неправильно настроенному production-развёртыванию *выглядеть* здоровым, при этом теряя каждое realtime-событие или каждый загруженный файл. Поднимая ошибку в момент разрешения со списком допустимых имён, chatom превращает опечатку в конфигурации в немедленную, действенную ошибку.
:::

## См. также

- [Панели (встраиваемые модули)](/ru/concepts/panels) — переопределения на уровне панели, изоляция таблицы/модели/возможностей
- [Realtime-вещание](/ru/realtime/broadcasting) — именование каналов, авторизация, конвейер вещания
- [Вложения и поиск](/ru/features/attachments-and-search) — драйверы хранилища и поиска в контексте
- [Отметки о прочтении, печать и присутствие](/ru/features/presence) — presence-хранилище в контексте
- [Расширение chatom](/ru/advanced/extending) — точки расширения для пайпов, панелей и типов каналов
- [Конфигурация](/ru/guide/configuration) — каждый ключ конфига
