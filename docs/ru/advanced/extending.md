---
title: Расширение chatom
---

# Расширение chatom

chatom спроектирован для расширения без единого патча самого пакета: процесс отправки —
это настраиваемый pipeline, инфраструктура спрятана за интерфейсами драйверов, панели
переопределяют поведение для каждого встраивания, а слой агентов/ботов — это
backend-агностичный seam. Эта страница проходит по точкам расширения — кастомные pipe,
кастомные драйверы, переопределения на уровне панели, agent seam, стратегии
идентификаторов и как тестироваться поверх пакета — и заканчивается рычагами
масштабирования и границей SaaS, которые остаются вне ядра.

[[toc]]

## Кастомные pipe send-pipeline {#custom-send-pipeline-pipes}

Каждое сообщение проходит через **send pipeline**: упорядоченный список стадий
`MessagePipe`, который собирается для каждой отправки и выполняется внутри одной
`DB::transaction`. Список по умолчанию поставляется в
`config('chatom.pipeline.send_message')`:

```php
'pipeline' => [
    'send_message' => [
        \Chatom\Pipeline\Pipes\NormalizeContent::class,
        \Chatom\Pipeline\Pipes\ParseMentions::class,
        \Chatom\Pipeline\Pipes\AuthorizeSender::class,
        \Chatom\Pipeline\Pipes\ValidateAttachments::class,
        \Chatom\Pipeline\Pipes\ApplyContentFilters::class,
        \Chatom\Pipeline\Pipes\EnforceRateLimit::class,
        \Chatom\Pipeline\Pipes\PersistMessage::class,    // ← the boundary
        \Chatom\Pipeline\Pipes\PersistMentions::class,
        \Chatom\Pipeline\Pipes\BroadcastMessage::class,
        \Chatom\Pipeline\Pipes\TriggerWebhooks::class,
        \Chatom\Pipeline\Pipes\NotifyOfflineMembers::class,
    ],
],
```

`PersistMessage` — это **граница**. Pipe _до_ неё синхронны и могут отклонить отправку;
pipe _после_ неё работают с уже сохранённым сообщением и разводят побочные эффекты.
Побочные эффекты realtime и push откладывают свою работу через `DB::afterCommit`, поэтому
для отправки, которая в итоге откатывается, ничего не транслируется и не пушится.

### Контракт MessagePipe

Pipe — это один класс, реализующий один метод. Вызовите `$next($data)`, чтобы
продолжить; бросьте `MessageRejectedException`, чтобы прервать отправку до сохранения.

```php
namespace Chatom\Contracts\Messages;

use Chatom\Data\Messages\SendMessageData;
use Closure;

interface MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed;
}
```

Pipe разрешаются из контейнера, поэтому в конструктор можно внедрить любую зависимость
(репозитории, `ChatManager`, HTTP-клиент, классификатор). Pipeline работает на
неизменяемой команде [`SendMessageData`](/ru/reference/rest-api); чтобы обогатить её для
последующих pipe, передайте копию через `$data->with(...)` в `$next` (например,
`ParseMentions` расширяет `mentions`).

::: warning Где могут жить отклонения
Pipe может отклонить отправку только **до** `PersistMessage`. Как только строка
сообщения записана, бросок отката всю транзакцию — включая строку outbox, которую
подготовил бы `TriggerWebhooks`, — поэтому pipe после границы предназначены для побочных
эффектов, а не для вето. Размещайте любой барьер, способный отклонить сообщение, перед
`PersistMessage`.
:::

### Пример: pipe спам-фильтра

Поставляемый pipe `ApplyContentFilters` намеренно минимален — нечувствительный к регистру
блок-лист подстрок из `config('chatom.content_filters.blocklist')`. Более тяжёлый automod
(ML-классификатор, внешний API модерации) — это ваш собственный pipe, внедрённый перед
границей:

```php
namespace App\Chat\Pipes;

use App\Services\SpamScorer;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Closure;

final readonly class RejectSpam implements MessagePipe
{
    public function __construct(
        private SpamScorer $scorer,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->scorer->score($data->body) > 0.9) {
            throw new MessageRejectedException(reason: 'spam_detected');
        }

        return $next($data);
    }
}
```

