---
title: Каналы и сообщения
---

# Каналы и сообщения

Каналы — это контейнеры разговоров, а сообщения — то, что через них проходит. На этой странице описаны обе сущности ровно в том виде, в каком они существуют в схеме и моделях, десятишаговый конвейер, через который проходит каждое входящее сообщение, как читается история (только курсором), а также как работают редактирование, удаление и детерминированные личные каналы 1:1.

[[toc]]

## Две ключевые сущности

Всё в chatom держится на двух таблицах: `chatom_channels` и `chatom_messages` (имена настраиваются — см. [Конфигурация](/ru/guide/configuration)). Обе таблицы panel-aware: колонка-дискриминатор `panel` в каждой строке позволяет панели по умолчанию и любым кастомным [панелям](/ru/concepts/panels) сосуществовать в одной схеме, не пересекаясь друг с другом. Обе используют мягкое удаление, поэтому удаление — это обратимый «надгробный камень» (tombstone), а не разрушительное затирание.

Вы никогда не обращаетесь к этим моделям напрямую через Eloquent в коде приложения. Публичная поверхность — это фасад `Chatom`, который отдаёт вам два сервиса:

```php
use Chatom\Chatom;

$channels = Chatom::channels(); // Chatom\Services\Channels\ChannelService
$messages = Chatom::messages(); // Chatom\Services\Messages\MessageService
```

Сервисы оркеструют; репозитории владеют запросами; модели владеют только своей формой, кастами и связями. Никаких цепочек `where` в сервисах не живёт.

## Сущность Channel

`Chatom\Models\Channels\Channel` — это контейнер разговора. Он использует `SoftDeletes`, несёт опциональную «лазейку» `extra_data` в формате JSONB (через `HasExtraData`) и определяет имя своей таблицы через panel-aware слой конфигурации (`Config::table('channels')`).

### Колонки

| Колонка | Тип | Примечания |
| --- | --- | --- |
| `id` | uuid7 / ulid / bigint | Первичный ключ; стратегия задаётся для каждой панели (`chatom.ids.default`, по умолчанию `uuid7`). |
| `panel` | string | Дискриминатор панели. Строки с `null`/панелью по умолчанию живут рядом со строками кастомных панелей. |
| `type` | string | **Ключ типа канала** — `direct`, `messaging` или любой зарегистрированный тип. Индексируется. |
| `name` | string, nullable | Отображаемое имя. Личные каналы оставляют его null. |
| `description` | text, nullable | |
| `avatar_url` | string, nullable | |
| `created_by` | actor id | Идентификатор `Chatable` создателя (посажен как `Owner`). |
| `settings` | JSON, nullable | Переопределения на уровне канала поверх определения типа канала. Кастуется в `array`. |
| `extra_data` | JSONB, nullable | Лазейка для потребителя. Кастуется в изменяемый `ArrayObject`. |
| `frozen` | boolean, default `false` | Когда true, список участников заблокирован. Личные каналы всегда заморожены. |
| `last_message_id` | reference, nullable | Денормализованный указатель на последнее сообщение. |
| `last_message_at` | timestamp, nullable | Денормализованная метка активности, **индексируется** — именно по ней сортируется порядок в списках. |
| `member_count` | unsigned int, default `0` | Денормализованный счётчик участников, поддерживается актуальным при изменениях членства. |
| `archived_at` | timestamp, nullable | Устанавливается в `archive()`, сбрасывается в `unarchive()`. Архивные каналы исключаются из списков, если только не запрошены явно. |
| `deleted_at` | timestamp, nullable | «Надгробный камень» мягкого удаления. |
| `created_at` / `updated_at` | timestamps | |

::: tip Почему `last_message_at` и `member_count` денормализованы
Списки каналов сортируются по самой свежей активности и показывают бейдж с количеством участников в каждой строке. Пере-агрегировать это из таблиц сообщений и участников на каждой странице списка было бы дорого, поэтому обе величины — это колонки, поддерживаемые актуальными при записи. Составной индекс `(panel, last_message_at)` делает дешёвым курсорный обход «сначала новые» в рамках панели.
:::

