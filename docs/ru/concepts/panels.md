---
title: Панели (встраиваемые модули)
description: Панель — это самодостаточный встраиваемый чат-модуль со своей картой таблиц, картой моделей, стратегией id, фича-флагами, типом канала и собственными переопределениями политики, конвейера, драйверов, настроек и набора типов каналов. Тот самый дифференциатор, который позволяет одному приложению размещать множество независимых чатов.
outline: [2, 3]
---

# Панели (встраиваемые модули)

**Панель** — это единица встраивания и изоляции в chatom: одно приложение может размещать множество независимых чатов — обсуждение задачи в CRM, входящие поддержки, ленту сообщества — каждый со своими таблицами, моделями, стратегией id, набором возможностей и поведением, без форка пакета. Панель целиком описывается небольшим классом-провайдером, который вы регистрируете в конфиге; всё остальное chatom делает сам (разрешение таблиц, генерация миграций, panel-aware модели, переопределения политики/драйвера/конвейера).

::: tip Две оси
**Панель** — это ось *хранения / изоляции* (где живут данные чата и какие возможности существуют). **Тип канала** — это ось *поведения* (кому что разрешено внутри канала — см. [Участники, роли и гранты](./members-and-grants)). Они строго раздельны: панель выбирает тип канала по умолчанию, но конфигурируются эти две вещи независимо.
:::

## Почему панели — это дифференциатор

Большинство чат-пакетов дают вам один чат. chatom даёт **реестр панелей**, каждая из которых — полностью изолированный чат-домен, разделяющий одно и то же протестированное ядро. Это значит:

- **Встраивайте много чатов в одно приложение** — сообщения, участники и каналы каждого модуля живут раздельно (собственные таблицы или общий дискриминатор), так что они масштабируются и осмысливаются независимо.
- **Хранилище на уровне панели** — панель может выбрать собственные префиксованные таблицы (`crm_chat_*`) со своей стратегией ключей `uuid7 | ulid | bigint` или разделять общую схему `chatom_*`.
- **Поведение на уровне панели** — фича-флаги, политику авторизации, весь конвейер отправки, инфраструктурные драйверы, набор типов каналов и произвольные настройки можно переопределить, с откатом к глобальному конфигу для всего, что вы не трогаете.
- **Без патчинга ядра** — каждое переопределение — это декларативные данные на value-объекте `Panel`; ядро их читает.

Каждая установка поставляется с одной уже зарегистрированной панелью — встроенной панелью **`default`** — так что chatom работает из коробки. Панели вы добавляете, только когда нужен второй, изолированный чат.

## Анатомия панели

