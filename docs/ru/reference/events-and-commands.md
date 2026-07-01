---
title: События и консольные команды
---

# События и консольные команды

chatom выпускает типизированное PHP **доменное событие** на каждую значимую мутацию и поставляет пять **artisan-команд** для установки, генерации панелей и outbox вебхуков. Эта страница — исчерпывающий справочник по обоим: каждое событие с его полезной нагрузкой и семантикой срабатывания, как слушать, enum событий вебхуков, а также сигнатура и опции каждой команды — всё подкреплено исходным кодом пакета.

## Доменные события

Доменные события — это простые, `final`, неизменяемые объекты-значения в `Chatom\Events\*`. Они используют диспетчер событий Laravel, но **не** реализуют `ShouldBroadcast` — chatom никогда не связывает свои факты с транспортом. Вместо этого подписчик [`BroadcastDomainEvents`](#realtime-fan-out) транслирует подмножество из них в realtime-пейлоады, а конвейер отправки сам владеет броадкастом `message.created`. См. [Realtime-броадкастинг](/ru/realtime/broadcasting).

Существует два вида событий:

- **Отменяемые (Cancellable)** — срабатывают *перед* работой, через `Event::until`. Слушатель, вернувший `false`, накладывает вето на операцию. Такое событие ровно одно: [`MessageSending`](#messagesending-cancellable).
- **Факт (Fact)** — срабатывает *после* работы, объявляя о чём-то, что уже произошло. Факты никогда не отменяемы; возврат значения из слушателя факта ничего не делает.

::: tip Семантика after-commit
Факты уровня сервиса диспетчеризуются **после** того, как транзакция базы данных сервиса зафиксирована (работа со строкой мутации выполняется внутри `DB::transaction(...)`, а вызов `dispatch(...)` происходит уже после). Realtime-подписчик [`BroadcastDomainEvents`](#realtime-fan-out) дополнительно оборачивает свой fan-out в `DB::afterCommit` для безопасности, поэтому он никогда не транслирует мутацию, которую охватывающая (потребительская) транзакция позже откатит. С драйвером броадкаста `null` fan-out проходит молча.
:::

### Идемпотентное срабатывание / только при изменении

Несколько фактов срабатывают **только когда состояние действительно изменилось**, поэтому слушатели никогда не видят ложных событий:

| Событие | Срабатывает только когда |
| --- | --- |
| `MessagesRead` | курсор прочтения действительно продвинулся (повторное чтение той же позиции проходит молча) |
| `ReactionAdded` | была создана новая строка реакции (повторное добавление того же эмодзи возвращает существующую строку, события нет) |
| `ReactionRemoved` | строка реакции была действительно удалена |
| `MessagePinned` | была создана новая строка закрепления (повторное закрепление возвращает существующий пин, события нет) |
| `MessageUnpinned` | строка закрепления была действительно удалена |
| `PresenceChanged` | онлайн-состояние сменилось (offline→online на heartbeat, online→offline при mark-offline) |

### События сообщений

| Событие | Вид | Полезная нагрузка конструктора | Когда срабатывает |
| --- | --- | --- | --- |
| `MessageSending` | **Отменяемое** | `SendMessageData $data` | Перед запуском конвейера отправки. `Message` ещё не существует. Слушатель, вернувший `false`, прерывает отправку. |
| `MessageSent` | Факт | `Message $message`, `SendMessageData $data` | После того, как сообщение сохранено и полный конвейер отработал. Канонический хук для слушателей побочных эффектов (агенты, интеграции). |
| `MessageEdited` | Факт | `Message $message` | После сохранения правки (проставлен `edited_at`). Исходное тело **не** сохраняется в ядре — только `edited_at` отмечает изменение. |
| `MessageDeleted` | Факт | `Message $message`, `Chatable $actor`, `DeleteScope $scope` | После мягкого удаления. `$scope` (`Self` против `Everyone`) позволяет слушателям разослать удаление нужной аудитории. |

Полное пространство имён: `Chatom\Events\Messages\*`.

#### `MessageSending` (отменяемое) {#messagesending-cancellable}

Это единственная точка вето в пакете. `MessageService::send()` прогоняет его через `Event::until`, который останавливается на первом не-`null` ответе слушателя; `false` отменяет отправку и поднимает `MessageRejectedException` (`422`, код `message_rejected`):

```php
use Chatom\Events\Messages\MessageSending;
use Illuminate\Support\Facades\Event;

Event::listen(function (MessageSending $event): ?bool {
    // $event->data is the immutable SendMessageData command — no Message yet.
    if (str_contains($event->data->body, 'forbidden phrase')) {
        return false; // veto: send() throws MessageRejectedException(reason: 'cancelled')
    }

    return null; // returning null (or nothing) lets the send proceed
});
```

::: warning Вето против конвейера
`MessageSending` — это лёгкий аварийный выход для отклонения сообщения **без** написания собственного пайпа. Для более богатых правил (rate limits, фильтры контента, валидация вложений) предпочтительнее [message pipe](/ru/reference/rest-api) — пайпы конвейера `AuthorizeSender`, `ApplyContentFilters`, `EnforceRateLimit` и `ValidateAttachments` уже покрывают типичные случаи и могут бросать собственные типизированные исключения.
:::

#### `MessageSent` (факт)

```php
use Chatom\Events\Messages\MessageSent;
use Illuminate\Support\Facades\Event;

Event::listen(function (MessageSent $event): void {
    $message = $event->message;  // persisted Chatom\Models\Messages\Message
    $command = $event->data;     // the originating SendMessageData
    // notify an external system, kick off an AI reply, etc.
});
```

### События каналов

| Событие | Вид | Полезная нагрузка конструктора | Когда срабатывает |
| --- | --- | --- | --- |
| `ChannelCreated` | Факт | `Channel $channel` | После того, как канал и его начальные участники были созданы (включая детерминированный путь 1:1 `direct()`). |
| `ChannelUpdated` | Факт | `Channel $channel` | После изменения изменяемых атрибутов (имя, настройки, …). |
| `ChannelArchived` | Факт | `Channel $channel`, `bool $archived = true` | После мягкой архивации/разархивации (`archived_at`). `$archived` различает два направления, так что один слушатель обрабатывает оба. |

Полное пространство имён: `Chatom\Events\Channels\*`.

### События участников

| Событие | Вид | Полезная нагрузка конструктора | Когда срабатывает |
| --- | --- | --- | --- |
| `MemberAdded` | Факт | `Channel $channel`, `ChannelMember $member` | После того, как актор стал (или вновь присоединился как) активным участником. Также срабатывает по разу на каждого начального участника при создании канала. |
| `MemberRemoved` | Факт | `Channel $channel`, `string\|int $userId` | После того, как актор вышел или был удалён (мягко, через `left_at`). Несёт **id** актора, а не теперь-неактивную строку участия. |
| `MemberRoleChanged` | Факт | `Channel $channel`, `ChannelMember $member`, `MemberRole $previousRole` | После смены роли. Несёт предыдущую роль, чтобы слушатели могли реагировать на переход. |
| `MessagesRead` | Факт | `Channel $channel`, `Chatable $reader`, `string $lastReadMessageId` | Когда курсор читателя **продвинулся** к сообщению. Состояние прочтения — это указатель (`last_read_message_id`), поэтому здесь несётся сообщение, до которого прочитано, а не строка на каждое сообщение. Молчит, когда курсор не сдвинулся. |

Полное пространство имён: `Chatom\Events\Members\*`.

### События реакций

| Событие | Вид | Полезная нагрузка конструктора | Когда срабатывает |
| --- | --- | --- | --- |
| `ReactionAdded` | Факт | `Message $message`, `Reaction $reaction` | Только когда была создана **новая** строка реакции (идемпотентное повторное добавление проходит молча). `$message` несёт свежеобновлённый денормализованный `reaction_summary`. |
| `ReactionRemoved` | Факт | `Message $message`, `string\|int $userId`, `string $emoji` | Только когда реакция была действительно удалена. Строка реакции исчезла, поэтому здесь несутся сообщение (обновлённый `reaction_summary`), id актора и удалённое эмодзи. |

Полное пространство имён: `Chatom\Events\Reactions\*`.

### События закреплений

| Событие | Вид | Полезная нагрузка конструктора | Когда срабатывает |
| --- | --- | --- | --- |
| `MessagePinned` | Факт | `Channel $channel`, `Message $message`, `Pin $pin` | Только когда зафиксирована **новая** строка закрепления (идемпотентное повторное закрепление проходит молча). |
| `MessageUnpinned` | Факт | `Channel $channel`, `Message $message`, `string\|int $userId` | Только когда строка закрепления была действительно удалена. Строка закрепления исчезла, поэтому здесь несутся канал, сообщение и id актора. |

Полное пространство имён: `Chatom\Events\Pins\*`.

### События присутствия

Присутствие **эфемерно**: оно живёт в `PresenceStore` (cache/redis/array с TTL), но никогда в базе данных. Эти события только броадкастятся и никогда не сохраняются.

| Событие | Вид | Полезная нагрузка конструктора | Когда срабатывает |
| --- | --- | --- | --- |
| `PresenceChanged` | Факт | `Chatable $actor`, `bool $online` | Только на **переходе** онлайн-состояния — offline→online на первом heartbeat, online→offline при `markOffline()`. `$online` различает направление. |
| `TypingStarted` | Факт | `Channel $channel`, `Chatable $actor` | Когда актор начинает печатать. Выводится из ключа печати в `PresenceStore`. |
| `TypingStopped` | Факт | `Channel $channel`, `Chatable $actor` | Когда актор перестаёт печатать (явно или когда ключ печати истекает). |

Полное пространство имён: `Chatom\Events\Presence\*`. См. [Read receipts, печать и присутствие](/ru/features/presence).

### Как слушать

События chatom — это обычные события Laravel; регистрируйте слушателей любым из привычных механизмов.

::: code-group

```php [Closure listener]
use Chatom\Events\Messages\MessageSent;
use Illuminate\Support\Facades\Event;

// e.g. in a service provider's boot()
Event::listen(function (MessageSent $event): void {
    // react to the persisted message
});
```

```php [Class listener]
// app/Providers/EventServiceProvider.php
protected $listen = [
    \Chatom\Events\Messages\MessageSent::class => [
        \App\Listeners\NotifyExternalSystem::class,
    ],
    \Chatom\Events\Members\MemberAdded::class => [
        \App\Listeners\SendWelcomeMessage::class,
    ],
];
```

```php [Queued listener]
use Chatom\Events\Messages\MessageSent;
use Illuminate\Contracts\Queue\ShouldQueue;

final class NotifyExternalSystem implements ShouldQueue
{
    public function handle(MessageSent $event): void
    {
        // runs on a queue worker, off the request cycle
    }
}
```

:::

::: tip Отменяемые слушатели должны быть синхронными
Слушатель-вето `MessageSending` должен вернуть `false` синхронно — его нельзя помещать в очередь, потому что `send()` сразу же сверяется с возвращаемым значением через `Event::until`.
:::

### Realtime fan-out

`Chatom\Broadcasting\BroadcastDomainEvents` — это **подписчик** событий Laravel, который мостит подмножество доменных фактов к драйверу броадкаста панели. Он подписывается на:

| Доменное событие | Имя broadcast-события | Примечания |
| --- | --- | --- |
| `MessageEdited` | `message.updated` | |
| `MessageDeleted` | `message.deleted` | несёт `scope` |
| `ReactionAdded` | `reaction.added` | |
| `ReactionRemoved` | `reaction.removed` | |
| `ExtensionUpdated` | `extension.updated` | несёт общий `data` инстанса (например, tally опроса); срабатывает только на реальном переходе инстанса |
| `MemberAdded` | `member.added` | несёт `role` |
| `MemberRemoved` | `member.removed` | |
| `MessagesRead` | `message.read` | только когда тип канала включает read-события (`ChannelTypeDefinition::readEvents`) |

Два из них дополнительно рассылают **привязанное к зрителю** событие на приватный пользовательский канал одного зрителя (`toUser`), неся состояние, значимое только для него:

| Доменное событие | Событие зрителя | Кому | Примечания |
| --- | --- | --- | --- |
| `MessagesRead` | `viewer.read` | читателю | добавляет свежевычисленный для читателя `unread_count`; тот же фильтр `readEvents` + реальное продвижение, что и у `message.read` |
| `ExtensionUpdated` | `viewer.extension_state` | актору | несёт собственную [пер-зрительскую проекцию](/ru/features/per-viewer-projection) актора (например, `voted` опроса); **только** когда обработчик вида реализует `ProvidesViewerProjection`, иначе честный пропуск |

`message.created` **нет** в этом списке — им владеет пайп `BroadcastMessage` конвейера отправки. Панель резолвится из дискриминатора `panel` каждой модели (неизвестное/отсутствующее значение откатывается к панели по умолчанию), и переопределение броадкаста этой панели (`panel-override ?? configured`) выбирает драйвер. См. [Realtime-броадкастинг](/ru/realtime/broadcasting).

## Enum событий вебхуков

Вебхуки — это отдельный, надёжный канал доставки, в отличие от realtime-броадкастинга: доменные факты складываются в транзакционный outbox и доставляются на подписанные HTTP-эндпоинты с ретраями. Сетевая идентичность каждого доставляемого события — это enum `Chatom\Enums\Webhooks\WebhookEvent` с подложкой из строк; его **значение** — это имя, переносимое в пейлоаде доставки и сопоставляемое с подписками эндпоинта.

| Case | Сетевое значение |
| --- | --- |
| `WebhookEvent::MessageCreated` | `message.created` |
| `WebhookEvent::MessageUpdated` | `message.updated` |
| `WebhookEvent::MessageDeleted` | `message.deleted` |
| `WebhookEvent::ChannelCreated` | `channel.created` |
| `WebhookEvent::ChannelUpdated` | `channel.updated` |
| `WebhookEvent::MemberAdded` | `member.added` |
| `WebhookEvent::MemberRemoved` | `member.removed` |
| `WebhookEvent::ReactionAdded` | `reaction.added` |
| `WebhookEvent::MessageRead` | `message.read` |

::: warning Поверхность enum против того, что ядро складывает сегодня
Enum определяет полный словарь вебхуков. Из коробки только **`message.created`** складывается встроенным пайпом (`TriggerWebhooks`, после границы сохранения, идемпотентно по `event_id`). Остальные case — это часть публичного контракта, которые вы складываете из собственных слушателей через `WebhookDispatcher`. Вебхук-событий присутствия **нет** (присутствие эфемерно и только броадкастится).
:::

Сложите вебхук из слушателя с помощью (не-фасадного, резолвимого из контейнера) `WebhookDispatcher`:

```php
use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Events\Channels\ChannelCreated;
use Chatom\Services\Webhooks\WebhookDispatcher;
use Illuminate\Support\Facades\Event;

Event::listen(function (ChannelCreated $event, WebhookDispatcher $webhooks): void {
    $webhooks->dispatch(
        event: WebhookEvent::ChannelCreated,
        payload: [
            'event_id'   => "channel.created:{$event->channel->getKey()}", // idempotency key
            'channel_id' => (string) $event->channel->getKey(),
        ],
        panel: $event->channel->getAttribute('panel'),
    );
});
```

`WebhookDispatcher::dispatch()` идемпотентен по `event_id` пейлоада и лишь складывает строку outbox в той же транзакции, что и ваша запись. Фактическую HTTP-доставку выполняет тик [`chatom:relay`](#chatom-relay). Пейлоады подписываются HMAC-SHA256 (`WebhookDispatcher::sign($payload, $secret)`) в заголовок `X-Chatom-Signature`. См. [Вебхуки и outbox](/ru/realtime/webhooks).

## Консольные команды

chatom регистрирует пять artisan-команд. `chatom:install` и `chatom:make-panel`/`chatom:panel:migrations` — это разовая настройка; `chatom:relay` и `chatom:prune` — операционные и предназначены для планировщика.

### `chatom:install`

```bash
php artisan chatom:install [--force]
```

Установщик первого запуска. Он:

1. Публикует конфиг (тег `chatom-config`) и базовые миграции панели по умолчанию (тег `chatom-migrations`).
2. Спрашивает стратегию первичного ключа по умолчанию (`uuid7` / `ulid` / `bigint`) и записывает `CHATOM_ID_STRATEGY` в `.env` **идемпотентно** — заменяя существующую строку на месте, дописывая при отсутствии и молча пропуская, когда `.env` нет (значение конфига по умолчанию всё равно применяется).
3. Опционально запускает `php artisan migrate` (приглашение с подтверждением, по умолчанию yes).
4. Печатает следующие шаги (сгенерировать панель, зарегистрировать её, сгенерировать её миграции).

| Опция | Эффект |
| --- | --- |
| `--force` | Перезаписать уже опубликованные файлы конфига/миграций. |

::: warning Интерактивно
`chatom:install` запрашивает стратегию id и подтверждение миграции. В неинтерактивных контекстах (CI) задайте стратегию через config/env заранее и запускайте `migrate` отдельно, либо управляйте командой через `--no-interaction`.
:::

### `chatom:make-panel`

```bash
php artisan chatom:make-panel <name> \
  [--host=App\Models\YourModel] \
  [--prefix=...] \
  [--no-participants] \
  [--id=uuid7|ulid|bigint] \
  [--force]
```

Генерирует [панель](/ru/concepts/panels): принадлежащий потребителю подкласс `ChatPanelProvider` в `app/Chatom/Panels/{Studly}ChatPanel.php` плюс **конкретные модели для каждой панели**, которые нужны её таблицам, в `app/Chatom/Models/`. Модели `channels`, `messages` и `mentions` генерируются всегда; `reactions`, `attachments` и `pins` следуют дефолтам фич панели (включены); модель `members` опускается с `--no-participants`.

Команда намеренно **не** трогает опубликованный конфиг и не генерирует миграции — регистрация FQCN провайдера в `config('chatom.panels')` и запуск [`chatom:panel:migrations`](#chatom-panel-migrations) — это следующие шаги, которые она печатает.

| Аргумент / Опция | Эффект |
| --- | --- |
| `name` (обязательно) | Id панели в snake/kebab-кейсе, напр. `crm_tasks` (нормализуется в snake_case). |
| `--host=` | FQCN host-модели, в которую встраивается этот чат (записывается в `->host(...)` провайдера). |
| `--prefix=` | Префикс имени таблицы. По умолчанию `<name>_chat`. |
| `--no-participants` | Сгенерировать панель без участников — нет модели members, провайдер получает `->withoutParticipants()`. |
| `--id=` | Стратегия первичного ключа для этой панели (`uuid7` \| `ulid` \| `bigint`). Откатывается к `config('chatom.ids.default')`. |
| `--force` | Перезаписать существующие файлы моделей/провайдера (иначе команда выдаёт ошибку и прерывается при коллизии). |

### `chatom:panel:migrations` {#chatom-panel-migrations}

```bash
php artisan chatom:panel:migrations <name> [--force]
```

Генерирует миграцию таблицы чата для конкретной **зарегистрированной** панели. Она резолвит панель из `PanelRegistry` и делегирует генерацию файла `PanelMigrationGenerator`.

| Аргумент / Опция | Эффект |
| --- | --- |
| `name` (обязательно) | Id зарегистрированной панели. |
| `--force` | Перезаписать существующую сгенерированную миграцию. |

Режимы сбоя (оба завершаются дружелюбной ошибкой, файл не записывается):

- **Неизвестная панель** — FQCN провайдера ещё не зарегистрирован в `config('chatom.panels')`.
- **Панель без префикса / дефолтного стиля** — панель без собственных таблиц (она бы столкнулась с общими таблицами `chatom_*`).

После генерации запустите `php artisan migrate`, чтобы создать таблицы, затем добавьте свои кастомные доменные колонки в последующей миграции.

### `chatom:relay` {#chatom-relay}

```bash
php artisan chatom:relay [--limit=N]
```

Тик надёжного канала вебхуков. Каждый запуск:

1. **Сначала перевзводит назревшие ретраи** — повторно диспетчеризует каждую нетерминальную доставку (`pending`/`failed`), у которой `next_retry_at <= now`. Этот проход — **единственный владелец ретраев**; `DeliverWebhook` никогда не освобождает себя сам, поэтому ретраи текут только через этот тик.
2. **Сливает outbox** — `OutboxRelay::process()` раскладывает назревшие строки outbox в доставки по эндпоинтам и задачи.

Он **идемпотентен**, поэтому перекрывающиеся тики никогда не доставляют дважды. Realtime-броадкаст — это отдельный путь, управляемый пайпами, и он **не** касается этой команды.

| Опция | Эффект |
| --- | --- |
| `--limit=N` | Максимум строк outbox для слива за этот тик. Не-число/≤0 откатывается к **100**. |

::: tip Планирование
Запускайте по короткому расписанию (или как долгоживущий воркер), и всегда `withoutOverlapping()`, чтобы два тика не могли перевзвести одну и ту же назревшую строку одновременно.

```php
// routes/console.php or the schedule definition
Schedule::command('chatom:relay')->everyMinute()->withoutOverlapping();
```
:::

### `chatom:prune`

```bash
php artisan chatom:prune [--days=N]
```

Освобождает осевшую инфраструктуру вебхуков за пределами окна хранения:

- **Строки outbox** со статусом `dispatched` старше отсечки.
- **Доставки вебхуков** в терминальном статусе (`delivered` или `dead`) старше отсечки.

Назревшая/неудавшаяся работа и активные строки всегда сохраняются — удаляется только полностью осевшая история.

| Опция | Эффект |
| --- | --- |
| `--days=N` | Переопределить окно хранения в днях (`N >= 0`). Откатывается к `config('chatom.webhooks.retention_days')`, по умолчанию **30**. |

::: tip Планирование
Запускайте ежедневно.

```php
Schedule::command('chatom:prune')->daily();
```
:::

## Команды пакета forum

Пакет [`chatom/forum`](/ru/features/forum) регистрирует одну дополнительную команду.

### `chatom:forum:rerank`

```bash
php artisan chatom:forum:rerank [--chunk=200]
```

Драйвер пересчёта ранжирования ленты топиков — **единственный источник истины** для `forum_topics.hot_score` / `top_score`. Ни один запросный путь не пишет эти колонки: голос или новый пост лишь выставляют флаг `needs_rerank` (через путь голосования и слушатель `MarkTopicNeedsRerank` на `MessageSent`), а эта команда превращает «грязные» (и изменившиеся по активности) топики в баллы.

Она **идемпотентна** (`HotScore` — чистая функция от `vote_score`, `reply_count`, наличия принятого ответа и `created_at`), поэтому повторный запуск даёт те же баллы. Каждый чанк захватывается под `FOR UPDATE SKIP LOCKED` (PostgreSQL/MySQL) в своей транзакции, так что параллельные ранкеры не пересчитывают один топик, а «грязный» набор строго сокращается с каждым проходом до завершения цикла.

| Опция | Эффект |
| --- | --- |
| `--chunk=N` | Топиков на одну заблокированную транзакцию. Нечисловое / `< 1` откатывается к **200**. |

::: tip Планирование
Команда планируема, и корректность не зависит от работающей очереди (она сметает каждый «грязный» *и* изменившийся по активности топик). Запускайте на коротком расписании.

```php
Schedule::command('chatom:forum:rerank')->everyFiveMinutes()->withoutOverlapping();
```
:::

См. [Форум → Ранжирование](/ru/features/forum#ranking--the-feed) для формул подсчёта.

## См. также

- [Realtime-броадкастинг](/ru/realtime/broadcasting) — как факты достигают UI в реальном времени.
- [Вебхуки и outbox](/ru/realtime/webhooks) — надёжный канал доставки и жизненный цикл relay/prune.
- [Справочник REST API](/ru/reference/rest-api) — HTTP-поверхность, которая запускает эти события.
- [Справочник по драйверам](/ru/reference/drivers) — драйверы броадкаста, хранилища, поиска, push и присутствия.