### Дискриминатор `type` {#the-type-discriminator}

`type` — это **не** фиксированный enum, а ключ в реестре типов каналов. Панель по умолчанию поставляется с `messaging` (и внутренним `direct`). Тип канала определяет матрицу грантов «роль→действие», окно медленного режима (slow mode) и любые дополнительные шаги конвейера. См. [Участники, роли и гранты](/ru/concepts/members-and-grants) о том, как `type` управляет авторизацией, и [Панели](/ru/concepts/panels) об ограничении того, какие типы может создавать панель.

### Связи

```php
$channel->members();  // HasMany<ChannelMember>
$channel->messages(); // HasMany<Message>
$channel->pins();     // HasMany<Pin>
```

Каждая связь определяет связанный класс через карту моделей панели, так что подкласс кастомной панели остаётся внутри своей собственной схемы.

### Создание и листинг каналов

```php
use Chatom\Chatom;
use Chatom\Data\Channels\CreateChannelData;
use Chatom\Data\Channels\QueryChannelsData;

$channel = Chatom::channels()->create(new CreateChannelData(
    type: 'messaging',
    createdBy: $user->getChatomId(),
    name: 'Project Aurora',
    memberIds: [$alice->getChatomId(), $bob->getChatomId()],
));

// Курсорная пагинация, сначала самые свежие по активности, в рамках каналов актора.
$page = Chatom::channels()->query($user, new QueryChannelsData(
    type: 'messaging',
    includeArchived: false,
    limit: 50,
));
```

`create()` выполняет одну транзакцию — вставляет канал, сажает создателя как `Owner`, а каждый `memberId` как `Member`, — а затем, **после коммита транзакции**, выбрасывает `ChannelCreated`, за которым следует по одному `MemberAdded` на каждого посаженного участника. Отложенный запуск событий за пределы коммита означает, что упавший слушатель никогда не сможет откатить канал.

Остальные вызовы жизненного цикла — это тонкие обёртки, которые мутируют через репозиторий и выбрасывают событие-факт: `update()` → `ChannelUpdated`, `archive()` / `unarchive()` → `ChannelArchived(archived: bool)`, плюс `addMember` / `removeMember` / `updateRole` / `mute` / `unmute` и мягкое удаление `delete()`.

::: warning Область типов каналов проверяется до открытия транзакции
Если панель ограничивает принимаемые типы каналов (`allowedChannelTypes()` возвращает не-null список), `create()` любого другого типа быстро падает с `InvalidChannelTypeException` (HTTP 422) ещё до того, как будет записана хоть одна строка. Неустановленная область разрешает любой зарегистрированный тип. `direct()` обходит эту проверку — у внутреннего типа `direct` есть собственный выделенный API.
:::

## Личные (1:1) каналы

Личный канал — это единственный канонический разговор ровно между двумя участниками. `direct()` — это **идемпотентный get-or-create**: вызывайте его сколько угодно раз, из любого числа процессов, с парой в любом порядке — и вы сойдётесь на одном и том же единственном замороженном канале.

```php
$dm = Chatom::channels()->direct($alice, $bob);
// $dm === Chatom::channels()->direct($bob, $alice) — тот же id, та же строка
```

### Как работает детерминизм

Идентификатор канала — это **хеш UUIDv5** отсортированной пары участников под фиксированным пространством имён:

```
id = uuidv5(DIRECT_NAMESPACE, sort([aliceId, bobId]) joined by ':')
```

Сортировка пары делает id независимым от порядка; фиксированное пространство имён делает его стабильным между процессами и развёртываниями. Хешированный id отображает неупорядоченную пару в один канонический канал, поэтому:

- Первый вызов вставляет канал (`type: 'direct'`, `frozen: true`), сажает обоих акторов как `Member`, затем выбрасывает `ChannelCreated` + два `MemberAdded` после коммита.
- Повторный вызов находит существующую строку и возвращает её, не запуская события создания заново.
- Настоящая конкурентная гонка обрабатывается внутри транзакции: проигравший перечитывает строку победителя и возвращает её, никогда не запуская события заново.

::: warning Личные каналы только uuid
Поскольку id — это хеш UUIDv5, целевая панель **обязана** использовать стратегию id типа uuid. Ключ `bigint` не может хранить хеш, а ключ `ulid` провалит проверку формата, поэтому на таких панелях `direct()` быстро падает с `DirectChannelsUnsupportedException` (HTTP 422), ещё не коснувшись базы данных. Панель по умолчанию — `uuid7`, поэтому `direct()` работает там из коробки.
:::

## Сущность Message

`Chatom\Models\Messages\Message` — это одно сообщение, отправленное в канал. Оно использует `SoftDeletes`, несёт `extra_data` и определяет свою таблицу через `Config::table('messages')`.

### Колонки

| Колонка | Тип | Примечания |
| --- | --- | --- |
| `id` | uuid7 / ulid / bigint | Первичный ключ (стратегия для каждой панели). |
| `panel` | string | Дискриминатор панели. |
| `channel_id` | reference | Канал-владелец. Каскадно удаляется вместе с каналом. Индексируется с `created_at`. |
| `sender_id` | actor id | Идентификатор `Chatable` автора. |
| `type` | string → `MessageType` | Кастуемый enum. `regular`, `system`, `ephemeral`, `error`, `deleted`. Род сообщения, **а не** его медиа. |
| `body` | text, nullable | Текст сообщения. Nullable, чтобы сообщение только из вложения было валидным. |
| `status` | string → `MessageStatus` | Кастуемый enum. `sending`, `sent`, `delivered`, `read`. Статус принятия сервером; состояние прочтения по каждому получателю выводится из курсоров участников, а не из этой колонки. |
| `silent` | boolean, default `false` | Тихое сообщение сохраняется, но **не** транслируется, не пушится и исключается из счётчиков непрочитанного. |
| `reply_to_id` | reference, nullable | Сообщение, на которое это является прямым ответом. |
| `parent_id` | reference, nullable | Родительское сообщение (тредирование). |
| `thread_root_id` | reference, nullable | Корень треда, которому принадлежит это сообщение. |
| `reply_count` | unsigned int, default `0` | Денормализованное количество ответов, кастуется в integer. |
| `quoted_message_id` | reference, nullable | Процитированное/пересланное сообщение. |
| `client_message_id` | string, nullable | **Ключ идемпотентности**, переданный клиентом. Уникален на пару `(channel_id, client_message_id)`. |
| `reaction_summary` | JSON, nullable | Денормализованная карта emoji→count, обновляется при записи реакций. Кастуется в `array`. |
| `extra_data` | JSONB, nullable | Лазейка для потребителя (изменяемый `ArrayObject`). |
| `edited_at` | timestamp, nullable | Штампуется в `edit()`; null означает, что не редактировалось. |
| `deleted_at` | timestamp, nullable | «Надгробный камень» мягкого удаления. |
| `created_at` / `updated_at` | timestamps | |

### Колонки reply, parent и thread

Три nullable-самоссылки независимо моделируют структуру разговора:

- **`reply_to_id`** — плоский указатель ответа («в ответ на то сообщение»).
- **`parent_id`** — непосредственный родитель в тредированном представлении.
- **`thread_root_id`** — вершина треда, так что весь тред можно получить, не обходя родителей.

Колонка `reply_count` денормализует, сколько ответов набрало сообщение, так что бейджу треда не нужен агрегирующий запрос.

### Связи

```php
$message->channel();     // BelongsTo<Channel>
$message->replyTo();     // BelongsTo<Message> via reply_to_id
$message->reactions();   // HasMany<Reaction>
$message->attachments(); // HasMany<Attachment>
```