Панель — это подкласс [`ChatPanelProvider`](#the-provider), который настраивает текучий value-объект [`Panel`](#the-panel-value-object). FQCN провайдера попадает в `config('chatom.panels')`; на старте `PanelRegistry` разрешает каждый провайдер в `Panel` с ключом по id.

```php
// app/Chatom/Panels/CrmTasksChatPanel.php
namespace App\Chatom\Panels;

use Chatom\Panels\ChatPanelProvider;
use Chatom\Panels\Panel;

final class CrmTasksChatPanel extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('crm_tasks')                       // unique registry key
            ->host(\App\Models\Task::class)          // the model this chat embeds into
            ->tablePrefix('crm_chat')                // own tables: crm_chat_channels, ...
            ->idStrategy('ulid')                     // uuid7 | ulid | bigint for this panel
            ->channelType('messaging')               // default channel type
            ->models([
                'channels' => \App\Chatom\Models\CrmTasksChannel::class,
                'messages' => \App\Chatom\Models\CrmTasksMessage::class,
                // ...one concrete model per entity
            ])
            ->feature('attachments', false);         // off for this panel
    }
}
```

```php
// config/chatom.php
'panels' => [
    App\Chatom\Panels\CrmTasksChatPanel::class,
],

'default_panel' => Chatom\Panels\DefaultChatPanel::class,
```

`default_panel` регистрируется **первым**, поэтому явная панель может переопределить id `default`, если захочет. Неизвестные id панелей бросают `UnknownPanelException`.

### Провайдер {#the-provider}

`Chatom\Panels\ChatPanelProvider` — базовый класс, который вы расширяете. Один метод обязателен; четыре хука опциональны.

| Метод | Обязателен | Назначение |
| --- | --- | --- |
| `panel(Panel $panel): Panel` | да | Настроить текучую панель (задать её id и переопределения). |
| `resolve(): Panel` | — | Строит панель из свежего билдера (вызывается реестром). |
| `fillMessage(SendMessageData $data): array` | нет (хук) | Дополнительные атрибуты для **сохранения** на исходящем сообщении. По умолчанию no-op. |
| `presentMessage(Message $message): array` | нет (хук) | Дополнительные атрибуты для **отдачи** при представлении сообщения. По умолчанию no-op. |
| `pipes(): array` | нет (хук) | Дополнительные классы `MessagePipe` для добавления в конвейер отправки. По умолчанию no-op. |
| `booted(Panel $panel): void` | нет (хук) | Выполняется после регистрации панели. По умолчанию no-op. |

::: warning Статус подключения хуков
Кастомизация конвейера, которую вы настраиваете **на самой `Panel`** — `pipes()` (дополнительные пайпы) и `pipeline()` (полная замена) — полностью подключена и потребляется `SendMessagePipeline` (см. [Переопределения на уровне панели](#per-panel-overrides)). Соответствующая точка приёма `presentMessage()` существует на уровне API: `MessageResource::withPanelExtras()` сливает дополнения под ключом `extra`. На момент написания хуки *уровня провайдера* `fillMessage()`, `presentMessage()`, `provider::pipes()` и `booted()` объявлены как точки расширения, но **пока не вызываются ядром** — они задают контракт, на который нацелится будущее подключение (и ваш собственный код-потребитель). Для изменений конвейера, которые должны действовать уже сегодня, предпочитайте методы уровня `Panel`: `pipes()`/`pipeline()`.
:::

### Value-объект Panel {#the-panel-value-object}

`Chatom\Panels\Panel` — текучий **изменяемый** билдер в стиле Filament. Он несёт только то, что панель переопределяет; каждое незаданное значение откатывается к глобальному конфигу `chatom.*`. Конфигурационные методы возвращают `$this`:

| Метод | Задаёт | Откатывается к |
| --- | --- | --- |
| `id(string)` | ключ реестра | — |
| `host(string)` | FQCN host-модели встраивания | `null` |
| `participants(string)` / `withoutParticipants()` | модель участника / отключение участников | модель пользователя приложения / включено |
| `channelType(string)` | ключ типа канала по умолчанию | `messaging` |
| `idStrategy(string)` | `uuid7\|ulid\|bigint` | `config('chatom.ids.default')` |
| `tablePrefix(string)` | префикс собственных таблиц | `null` (общая схема) |
| `tables(array)` | явная карта сущность → таблица | префикс, затем `chatom.table_names.*` |
| `models(array)` | карта сущность → класс модели | `chatom.models.*` |
| `policies(array)` | `channel\|message` → класс политики | политики по умолчанию |
| `driver(string,string)` / `drivers(array)` | вид → имя драйвера | `chatom.drivers.*` |
| `channelTypes(array)` | разрешённые ключи типов каналов | все зарегистрированные типы |
| `features(array)` / `feature(string,bool)` | переопределения фича-флагов | значения по умолчанию для каждой возможности |
| `pipes(array)` | дополнительные пайпы конвейера отправки | ничего не добавляется |
| `pipeline(array)` | полная замена базового конвейера | `chatom.pipeline.send_message` |
| `setting(string,mixed)` / `settings(array)` | произвольные настройки панели | конфиг `chatom.*` |
| `resource(string)` | класс Filament-ресурса | `null` |

Соответствующие методы-запросы (`table()`, `model()`, `policyFor()`, `driverOverride()`, `allowedChannelTypes()`, `idStrategyKey()`, `featureEnabled()`, `settingValue()`, `hasOwnTables()`, …) — это то, что ядро вызывает во время выполнения. Напрямую вы их обычно не вызываете — это делают сервисы, репозитории, конвейер и генератор миграций.

## Карта таблиц и ось хранения

Каждая сущность (`channels`, `members`, `messages`, `reactions`, `attachments`, `pins`, `mentions`) разрешается в физическую таблицу через `Panel::table($base)`, который применяет такой приоритет:

1. **Явная карта** — `tables(['messages' => 'crm_messages'])` побеждает.
2. **Префикс** — `tablePrefix('crm_chat')` даёт `crm_chat_{base}` (например, `crm_chat_messages`).
3. **Глобальное значение по умолчанию** — `config("chatom.table_names.{$base}")`, то есть общая таблица `chatom_*`.

Считается, что панель **владеет своими таблицами** (`hasOwnTables()` истинно), когда у неё есть префикс или явная карта таблиц. Иначе она пишет в общую схему панели по умолчанию.

### Гибридное хранилище: по умолчанию общее, собственные таблицы — по выбору

В этом суть оси хранения:

::: code-group

```php [Shared schema (default)]
// No prefix, no table map → writes to the shipped chatom_* tables.
// Rows are kept apart by a `panel` discriminator column on channels & messages.
$panel
    ->id('community')
    ->channelType('messaging');
// channels  -> chatom_channels (panel = 'community')
// messages  -> chatom_messages (panel = 'community')
```

```php [Own tables (opt-in)]
// A prefix (or explicit map) → fully separate physical tables.
$panel
    ->id('crm_tasks')
    ->tablePrefix('crm_chat')
    ->idStrategy('ulid');
// channels  -> crm_chat_channels
// messages  -> crm_chat_messages
```

:::

Общая схема несёт строковый столбец `panel` (значение по умолчанию `'default'`, индексированный, плюс составные индексы `['panel', 'type']` и `['panel', 'last_message_at']` на каналах), так что множество панелей сосуществуют в одном наборе таблиц. Панелям с **собственными таблицами** дискриминатор для разделения не нужен — это делает граница таблицы — но столбец всё равно присутствует ради единообразия схемы.

::: tip Когда использовать таблицы на уровне панели (а когда нет)
**Используйте общую схему `chatom_*` (без префикса), когда:**
- панель использует ту же стратегию id `uuid7`, что и остальная ваша установка;
- объёмы умеренные и вы хотите простейшую настройку (ноль лишних миграций);
- вас устраивает дискриминатор `panel`, разделяющий строки.

**Тянитесь к собственным (префиксованным) таблицам, когда:**
- панели нужна **другая стратегия id** (например, `bigint` или `ulid`, тогда как по умолчанию `uuid7`) — тип id это физическое решение на уровне таблицы;
- вам нужны **независимое масштабирование / хранение / индексация**, отдельные бэкапы или возможность выбросить весь модуль, удалив его таблицы;
- другой **набор возможностей** меняет, какие таблицы существуют (панель без участников или без вложений);
- правила комплаенса или мультиарендности требуют физического разделения данных модуля.

Собственные таблицы обходятся в одну сгенерированную миграцию на панель (плюс ваши собственные последующие миграции для кастомных столбцов). Общая схема не стоит ничего дополнительно, но связывает модуль с типом ключа и набором таблиц по умолчанию.
:::

## Карта моделей и panel-aware модели

`Panel::model($entity)` разрешает ключ сущности в класс модели — карта `models()` панели побеждает, иначе `config("chatom.models.{$entity}")`.

Панель с **собственными (префиксованными) таблицами обязана использовать конкретные модели на уровне панели**, а не поставляемые базовые модели. Базовая модель (`Chatom\Models\*`) разрешает свою таблицу из общего конфига; тогда отложенное задание, бродкаст или регидратация Scout указали бы на неверную таблицу. Решение — тонкий конкретный подкласс, который объявляет, к какой панели и сущности относится, через трейт `HasChatomPanel`:

```php
// app/Chatom/Models/CrmTasksMessage.php (generated by chatom:make-panel)
namespace App\Chatom\Models;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Messages\Message;

final class CrmTasksMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm_tasks';
    protected string $chatomEntity = 'messages';
}
```

`HasChatomPanel::getTable()` затем разрешается в `app(PanelRegistry)->get('crm_tasks')->table('messages')` (например, `crm_chat_messages`), а стратегия ключей берётся из той же панели — никакого подводного камня с рантайм-`$table`. Сюда же добавляйте свои кастомные касты, скоупы и аксессоры. Когда `$chatomPanel` пуст, трейт инертен, и поведение откатывается к разрешению через панель по умолчанию.

## Стратегия id (uuid7 / ulid / bigint)

Каждая панель выбирает, как типизированы её первичные ключи и ссылки, через `idStrategy()` (по умолчанию `config('chatom.ids.default')`, обычно `uuid7`). Ключ определяет и типы столбцов миграции, и трейт модели:

| Стратегия | Столбец ключа | Ссылки / акторы | Eloquent-каст | Трейт модели |
| --- | --- | --- | --- | --- |
| `uuid7` | `uuid` первичный | `uuid` (индексированный) | `string` | `HasUuids` (Laravel 11/12 выдаёт упорядоченные UUIDv7) |
| `ulid` | `ulid` первичный | `ulid` (индексированный) | `string` | `HasUlids` |
| `bigint` | `id` авто-инкремент | `foreignId` (unsigned bigint) | `integer` | — (нет) |

Карта ключ → реализация лежит в `config('chatom.ids.strategies')` и разрешается `IdStrategyResolver`; неизвестный ключ падает громко со списком доступных стратегий.

::: warning Прямым (1:1) каналам нужен uuid-ключ
`Chatom::channels()->direct()` выводит детерминированный, идемпотентный id канала из UUIDv5-хеша отсортированной пары участников, поэтому ему нужен столбец-ключ uuid. На панели, чья стратегия id — `bigint` или `ulid`, `direct()` бросает `DirectChannelsUnsupportedException`. Панель по умолчанию использует `uuid7`, так что прямые каналы работают там из коробки.
:::

## Фича-флаги

`Panel::featureEnabled($name)` решает, включена ли опциональная возможность для панели. Явное переопределение (`feature('attachments', false)` / `features([...])`) всегда побеждает; иначе применяются эти значения по умолчанию:

| Возможность | По умолчанию | Эффект, когда выключена |
| --- | --- | --- |
| `participants` | включена (задаётся через `participants()` / `withoutParticipants()`) | нет таблицы `members`; панель без участников |
| `reactions` | вкл | нет таблицы `reactions` |
| `attachments` | вкл | нет таблицы `attachments` |
| `pins` | вкл | нет таблицы `pins` |
| `reads` | вкл | поведение состояния прочтения отключено |
| `extra_data` | вкл | нет столбца `extra_data` jsonb на каналах/сообщениях |
| `threads` | выкл | — |
| `mixed_participants` | выкл | — |

Фича-флаги не только поведенческие — они формируют схему. `PanelTablesBuilder` создаёт таблицы `members`, `reactions`, `attachments` и `pins`, только когда их флаг включён (`channels`, `messages` и `mentions` присутствуют всегда), и добавляет столбец `extra_data`, только когда `extra_data` включён для панели. Поэтому отключение возможности **до** генерации миграции панели полностью удаляет соответствующие таблицы/столбцы.

## Тип канала и хуки fill/present

`channelType()` задаёт **тип канала по умолчанию** для панели (`messaging`, если не изменён); он выбирает поведенческие гранты, применяемые внутри каналов этой панели. См. [Участники, роли и гранты](./members-and-grants) о том, чем управляет тип канала.

Хуки провайдера `fillMessage()` / `presentMessage()` — задуманный seam для атрибутов сообщения, специфичных для панели: `fillMessage()` возвращает дополнительные атрибуты для сохранения при отправке, `presentMessage()` возвращает дополнительные атрибуты для отдачи при рендеринге. На стороне API `MessageResource::withPanelExtras($extras)` сливает любые дополнения под ключом `extra` ответа, сохраняя ядро panel-agnostic. (См. предупреждение о статусе подключения выше о том, что работает сегодня.)

## Переопределения на уровне панели {#per-panel-overrides}

Помимо хранения, панель может переопределить почти каждый поведенческий seam. Каждое переопределение следует одному и тому же правилу **переопределение панели ?? глобальное**: задайте на панели или унаследуйте сконфигурированное значение по умолчанию. Всё нижеперечисленное читается реальными потребителями:

### Переопределение политики

`policies(['channel' => CrmChannelPolicy::class, 'message' => CrmMessagePolicy::class])` подменяет политику авторизации для каналов и/или сообщений этой панели — кастомная логика поверх грантов типа канала. Класс переопределения **обязан расширять** соответствующую политику по умолчанию (`ChannelPolicy` / `MessagePolicy`), иначе `PanelPolicyResolver` бросает `InvalidArgumentException` на этапе разрешения, а не падает позже. Дискриминатор `panel` модели выбирает, политика какой панели применяется; неизвестный/отсутствующий откатывается к политике по умолчанию.

```php
$panel->policies([
    'message' => \App\Chatom\Policies\CrmMessagePolicy::class,
]);
```

### Полная замена конвейера (и дополнительные пайпы)

Конвейер отправки для сообщения собирается на каждую отправку так:

```
base pipes  ( panel->pipelineOverride()  ??  config('chatom.pipeline.send_message') )
  + channel-type extra pipes
  + panel extra pipes  ( panel->extraPipes() )
```

- `pipeline([...])` **заменяет** глобальный базовый конвейер для панели.
- `pipes([...])` **добавляет** дополнительные классы `MessagePipe` сверху.

Таким образом панель расширяет или переписывает шаги отправки ядра без патчинга пакета. Весь конвейер выполняется внутри одной транзакции БД; пайпы до `PersistMessage` могут отклонить (авторизация, rate limit, превышение размера вложения), пайпы после него — это побочные эффекты после коммита.

```php
$panel
    ->pipeline([                       // replace the base steps
        \App\Chatom\Pipes\NormalizeBody::class,
        \Chatom\Pipeline\Pipes\PersistMessage::class,
    ])
    ->pipes([                          // append on top
        \App\Chatom\Pipes\StampTaskId::class,
    ]);
```

### Переопределения драйверов

`driver($kind, $name)` / `drivers([...])` направляют панель на другой инфраструктурный драйвер (`broadcast`, `push`, `search`, `storage`) вместо сконфигурированного по умолчанию. Подключено сегодня:

| Вид | Потребляется | Эффект |
| --- | --- | --- |
| `broadcast` | пайп `BroadcastMessage` + `BroadcastDomainEvents` | эта панель рассылает через названный broadcast-драйвер |
| `push` | пайп `NotifyOfflineMembers` | офлайн-уведомления используют названный push-драйвер |
| `storage` | `AttachmentService` | вложения хранятся через названный storage-драйвер (пути неймспейсятся по панели) |
| `search` | `SearchService` | читается там, где сконфигурирован search-драйвер; инертно с Null search-драйвером |

См. [Справочник по драйверам](/ru/reference/drivers) о контрактах драйверов и поставляемых реализациях.

```php
$panel->drivers([
    'broadcast' => 'redis',
    'push' => 'null',
]);
```

### Переопределение настроек

`setting($key, $value)` / `settings([...])` несут произвольные значения на уровне панели. `Panel::settingValue($key, $default)` разрешает сначала значение панели, затем `config("chatom.{$key}")`, затем значение по умолчанию. Пример: `EnforceRateLimit` читает `settingValue('slow_mode')`, чтобы переопределить секунды slow-mode типа канала для панели.

```php
$panel->setting('slow_mode', 10); // 10s slow-mode for this panel
```

### Набор типов каналов

`channelTypes(['support', 'broadcast'])` ограничивает, какие типы каналов эта панель может создавать; `ChannelService::create()` отклоняет любой другой тип для этой панели (`InvalidChannelTypeException`). Незаданное (`null`) разрешает каждый зарегистрированный тип. Внутренний тип `direct` — исключение: `direct()` — это собственный выделенный API.

## Скаффолдинг панели: полный поток

Три команды и одна правка конфига проводят вас от нуля до живых таблиц на уровне панели.

### 1. Сгенерируйте провайдер и модели

```bash
php artisan chatom:make-panel crm_tasks \
  --host="App\Models\Task" \
  --prefix=crm_chat \
  --id=ulid
```

| Опция | Эффект |
| --- | --- |
| `name` (arg) | id панели, в snake/kebab-кейсе (например, `crm_tasks`) |
| `--host=MODEL` | host-модель, в которую встраивается чат → `->host(...)` |
| `--prefix=PREFIX` | префикс таблиц (по умолчанию `<name>_chat`) |
| `--no-participants` | панель без участников — пропускает модель members и таблицу members |
| `--id=STRATEGY` | `uuid7\|ulid\|bigint` (по умолчанию `chatom.ids.default`) |
| `--force` | перезаписать существующие файлы |

Это записывает провайдер `…ChatPanel` в `app/Chatom/Panels/` и конкретную модель на каждую сущность в `app/Chatom/Models/` (каждая использует `HasChatomPanel`). Команда намеренно **не** трогает конфиг и не генерирует миграции — это явные следующие шаги, которые она печатает. Модели `channels`/`messages`/`mentions` генерируются всегда; `reactions`/`attachments`/`pins` следуют значениям возможностей по умолчанию (вкл); `members` пропускается при `--no-participants`.

### 2. Зарегистрируйте провайдер

Добавьте напечатанный FQCN в `config/chatom.php`:

```php
'panels' => [
    App\Chatom\Panels\CrmTasksChatPanel::class,
],
```

### 3. Отредактируйте провайдер

Настройте фича-флаги, карты таблиц/моделей, стратегию id, переопределения политики/драйвера/настроек и хуки fill/present. Это ваш файл — chatom никогда его не перегенерирует.

### 4. Сгенерируйте миграцию на уровне панели

```bash
php artisan chatom:panel:migrations crm_tasks
```

Это разрешает **зарегистрированную** панель из реестра и выдаёт настоящую миграцию с временной меткой в `config('chatom.migrations.path')` (или `database/migrations`, когда null). Сгенерированный файл намеренно тонкий и git-видимый — во время миграции он разрешает панель и делегирует определения столбцов `PanelTablesBuilder`, так что он никогда не разойдётся с общей схемой:

```php
return new class extends Migration
{
    public function up(): void
    {
        (new PanelTablesBuilder)->createAll(
            app(PanelRegistry::class)->get('crm_tasks'),
        );
    }

    public function down(): void
    {
        (new PanelTablesBuilder)->dropAll(
            app(PanelRegistry::class)->get('crm_tasks'),
        );
    }
};
```

::: warning Нет миграции для панели с общей схемой
`chatom:panel:migrations` отклоняет панель без префикса в стиле default — она пишет в поставляемую схему `chatom_*` и не нуждается в сгенерированном файле. Сначала задайте ей `tablePrefix()` или карту `tables()`. Команда также отказывается перезаписывать существующую миграцию, если вы не передадите `--force`. Неизвестный id панели отклоняется с подсказкой сначала зарегистрировать её провайдер.
:::

### 5. Запустите миграции и добавьте свои кастомные столбцы

```bash
php artisan migrate
```

::: tip Кастомные столбцы живут в ваших собственных последующих миграциях — не в определении панели
`PanelTablesBuilder` строит **только** базовые таблицы на уровне панели. Кастомные доменные столбцы (например, `task_id` на сообщениях, `priority` на каналах) — намеренно **ваша** задача: добавьте их в своей собственной последующей миграции против таблиц панели и проявите их на ваших моделях уровня панели (касты/аксессоры) и через хуки `fillMessage()` / `presentMessage()`. Сгенерированная миграция остаётся канонической и без дрейфа; **эволюция** схемы — отдельная забота, решаемая версионированными дельта-миграциями, а никогда — перегенерацией файла панели.
:::

```php
// database/migrations/2026_06_30_000000_add_task_id_to_crm_chat_messages.php
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_chat_messages', function (Blueprint $table): void {
            $table->ulid('task_id')->nullable()->index();
        });
    }
};
```

## Использование панели во время выполнения

Большинство вызовов сервисов и DTO принимают `?string $panel` (по умолчанию `'default'`). Передайте id вашей панели, чтобы маршрутизировать операцию через таблицы, модели, политику, драйверы и конвейер этой панели:

```php
use Chatom\Data\Channels\CreateChannelData;
use Chatom\Data\Messages\SendMessageData;

$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'messaging',
    createdBy: $user->getChatomId(),
    panel: 'crm_tasks',
    name: 'Task #4711',
));

Chatom::messages()->send(new SendMessageData(
    channelId: $channel->id,
    sender: $user,
    body: 'On it.',
    panel: 'crm_tasks',
));
```

Разрешайте объект панели или сам реестр напрямую, когда нужно осмотреть конфигурацию:

```php
$panel = Chatom::panel('crm_tasks');     // throws UnknownPanelException if unknown
$panel->table('messages');               // "crm_chat_messages"
$panel->idStrategyKey();                 // "ulid"
$panel->featureEnabled('attachments');   // false

Chatom::panels()->all();                 // ['default' => Panel, 'crm_tasks' => Panel]
Chatom::registerPanel(new MyPanelProvider); // register at runtime
```

## Панель по умолчанию

`Chatom\Panels\DefaultChatPanel` поставляется и регистрируется на каждой установке:

```php
final class DefaultChatPanel extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('default')
            ->channelType('messaging');
    }
}
```

Она использует общие таблицы `chatom_*` (без префикса), модель пользователя приложения как участников, глобальную стратегию id `uuid7` и все возможности включёнными — так что ядро работает из коробки. Панели вы добавляете, только когда нужен второй, изолированный чат. Подмените саму панель по умолчанию через `config('chatom.default_panel')`.

## См. также

- [Каналы и сообщения](./channels-and-messages) — сущности, которые хранит панель.
- [Участники, роли и гранты](./members-and-grants) — ось поведения типа канала.
- [Справочник по драйверам](/ru/reference/drivers) — контракты broadcast/storage/search/push, которые панель может переопределить.
- [События и консольные команды](/ru/reference/events-and-commands) — `chatom:make-panel` и `chatom:panel:migrations` в справочнике команд.