`MessageRejectedException` всплывает через REST API как `422 UNPROCESSABLE_ENTITY` с
`error: message_rejected` (переданный вами `reason` переносится в человекочитаемое
`message`).

::: tip Зеркальте порядок ядра
Для барьера до сохранения регистрируйте его среди pipe до границы — обычно сразу после
`ApplyContentFilters` и перед `EnforceRateLimit` — чтобы он выполнялся дёшево и на уже
нормализованном теле.
:::

### Регистрация pipe — уровень global, type или panel

Есть три места, куда можно добавлять pipe, в порядке возрастания специфичности. Итоговый
упорядоченный список для отправки собирается так:

```
base list (panel pipeline override ?? config chatom.pipeline.send_message)
  + the channel type's extra pipes
  + the panel's extra pipes
```

::: code-group

```php [Global (config)]
// config/chatom.php — edit the base list directly.
// Inserting before EnforceRateLimit keeps the gate pre-boundary.
'pipeline' => [
    'send_message' => [
        \Chatom\Pipeline\Pipes\NormalizeContent::class,
        \Chatom\Pipeline\Pipes\ParseMentions::class,
        \Chatom\Pipeline\Pipes\AuthorizeSender::class,
        \Chatom\Pipeline\Pipes\ValidateAttachments::class,
        \Chatom\Pipeline\Pipes\ApplyContentFilters::class,
        \App\Chat\Pipes\RejectSpam::class,               // ← added
        \Chatom\Pipeline\Pipes\EnforceRateLimit::class,
        \Chatom\Pipeline\Pipes\PersistMessage::class,
        \Chatom\Pipeline\Pipes\PersistMentions::class,
        \Chatom\Pipeline\Pipes\BroadcastMessage::class,
        \Chatom\Pipeline\Pipes\TriggerWebhooks::class,
        \Chatom\Pipeline\Pipes\NotifyOfflineMembers::class,
    ],
],
```

```php [Channel-type level]
// A channel type contributes extraPipes, appended for every send in
// channels of that type (ADR-005). Define them on the type definition.
'channel_types' => [
    'support' => [
        // ...grants, feature flags...
        'extra_pipes' => [
            \App\Chat\Pipes\RejectSpam::class,
        ],
    ],
],
```

```php [Panel level — append]
// In your ChatPanelProvider: append extra pipes for this panel only.
public function panel(Panel $panel): Panel
{
    return $panel
        ->host(\App\Models\Workspace::class)
        ->pipes([
            \App\Chat\Pipes\RejectSpam::class,
        ]);
}

// (equivalent: override ChatPanelProvider::pipes() to return the array)
```

```php [Panel level — full replace]
// Replace the base list entirely for this panel. Channel-type and panel
// extra pipes still append after your replacement.
public function panel(Panel $panel): Panel
{
    return $panel->pipeline([
        \Chatom\Pipeline\Pipes\NormalizeContent::class,
        \App\Chat\Pipes\RejectSpam::class,
        \Chatom\Pipeline\Pipes\PersistMessage::class,
        \Chatom\Pipeline\Pipes\BroadcastMessage::class,
    ]);
}
```

:::

Две настройки панели различны: `pipes()` **добавляет** дополнительные pipe, тогда как
`pipeline()` **заменяет** базовый список (дополнительные pipe от типа и панели всё равно
добавляются после него). Используйте `pipes()`, чтобы расширить базовые шаги; беритесь за
`pipeline()` только когда нужен принципиально иной процесс.

| Уровень | Где | Эффект на список |
| --- | --- | --- |
| Global | `config('chatom.pipeline.send_message')` | Базовый список для каждой панели без переопределения |
| Channel type | `extra_pipes` в определении типа | Добавляется для отправок в каналах этого типа |
| Panel append | `Panel::pipes()` / `ChatPanelProvider::pipes()` | Добавляется для отправок в этой панели |
| Panel replace | `Panel::pipeline()` | Заменяет базовый список для этой панели |

## Кастомные драйверы

Инфраструктура chatom заменяема за пятью контрактами драйверов, разрешаемыми через реестр
`ChatManager` (паттерн Laravel Manager). Встроенные драйверы покрывают значения по
умолчанию без зависимостей (Null-транспорты, Array/Cache presence) и реальные драйверы
(Echo/Redis broadcast, Flysystem storage, Database search, Redis presence). Полные
контракты см. в [справочнике драйверов](/ru/reference/drivers).