### Идемпотентность `client_message_id`

Когда клиент передаёт `client_message_id`, индекс `unique(channel_id, client_message_id)` гарантирует, что одно и то же логическое сообщение сохраняется ровно один раз, сколько бы раз нестабильная сеть ни заставляла клиент повторять попытку. Конвейер отправки опирается на это в трёх местах:

1. **`EnforceRateLimit`** трактует повторную отправку уже сохранённого `client_message_id` как *не* новую попытку, так что безопасный повтор никогда не споткнётся о медленный режим.
2. **`PersistMessage`** делает пред-вставочный `SELECT`: если сообщение уже существует для этого ключа, он замыкается накоротко и возвращает исходную строку (быстрый путь).
3. При настоящей конкурентной гонке, когда обе отправки промахиваются мимо этого `SELECT`, проигравший спотыкается об уникальный индекс, ловит нарушение и перечитывает строку победителя — так что дубликат никогда не всплывает наружу, а отправка никогда не отдаёт 500.

Чистый эффект: **отправка идемпотентна**. Повторённая отправка — это no-op, который возвращает исходное сообщение.

## Конвейер отправки

`MessageService::send()` — *единственный* способ, которым сообщение попадает в систему. Он намеренно тонок:

```php
public function send(SendMessageData $data): Message
{
    if ($this->vetoed(new MessageSending(data: $data))) {
        throw new MessageRejectedException(reason: 'cancelled');
    }

    $message = $this->pipeline->send($data);

    $this->events->dispatch(new MessageSent(message: $message, data: $data));

    return $message;
}
```

1. Он выбрасывает **отменяемое** событие `MessageSending`. Слушатель, вернувший `false`, накладывает вето на отправку, что всплывает как `MessageRejectedException` (HTTP 422).
2. Он прогоняет команду `SendMessageData` через настроенный конвейер, который возвращает сохранённое `Message`.
3. Он выбрасывает факт `MessageSent` с сохранённым сообщением.

Никакие бизнес-правила в сервисе не живут — все они живут в пайпах и в определении типа канала.

### Команда: `SendMessageData`

```php
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Messages\MessageType;

$data = new SendMessageData(
    channelId: (string) $channel->getKey(),
    sender: $user,                       // объект Chatable, а не id
    body: 'Hello @bob',
    type: MessageType::Regular,          // default
    panel: null,                         // default panel
    replyToId: null,
    parentId: null,
    attachments: [],                     // array<AttachmentData>
    extraData: [],
    clientMessageId: 'b1f3…',            // optional idempotency key
    mentions: [],                        // durable mention targets (Chatable ids)
    silent: false,
);

$message = Chatom::messages()->send($data);
```

DTO неизменяем. Пайпы, которые его обогащают (нормализуют тело, парсят упоминания), возвращают свежую копию через `$data->with(...)`, которую конвейер несёт дальше — readonly-оригинал никогда не мутируется.

### Десять пайпов

Список пайпов составляется на каждую отправку: **базовый конвейер** (полное переопределение конвейера панелью или глобальный `chatom.pipeline.send_message`), затем дополнительные пайпы типа канала, затем дополнительные пайпы панели. Список ниже — поставляемый по умолчанию, по порядку. **`PersistMessage` — это граница**: каждый пайп до него синхронен и может отклонить отправку; каждый пайп после него — это побочный эффект над уже сохранённым сообщением.

```
                 SendMessageData (immutable command)
                            │
   ── PRE-PERSIST ── (synchronous; any pipe may throw → nothing is written) ──
                            │
   ① NormalizeContent      trim/collapse whitespace; reject empty (no body, no
                            attachments) or over-length → MessageRejectedException
                            │
   ② ParseMentions         extract @-tokens from body → data.mentions (merged)
                            │
   ③ AuthorizeSender       must be an active member (else NotAMemberException);
                            not muted; role granted SendMessage by the channel type
                            │
   ④ ValidateAttachments   per-panel type allow-list + size ceilings
                            (oversized → AttachmentTooLargeException)
                            │
   ⑤ ApplyContentFilters   case-insensitive substring blocklist (config)
                            │
   ⑥ EnforceRateLimit      channel-type slow mode (idempotent retry is exempt)
                            │
  ═══════════════════ THE BOUNDARY ═══════════════════
                            │
   ⑦ PersistMessage        INSERT row, status = Sent; idempotent on
                            (channel_id, client_message_id); publishes the
                            Message to SendContext
                            │
   ── POST-PERSIST ── (side-effects on the stored message) ──
                            │
   ⑧ PersistMentions       write mention rows SYNCHRONOUSLY in the same txn
                            │
   ⑨ BroadcastMessage      realtime fan-out (deferred to afterCommit)
                            │
   ⑩ TriggerWebhooks       stage outbox row (commits WITH the message)
                            │
   ⑪ NotifyOfflineMembers  push to offline members (deferred to afterCommit)
                            │
                            ▼
                     persisted Message
```

::: tip Почему «десятишаговый», но одиннадцать классов
Концептуально здесь десять «ворот»: шесть проверок до сохранения, граница сохранения и три рассылки. `PersistMentions` — это дополнительная синхронная запись, которая едет *внутри* транзакции сохранения рядом с `PersistMessage` (чтобы строки упоминаний коммитились вместе со своим сообщением), поэтому в списке конфигурации одиннадцать записей.
:::

Каждый пайп, точно:

| # | Пайп | Когда | Что делает |
| --- | --- | --- | --- |
| 1 | `NormalizeContent` | до сохранения | Триммит и схлопывает подряд идущие пробелы/табы в теле. Отклоняет пустое сообщение (нет тела **и** нет вложений) → `MessageRejectedException(empty_message)`. Отклоняет тело длиннее панельного `messages.max_length` (по умолчанию 4000, `0` = без ограничения) → `MessageRejectedException(message_too_long)`. Возвращает нормализованное тело в свежем DTO. |
| 2 | `ParseMentions` | до сохранения | Регуляркой извлекает упоминания `@token` из тела и объединяет их с любыми переданными вызывающим упоминаниями в `data.mentions`, с дедупликацией. Headless: токен *и есть* упоминаемый id — никакого поиска в справочнике нет. |
| 3 | `AuthorizeSender` | до сохранения | Ворота отправки. Не активный участник → `NotAMemberException` (403). Участник в муте → `MessageRejectedException(muted)`. Роль не имеет гранта `SendMessage` от типа канала → `MessageRejectedException(not_allowed)`. Правила вычисляются `SenderAuthorization`, общим с путём реакций. |
| 4 | `ValidateAttachments` | до сохранения | Для каждого вложения проверяет панельный allow-list `attachments.allowed_types` (пустой = все) и потолок `attachments.max_size` для каждого типа (с откатом на `default`; `0` = без ограничения). Неподдерживаемый тип → `MessageRejectedException(attachment_type_not_allowed)`; превышение размера → `AttachmentTooLargeException` (413). No-op при отсутствии вложений. |
| 5 | `ApplyContentFilters` | до сохранения | Регистронезависимое совпадение подстроки тела с `chatom.content_filters.blocklist`. Любое попадание → `MessageRejectedException(blocked_content)`. No-op, когда список пуст. Более тяжёлый автомод — забота драйвера, а не флаг конфигурации. |
| 6 | `EnforceRateLimit` | до сохранения | Медленный режим на отправителя и на канал из настройки панели `slow_mode` или из `slowModeSeconds` типа канала (`0` = выключено). Сверх лимита → `RateLimitExceededException` (429, с `Retry-After`). Идемпотентный повтор уже сохранённого `client_message_id` освобождён, так что безопасная переотправка никогда не дросселируется. Опирается на `RateLimiter` Laravel, поэтому кулдаун переживает запросы и воркеры. |
| 7 | `PersistMessage` | **граница** | Вставляет строку со `status = Sent` («принято сервером») через panel-aware репозиторий и записывает `Message` в `SendContext` данной отправки. Идемпотентен на `(channel_id, client_message_id)`: пред-вставочный `SELECT` замыкает накоротко обычный повтор; проигранная гонка вставки ловит нарушение уникальности и перечитывает строку победителя. |
| 8 | `PersistMentions` | после сохранения, в транзакции | Пишет долговечные строки упоминаний для сохранённого сообщения **синхронно внутри транзакции отправки**, так что упоминания коммитятся вместе со своим сообщением — никогда как отложенный побочный эффект. Идемпотентен на `unique(message_id, user_id)`. |
| 9 | `BroadcastMessage` | после сохранения, отложенно | Рассылает сохранённое сообщение через настроенный `BroadcastDriver` в канал (событие `message.created`). Отложено через `DB::afterCommit`, так что для отправки, которая откатывается, ничего не транслируется, и никакой транспорт не работает, пока транзакция открыта. Тихое (`silent`) сообщение не транслируется. |
| 10 | `TriggerWebhooks` | после сохранения, в транзакции | Стейджит событие `MessageCreated` в транзакционный outbox через `WebhookDispatcher` (доставляет команда `chatom:relay`). Идемпотентен по `event_id` (`message.created:{id}`), так что строка outbox коммитится **вместе** с сообщением, и повторённая отправка никогда её не дублирует. |
| 11 | `NotifyOfflineMembers` | после сохранения, отложенно | Пушит участникам канала, которые офлайн (по `PresenceStore`) и у которых включены уведомления, через настроенный `PushDriver`, исключая отправителя. Отложено через `DB::afterCommit`. Тихое (`silent`) сообщение никого не уведомляет. |