| Тип | Контракт | Встроенные (имена) |
| --- | --- | --- |
| Broadcast | `Contracts\Drivers\BroadcastDriver` | `echo`, `redis`, `null` |
| Storage | `Contracts\Drivers\StorageDriver` | `flysystem`, `null` |
| Search | `Contracts\Drivers\SearchDriver` | `database`, `null` |
| Push | `Contracts\Drivers\PushDriver` | `null` |
| Presence | `Contracts\Presence\PresenceStore` | `cache`, `array`, `redis` |

### Реализуйте контракт

Кастомный драйвер — это просто класс, реализующий контракт. Например, search-драйвер на
базе Meilisearch:

```php
namespace App\Chat\Search;

use Chatom\Contracts\Drivers\SearchDriver;
use Illuminate\Support\Collection;
use Meilisearch\Client;

final readonly class MeilisearchSearchDriver implements SearchDriver
{
    public function __construct(
        private Client $client,
    ) {}

    public function indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void
    {
        $this->client->index("chatom_{$channelId}")->addDocuments([
            ['id' => $messageId, 'body' => $body, ...$meta],
        ]);
    }

    public function deleteMessage(string $messageId): void
    {
        // delete by id across the relevant index
    }

    public function search(string $channelId, string $query, int $limit = 20): Collection
    {
        $hits = $this->client->index("chatom_{$channelId}")->search($query, ['limit' => $limit]);

        return collect($hits->getHits())->pluck('id');
    }
}
```

### Зарегистрируйте его в ChatManager

Зарегистрируйте драйвер под его типом и именем в методе `boot()` сервис-провайдера, затем
укажите на это имя в конфиге (или в переопределении панели):

```php
use Chatom\ChatManager;
use Illuminate\Contracts\Container\Container;

public function boot(): void
{
    $this->app->make(ChatManager::class)->extend(
        type: 'search',
        name: 'meilisearch',
        factory: static fn (Container $app): SearchDriver => $app->make(\App\Chat\Search\MeilisearchSearchDriver::class),
    );
}
```

```php
// config/chatom.php
'drivers' => [
    'search' => env('CHATOM_SEARCH', 'meilisearch'),
],
```

`extend()` принимает типы `broadcast | storage | push | search | presence`. Он
переопределяет любой встроенный драйвер с тем же именем и очищает закешированный
экземпляр, так что при следующем разрешении он пересоздаётся.

::: warning Конфиг означает то, что в нём написано
Разрешение неизвестного или незарегистрированного имени драйвера **падает сразу** с
понятным `InvalidArgumentException` (он перечисляет доступные драйверы), а не молча
откатывается на дефолт. Если вы задали `chatom.drivers.search = 'meilisearch'`, но ни разу
не вызвали `extend()`, первый поиск бросит исключение — сначала зарегистрируйте драйвер.
:::

## Переопределения на уровне панели (повтор)

[Панель](/ru/concepts/panels) несёт переопределения для каждого встраивания; всё, что не
задано, откатывается на глобальный конфиг. Релевантные для расширения настройки:

```php
public function panel(Panel $panel): Panel
{
    return $panel
        ->host(\App\Models\Workspace::class)        // embedding host model
        ->idStrategy('ulid')                         // per-panel key type
        ->tablePrefix('crm_chat')                    // own physical tables
        ->driver('search', 'meilisearch')            // broadcast|push|search|storage
        ->driver('broadcast', 'redis')
        ->policies(['message' => \App\Policies\CrmMessagePolicy::class])
        ->channelTypes(['support', 'direct'])        // restrict allowed types
        ->feature('attachments', false)              // toggle a feature flag
        ->pipes([\App\Chat\Pipes\RejectSpam::class]) // append a pipe
        ->setting('slow_mode', 10);                  // per-panel setting
}
```

В момент разрешения pipeline читает `driverOverride($kind) ?? global`, `pipelineOverride()`
панели (если задан) заменяет базовый список pipe, `extraPipes()` всегда добавляется, а
`settingValue()` опрашивается базовыми pipe — например, `EnforceRateLimit` предпочитает
настройку панели `slow_mode` параметру `slowModeSeconds` типа канала. Изоляция панелей
строгая: репозитории ограничивают выборку дискриминатором панели, поэтому межпанельных
чтений нет. См. [Панели](/ru/concepts/panels) для полной поверхности билдера и процесса
`chatom:make-panel` / `chatom:panel:migrations`.

## Seam агента / бота

chatom никогда не владеет «мозгами» бота. Ядро предоставляет **backend-агностичный seam**;
сами реализации агентов живут в адаптерном пакете
([мост botkit — отдельный пакет](#roadmap), не часть ядра).

Seam составляют два контракта:

```php
namespace Chatom\Contracts;

// Marks a Chatable participant as an agent (bot). The handler key routes the
// agent to its AgentHandler; the "brains" live in an adapter, never in core.
interface ChatAgent extends Chatable
{
    public function handlerKey(): string;
}

// Backend-agnostic seam that produces an agent's reply to an incoming message.
// Returns the reply body, or null to stay silent.
interface AgentHandler
{
    public function handle(SendMessageData $incoming, string $channelId): ?string;
}
```

Поскольку `ChatAgent` расширяет [`Chatable`](#strategii-identifikatorov-i-seam-chatable),
бот — полноправный участник: он отображается как member, может отправлять и получать и
подчиняется тем же грантам, что и любой другой актор. `handlerKey()` маршрутизирует агента
к его `AgentHandler`, чей `handle()` возвращает тело ответа (или `null`, чтобы промолчать).
Обработчик получает входящий `SendMessageData` и id канала, поэтому может ответить через
обычный путь `MessageService::send()`.

::: tip Где живёт мост
chatom хранит только контракты. Мост вроде **chatom-botkit** регистрирует bot-агентов
botkit как участников `Chatable` и поставляет реализации `AgentHandler` — он зависит и от
chatom, и от botkit, тогда как ядро никогда не зависит от botkit. Это сохраняет направление
зависимостей: доменное ядро остаётся свободным от любого конкретного фреймворка агентов.
:::

## Стратегии идентификаторов и seam Chatable {#strategii-identifikatorov-i-seam-chatable}

### Chatable

chatom никогда не владеет слоем идентичности. Любой участник — пользователь, бот, гость —
реализует `Chatable` на собственной модели потребителя (трейт `InteractsWithChatom` даёт
реализацию по умолчанию):

```php
namespace Chatom\Contracts;

interface Chatable
{
    public function getChatomId(): string|int;
    public function getChatomName(): string;
    public function getChatomAvatar(): ?string;
}
```

Для headless-установок, где chatom не владеет аутентификацией, действующий `Chatable`
производит `UserResolver`. `AuthUserResolver` по умолчанию возвращает аутентифицированного
пользователя guard, когда тот реализует `Chatable`, и ищет по id через настроенный
`chatom.user.model`. Чтобы подключить кастомный слой аутентификации, реализуйте контракт и
привяжите его через конфиг:

```php
namespace App\Chat;

use Chatom\Contracts\Chatable;
use Chatom\Contracts\UserResolver;
use Illuminate\Http\Request;

final readonly class ApiTokenUserResolver implements UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable
    {
        return $request->user(); // your model implements Chatable
    }

    public function resolveById(string|int $id): ?Chatable
    {
        return \App\Models\User::find($id);
    }
}
```

```php
// config/chatom.php
'user' => [
    'resolver' => \App\Chat\ApiTokenUserResolver::class, // env CHATOM_USER_RESOLVER
    'model' => \App\Models\User::class,                  // env CHATOM_USER_MODEL
],
```

Middleware `chatom.user` запускает resolver на каждый запрос; на защищённом маршруте
неразрешённый актор — это жёсткий `401`.

### Стратегии идентификаторов

Первичные ключи подключаемы через контракт `IdStrategy`, поэтому «uuid7 vs ulid vs bigint»
решается конфигом (`chatom.ids.default`, env `CHATOM_ID_STRATEGY`) — или на уровне панели
через `Panel::idStrategy()` — а не зашивается в миграции:

```php
namespace Chatom\Contracts;

use Illuminate\Database\Schema\Blueprint;

interface IdStrategy
{
    public function key(Blueprint $table, string $column = 'id'): void;
    public function reference(Blueprint $table, string $column, bool $nullable = false): void;
    public function actor(Blueprint $table, string $column, bool $nullable = false): void;
    public function cast(): string;

    /** @return class-string|null  Model concern (trait), or null for bigint. */
    public function modelConcern(): ?string;
}
```

Из коробки поставляются три стратегии:

| Ключ | Класс | Форма колонки | Model concern |
| --- | --- | --- | --- |
| `uuid7` (по умолчанию) | `Schema\Uuid7Ids` | первичный `uuid`, сортируемый по времени | `HasUuids` (генерирует UUIDv7 на Laravel 11/12) |
| `ulid` | `Schema\UlidIds` | первичный `ulid` (26-символьный Crockford base32) | `HasUlids` |
| `bigint` | `Schema\AutoIncrementIds` | `id()` автоинкремент; ссылки через `foreignId()` | нет |

Миграции никогда не зашивают типы колонок — они вызывают статические хелперы
`ChatomSchema` (`key()`, `reference()`, `actor()`, `panel()`, `extraData()`), которые
делегируют разрешённой стратегии. Колонки `actor()` **не несут внешнего ключа на уровне
БД**, потому что таблицей пользователей владеет потребляющее приложение.

Чтобы добавить стратегию (например, идентификаторы Snowflake), реализуйте `IdStrategy` и
зарегистрируйте её в карте конфига:

```php
// config/chatom.php
'ids' => [
    'default' => env('CHATOM_ID_STRATEGY', 'uuid7'),
    'strategies' => [
        'uuid7' => \Chatom\Schema\Uuid7Ids::class,
        'ulid' => \Chatom\Schema\UlidIds::class,
        'bigint' => \Chatom\Schema\AutoIncrementIds::class,
        'snowflake' => \App\Chat\Schema\SnowflakeIds::class, // ← your strategy
    ],
],
```

Стратегии разрешаются из контейнера по своему ключу конфига, поэтому они могут объявлять
собственные зависимости. Неизвестный ключ падает сразу с `InvalidArgumentException`,
перечисляющим доступные стратегии.

::: warning Совместимость стратегий проходит через весь код
Любой pipe, репозиторий или сервис, который вы добавляете, должен работать под **всеми**
настроенными стратегиями идентификаторов. Например, детерминированный id для DM по
замыслу только uuid. Если сомневаетесь — прогоняйте тесты против каждой стратегии (см.
ниже).
:::

## Тестирование пакета

chatom — это Laravel-**пакет**, а не приложение, поэтому тесты идут через **Orchestra
Testbench** с **Pest 4** — без `php artisan`. Значения по умолчанию намеренно без
зависимостей: **SQLite in-memory** для базы данных, **Null-драйверы** для заменяемой
инфраструктуры (без реальных Redis/S3/broadcast).

### Тест-кейс и подключение

Базовый `TestCase` регистрирует `ChatomServiceProvider` и настраивает подключение
`testing`, которое **управляется env**: SQLite in-memory по умолчанию и реальное
подключение к Postgres, когда присутствует `DB_CONNECTION=pgsql` (CI-задача Postgres).
Путь Postgres защищён — он отказывается запускать набор `RefreshDatabase`, если имя базы не
заканчивается на `_test`:

```php
private function databaseConnection(): array
{
    if (env('DB_CONNECTION') !== 'pgsql') {
        return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    }

    $database = (string) env('DB_DATABASE', 'chatom_test');

    if (! str_ends_with($database, '_test')) {
        throw new RuntimeException(
            "Refusing to run tests against Postgres database [{$database}]: its name must end with _test.",
        );
    }

    return [
        'driver' => 'pgsql',
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => (int) env('DB_PORT', 5432),
        'database' => $database,
        // username/password/charset from DB_* env ...
    ];
}
```

Набор разбит на три тест-сьюта Pest — `Unit`, `Feature` и `Arch` — и запускается с
включёнными `executionOrder="random"`, `failOnWarning` и `failOnRisky`. Сьют `Arch`
охраняет границы слоёв; не ослабляйте эти инварианты.

### Запуск набора

::: code-group

```bash [Default (SQLite, Null drivers)]
composer test                 # vendor/bin/pest — all suites
composer test:unit            # --testsuite=Unit
composer test:feature         # --testsuite=Feature
composer test:arch            # --testsuite=Arch
composer test:types           # type coverage (--min=98)
```

```bash [Against Postgres]
# Point the env at a *_test database; the TestCase switches to pgsql.
DB_CONNECTION=pgsql \
DB_DATABASE=chatom_test \
DB_HOST=127.0.0.1 DB_PORT=5432 \
DB_USERNAME=postgres DB_PASSWORD=secret \
  vendor/bin/pest
```

```bash [Quality gates]
composer lint:check           # Pint
composer analyse              # PHPStan / Larastan (level 6)
composer refactor:check       # Rector (dry-run)
```

:::

### Тестирование ваших расширений

Для собственных pipe, драйверов, resolver-ов и стратегий идентификаторов зеркальте
слоистость пакета:

- **Pipe** — юнит-тестируйте против заглушенного `SendMessageData` и замыкания `$next`;
  проверяйте, что он вызывает `$next` на happy path и бросает `MessageRejectedException`,
  когда должен отклонить.
- **Драйверы** — юнит-тестируйте методы контракта напрямую; в feature-тестах держите
  значения по умолчанию на **Null-драйверах**, чтобы не задействовать реальный транспорт.
  Регистрируйте fake через `ChatManager::extend()`, когда нужно проверить разведение
  эффектов.
- **Стратегии идентификаторов** — feature-тестируйте под каждой настроенной стратегией;
  несовпадения типов (например, запись строкового id в колонку bigint) — это ровно тот
  класс багов, который пропускает тест на одной стратегии.

::: tip Обходные пути — это запах
Если тесту приходится принудительно ставить `broadcast = 'null'`, проставлять timestamp
перед пагинацией или обходить `final`-класс через брата, относитесь к обходному пути как к
красному флагу реального дефекта, а не как к тестовой обвязке — именно там прятались самые
трудные баги этого пакета.
:::

## Рычаги масштабирования и граница SaaS

Ядро остаётся **self-hostable на PostgreSQL**. Более тяжёлый масштаб — это opt-in рычаг
или заменённая реализация, а не патч ядра:

- **Opt-in рычаги масштаба** (улучшения ядра, позже): декларативное партиционирование
  PostgreSQL для `messages`; broadcast / announcement каналы без строк на каждого
  участника.
- **Реальный push-драйвер** (FCM / APNs) — сегодня поставляемый `PushDriver` — это Null.
- **Изоляция на уровне панели** уже позволяет высоконагруженному встраиванию
  масштабироваться независимо со своими таблицами и драйверами.

### Граница SaaS ChatomIo

Размещённый SaaS (**ChatomIo**) заменяет реализации **без патча ядра** — это самая
наглядная демонстрация seam-ов с этой страницы. Вне области ядра он добавляет слоями
репозиторий сообщений ScyllaDB, поиск Manticore, WebSocket-транспорт RoadRunner,
размещённый push-шлюз, UI для повторного воспроизведения вебхуков, AI-модерацию / саммари и
мультитенантную control plane с биллингом. Каждое из этого — драйвер, привязка репозитория
или кастомный pipe — ровно те точки расширения, что задокументированы выше.

## Roadmap

О том, что запланировано против того, что есть сегодня — UI / View SDK, мост
**chatom-botkit**, регистрирующий агентов botkit как участников `Chatable`, threads v2,
опросы и рычаги масштабирования выше — см.
[ROADMAP](https://github.com/axioma-studio/chatom/blob/main/ROADMAP.md).

## См. также

- [Панели (встраиваемые модули)](/ru/concepts/panels) — полная поверхность переопределений на уровне панели
- [Справочник драйверов](/ru/reference/drivers) — каждый контракт драйвера и встроенные реализации
- [Вебхуки и outbox](/ru/realtime/webhooks) — внутреннее устройство доставки at-least-once
- [Справочник REST API](/ru/reference/rest-api) — DTO, эндпоинты и контракт ошибок
- [События и консольные команды](/ru/reference/events-and-commands) — доменные события и CLI