### Атомарность (F10)

Весь конвейер выполняется внутри единой `DB::transaction`:

- **Отклонение до сохранения** (авторизация, рейт-лимит, превышенный размер вложения, заблокированный контент) бросает исключение ещё до того, как что-либо записано, и откатывает пустую транзакцию.
- **Строка сообщения** (`PersistMessage`), её **строки упоминаний** (`PersistMentions`) и **строка outbox вебхуков** (`TriggerWebhooks`) коммитятся все вместе или никак.
- **Рассылки realtime и push** (`BroadcastMessage`, `NotifyOfflineMembers`) откладывают свою медленную транспортную работу на `DB::afterCommit`, так что для отправки, которая в итоге откатывается, ничего не рассылается, и никакой внешний вызов не выполняется, пока транзакция держится открытой.

### Шов `SendContext`

Полезная нагрузка конвейера остаётся неизменяемой командой `SendMessageData`, так что `handle()` каждого пайпа продолжает типизировать один и тот же DTO. Сохранённое `Message` публикуется через `SendContext` данной отправки (привязывается свежим раннером, никогда не синглтон), так что пайпы после границы — и сам `MessageService` — могут читать сохранённое сообщение, не меняя сигнатуру пайпа.

### Кастомизация конвейера

Вы не патчите пакет, чтобы расширить конвейер. **Тип канала** может дописать дополнительные пайпы после основных шагов, **панель** может дописать свои собственные дополнительные пайпы, а панель может *заменить* весь базовый список через `pipeline(...)`, при этом дополнительные пайпы всё равно дописываются. См. [Расширение chatom](/ru/advanced/extending) и [Панели](/ru/concepts/panels).

## Чтение истории — только курсором

`MessageService::history()` возвращает `CursorPaginator`, **сначала самое новое сообщение**. Нигде в chatom нет offset-пагинации (ADR-003): offset-пагинация деградирует на больших, быстро движущихся каналах и считает дважды, когда новые сообщения приходят посреди прокрутки. Курсорная пагинация стабильна при записях.

```php
$page = Chatom::messages()->history($channel);          // первая страница, сначала новые
$next = Chatom::messages()->history($channel, cursor: $page->nextCursor()?->encode());

// Настройка размера страницы (зажат до chatom.pagination.max_limit, по умолчанию 100).
$page = Chatom::messages()->history($channel, limit: 30);
```

Под капотом запрос сортирует по `created_at DESC`, затем по ключу по убыванию (стабильный tie-break), зажимает запрошенный лимит до настроенного максимума и остаётся panel-aware, читая дискриминатор `panel` канала. Размер страницы по умолчанию — `chatom.pagination.default_limit` (50).

Через REST:

```http
GET /api/v1/chatom/channels/{channel}/messages?cursor={cursor}&limit=30
```

возвращает коллекцию `MessageResource` со ссылками-курсорами. Вызывающий должен быть авторизован на *просмотр* канала.

::: tip «Сначала новые» — это намеренно
Чат-интерфейс открывается внизу — на самом новом сообщении. Возврат «сначала новые» означает, что первая страница — это ровно то, что пользователь видит при открытии, а «загрузить старее» идёт назад по следующему курсору.
:::

## Редактирование сообщения

```php
use Chatom\Chatom;
use Chatom\Data\Messages\EditMessageData;

$updated = Chatom::messages()->edit(
    $message,
    new EditMessageData(body: 'fixed typo'),       // extraData omitted = left untouched
);
```

`edit()` переписывает `body`, штампует `edited_at = now()` (чтобы UI мог показать маркер «отредактировано»), опционально заменяет `extra_data`, когда DTO несёт не-null значение, и выбрасывает `MessageEdited`. Через REST это `PATCH /messages/{message}`, авторизуется как update (собственное сообщение **и** грант типа канала), иначе падает с `ActionNotAllowedException` (403).

## Удаление сообщения

Удаление всегда **мягкое** — строка получает «надгробный камень» `deleted_at`, никогда не жёсткое затирание — и несёт область (scope):

```php
use Chatom\Chatom;
use Chatom\Enums\Messages\DeleteScope;

Chatom::messages()->delete($message, $actor, DeleteScope::SelfOnly);  // скрыть для меня
Chatom::messages()->delete($message, $actor, DeleteScope::Everyone);  // удалить для всех
```

| Область | Значение | Смысл |
| --- | --- | --- |
| `DeleteScope::SelfOnly` | `self` | Скрыть сообщение только для действующего читателя. |
| `DeleteScope::Everyone` | `everyone` | Удалить сообщение для каждого участника канала. |

`delete()` мягко удаляет строку и выбрасывает `MessageDeleted`, неся актора и область, так что слушатели могут корректно разослать удаление (self-delete и everyone-delete транслируются по-разному). Через REST это `DELETE /messages/{message}` с полем `scope` (по умолчанию `self`), авторизуется как delete — собственное против любого — по гранту типа канала. Успешное удаление возвращает `204 No Content`.

Поскольку сообщения удаляются мягко, «надгробный камень» сохраняет структуру треда (`reply_to_id`, `parent_id`, `thread_root_id`) и счётчики ответов целостными, вместо того чтобы оставлять висячие ссылки.

## Куда дальше

- [Участники, роли и гранты](/ru/concepts/members-and-grants) — как `created_by`, роли и матрица грантов типа канала решают, кто может отправлять, редактировать, удалять и закреплять.
- [Панели (встраиваемые модули)](/ru/concepts/panels) — стратегия id на панель, карта таблиц, фича-флаги, область типов каналов и переопределения конвейера.
- [Реакции, закрепления и упоминания](/ru/features/reactions-pins-mentions) — что питают `reaction_summary`, таблица закреплений и строки упоминаний.
- [Realtime-трансляция](/ru/realtime/broadcasting) и [Вебхуки и outbox](/ru/realtime/webhooks) — куда доставляют `BroadcastMessage` и `TriggerWebhooks`.
- [Справочник REST API](/ru/reference/rest-api) — полная HTTP-поверхность и маппинг доменное исключение → статус.
