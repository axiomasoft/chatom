---
title: Вебхуки и outbox
---

# Вебхуки и outbox

Chatom надёжно доставляет доменные события на ваши HTTP-эндпоинты: каждое событие сначала записывается в **транзакционный outbox** в той же транзакции базы данных, что и породившее его сообщение, а затем вычитывается и доставляется единственным relay-процессом с семантикой at-least-once, экспоненциальным backoff, состоянием dead-letter и автоматическим отключением эндпоинтов. Эта страница описывает весь путь — от записи в outbox, через `chatom:relay`, до проверки подписи на вашем приёмнике и удержания истории через `chatom:prune`.

::: tip Вебхуки против realtime-broadcast
Вебхуки — это **надёжный, долговечный канал server-to-server**. Они независимы от [realtime-broadcasting](/ru/realtime/broadcasting), который представляет собой low-latency, best-effort рассылку после коммита подключённым клиентам и **не** воспроизводится повторно. Broadcast, который никто не слушает, теряется; событие вебхука помещается в outbox и повторяется, пока не будет доставлено или не уйдёт в dead-letter.
:::

## Транзакционный outbox

Когда сообщение отправляется, весь конвейер отправки выполняется внутри **одной** `DB::transaction` (см. [каналы и сообщения](/ru/concepts/channels-and-messages)). Пайп `PersistMessage` записывает строку сообщения, а более поздний пайп — `TriggerWebhooks` — помещает событие вебхука, записывая строку в **таблицу outbox** (`chatom_outbox` по умолчанию). Поскольку обе записи разделяют одну транзакцию, они коммитятся вместе либо не коммитятся вовсе:

- У сообщения, которое было сохранено, **всегда** есть строка в outbox.
- Отправка, которая откатывается (ошибка авторизации, rate limit, слишком большое вложение), не записывает **ни** сообщение, **ни** строку outbox.

Это классический паттерн транзакционного outbox: ни одно событие никогда не помещается для эффекта, которого не произошло, и ни один эффект никогда не происходит без помещения его события. Сама HTTP-доставка намеренно **не** выполняется здесь — помещение синхронно и атомарно; доставка (повторы, backoff, подпись, DLQ) — задача relay.

```php
// Chatom\Pipeline\Pipes\TriggerWebhooks — runs after PersistMessage,
// inside the send transaction.
$this->webhooks->dispatch(
    event: WebhookEvent::MessageCreated,
    payload: [
        'event_id'   => "message.created:{$message->getKey()}",
        'message_id' => (string) $message->getKey(),
        'channel_id' => $data->channelId,
        'sender_id'  => (string) $data->sender->getChatomId(),
        'type'       => $message->type->value,
        'body'       => $message->body,
    ],
    panel: $data->panel,
);
```

### Помещение идемпотентно

`WebhookDispatcher::dispatch()` ключуется по `event_id`. Если вызывающий код передаёт `event_id` в payload (как делает `TriggerWebhooks` — `message.created:{id}`), повторная отправка того же события — это **no-op**: диспетчер проверяет наличие существующей строки outbox с этим `event_id` и тихо возвращается. Без переданного `event_id` генерируется новый `uuid7`, поэтому события без ключа всё равно помещаются ровно одной строкой каждое.

```php
// Chatom\Services\Webhooks\WebhookDispatcher::dispatch()
$eventId = $this->eventId(event: $event, payload: $payload);

if ($outboxClass::query()->where('event_id', $eventId)->exists()) {
    return; // already staged — idempotent
}

$outboxClass::query()->create([
    'event_id'     => $eventId,
    'panel'        => $panel ?? 'default',
    'topic'        => $payload['channel_id'] ?? null,
    'event'        => $event->value,
    'payload'      => $payload,
    'available_at' => now(),
    'status'       => 'pending',
    'attempts'     => 0,
]);
```

`WebhookDispatcher` — это тонкий сервис побочных эффектов. Он **не** доступен через фасад `Chatom` — он инжектится туда, где он нужен (пайп `TriggerWebhooks` или ваш собственный код). Он не принимает бизнес-решений и никогда не принимает `Request`.

### Форма строки outbox

Таблица outbox (`Chatom\Models\Webhooks\OutboxMessage`) несёт:

| Колонка | Тип | Значение |
|---|---|---|
| `event_id` | string, unique | Ключ идемпотентности для помещения. |
| `panel` | string | [Панель](/ru/concepts/panels)-источник (`default`, если нет). |
| `topic` | string \| null | Id канала, для маршрутизации/инспекции. |
| `event` | string | Wire-значение `WebhookEvent` (напр. `message.created`). |
| `payload` | json | Тело события, доставляемое на эндпоинты. |
| `available_at` | timestamp | Когда строка становится доступной для вычитывания. |
| `dispatched_at` | timestamp \| null | Когда relay разослал её. |
| `status` | string | `pending` → `dispatched`. |
| `attempts` | int | Зарезервированный учёт. |

Есть индекс `(status, available_at)`, чтобы скан relay «pending и подошедшие по времени» оставался дешёвым.

## Relay: `chatom:relay`

`chatom:relay` — это **такт** надёжного канала вебхуков. Он делает две вещи за каждый запуск и является **единственным владельцем повторов**.

```bash
php artisan chatom:relay            # drain up to 100 outbox rows + re-arm due retries
php artisan chatom:relay --limit=500
```

### 1. Вычитывание outbox в доставки

`OutboxRelay::process()` читает строки outbox в статусе pending, подошедшие по времени (`status = 'pending'` и `available_at <= now()`), от самых старых, до `--limit`. Чтение-и-переключение происходит внутри `DB::transaction` под блокировкой строк `lockForUpdate()`, затем каждая захваченная строка переключается в `dispatched`. Это делает вычитывание безопасным при конкурентности: два пересекающихся такта (или два воркера) никогда не разошлют одну и ту же строку outbox дважды.

Для каждой захваченной строки outbox relay находит каждый **активный** эндпоинт (`is_active = true`), список подписок которого содержит это событие, и создаёт по одной строке `WebhookDelivery` на пару `(event, endpoint)` со `status = 'pending'`, `attempts = 0`, `next_retry_at = now()`. Затем он диспатчит задачу `DeliverWebhook` на каждую доставку.

::: tip Сопоставление подписок
Колонка `events` эндпоинта — это JSON-массив wire-значений `WebhookEvent`. Сопоставление выполняется в PHP (`in_array(...)`), чтобы оставаться переносимым между поддерживаемыми драйверами БД, поэтому не нужно беспокоиться о специфичном для БД запросе JSON-contains.
:::

### 2. Перевзведение подошедших повторов

Перед вычитыванием тот же такт переотправляет любую доставку, которая **не-терминальна и подошла по времени** — `status IN ('pending','failed')`, `next_retry_at IS NOT NULL` и `next_retry_at <= now()`. Терминальные доставки (`delivered`, `dead`) пропускаются.

Эта «зачистка подошедших повторов» — **единственное**, что перевзводит проваленную доставку. Задача `DeliverWebhook` **никогда не самоотпускается** обратно в очередь. Этот дизайн с единственным владельцем намеренный: работающий воркер и запланированный relay не могут оба перевзвести одну и ту же проваленную строку, поэтому нет двойного POST и нет гонки за `attempts`. Relay в любом случае нужен для вычитывания outbox, поэтому он заодно служит естественным heartbeat'ом повторов.

::: warning Планируйте без пересечений
Запускайте relay по короткому расписанию (или как долгоживущий цикл). Поскольку зачистка повторов перевзводит подошедшие строки, планируйте её с `withoutOverlapping()`, чтобы два такта не могли переотправить одну и ту же подошедшую доставку в один и тот же момент. Chatom регистрирует команду, но **не** планирует её за вас — встройте её в планировщик вашего приложения.
:::

```php
// app/Console/Kernel.php (or routes/console.php / bootstrap/app.php in Laravel 11+)
$schedule->command('chatom:relay')->everyMinute()->withoutOverlapping();
$schedule->command('chatom:prune')->daily();
```

## Доставка: at-least-once, backoff, DLQ

`Chatom\Jobs\DeliverWebhook` доставляет **одну** `WebhookDelivery` на её эндпоинт через подписанный HTTP `POST`. Она идемпотентна по строке доставки: задача для уже терминальной доставки (`delivered` или `dead`) — это no-op, поэтому повторный диспатч никогда не доставляет дважды.

Запрос:

```php
Http::timeout(Config::webhookTimeout()) // chatom.webhooks.timeout, default 10s
    ->withHeaders([
        'Content-Type'       => 'application/json',
        'X-Chatom-Event'     => $delivery->event,                    // e.g. "message.created"
        'X-Chatom-Signature' => $dispatcher->sign($body, $endpoint->signing_secret),
    ])
    ->withBody($body, 'application/json')
    ->post($endpoint->url);
```

Результат управляет небольшим конечным автоматом на строке доставки:

| Результат | Эффект на доставку | Эффект на эндпоинт |
|---|---|---|
| **2xx** | `status = delivered`, `attempts++`, `next_retry_at = null`, `last_error = null` | `last_triggered_at = now()`, `failure_count` сброшен в `0` |
| **не-2xx или исключение транспорта**, попытки остались | `status = failed`, `attempts++`, `next_retry_at = now() + backoff`, записан `last_error` | — |
| **не-2xx или исключение транспорта**, бюджет исчерпан | `status = dead` (DLQ), `attempts++`, `next_retry_at = null`, записан `last_error` | `failure_count++`, авто-отключение за порогом |

«Успешно» означает HTTP **2xx** (`$response->successful()`). Любой другой статус или брошенная ошибка транспорта (timeout, connection refused, DNS) считается проваленной попыткой.

### Экспоненциальный backoff

После проваленной попытки следующий повтор паркуется на `now() + backoff`, где задержка берётся из настроенного расписания по индексу 1-based номера попытки. Расписание по умолчанию — `[10, 30, 60, 300]` секунд; как только попытки выходят за хвост, **последняя** запись ограничивает каждое дальнейшее ожидание.

Доставка повторяется, пока `attempts < chatom.webhooks.max_attempts` (по умолчанию `5`). Именно зачистка подошедших повторов в relay фактически переотправляет припаркованную `failed`-строку, когда `next_retry_at` прошёл — задача не планирует себя сама.

### Очередь dead-letter

Когда бюджет попыток исчерпан (`attempts >= max_attempts`), доставка паркуется в **`dead`** с `next_retry_at = null`. Мёртвые доставки терминальны: relay никогда не перевзводит их, а задача делает no-op при повторном входе. Они остаются в `chatom_webhook_deliveries` (с финальным `last_error`) для инспекции, пока не будут вычищены, формируя запрашиваемую очередь dead-letter.

```php
// Inspect dead-lettered deliveries
use Chatom\Models\Webhooks\WebhookDelivery;

WebhookDelivery::query()
    ->where('status', 'dead')
    ->latest()
    ->get(['endpoint_id', 'event', 'attempts', 'last_error', 'created_at']);
```

### Авто-отключение эндпоинта (circuit breaker)

Успешная доставка сбрасывает `failure_count` эндпоинта в `0`. Каждый раз, когда доставка на этот эндпоинт уходит в dead-letter, `failure_count` инкрементируется. Как только он достигает `chatom.webhooks.disable_after_failures` (по умолчанию `10`) **подряд идущих** провалов, `is_active` эндпоинта переключается в `false`, и relay перестаёт рассылать ему новые события. Это circuit breaker против безнадёжно сломанного приёмника — он защищает и вашу очередь, и приёмник от лавины обречённых повторов.

::: warning Повторное включение отключённого эндпоинта
Авто-отключение не отменяется автоматически. Почините приёмник, затем установите `is_active = true` (и опционально сбросьте `failure_count = 0`) на строке `WebhookEndpoint`, чтобы возобновить доставку.
:::

```php
use Chatom\Models\Webhooks\WebhookEndpoint;

$endpoint->forceFill([
    'is_active'     => true,
    'failure_count' => 0,
])->save();
```

## Подпись и проверка

Каждая доставка `POST` несёт два заголовка, которые ваш приёмник должен использовать:

- **`X-Chatom-Event`** — wire-имя события (напр. `message.created`), чтобы вы могли маршрутизировать без разбора тела.
- **`X-Chatom-Signature`** — hex-дайджест **HMAC-SHA256** от **точного сырого JSON-тела**, с ключом из `signing_secret` этого эндпоинта.

Подпись вычисляется по байт-в-байт телу, которое отправляется, поэтому проверка на вашей стороне должна хешировать **сырое тело запроса** (а не перекодированную копию):

```php
// Chatom\Services\Webhooks\WebhookDispatcher::sign()
hash_hmac(algo: 'sha256', data: $body, key: $secret);
```

### Пример проверки на приёмнике

::: code-group

```php [Laravel receiver]
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

Route::post('/webhooks/chatom', function (Request $request) {
    $secret = config('services.chatom.webhook_secret');

    // Hash the RAW body, byte-for-byte, exactly as chatom signed it.
    $expected = hash_hmac('sha256', $request->getContent(), $secret);
    $provided = (string) $request->header('X-Chatom-Signature');

    // Constant-time compare to avoid timing leaks.
    if (! hash_equals($expected, $provided)) {
        abort(Response::HTTP_UNAUTHORIZED, 'Invalid signature');
    }

    $event   = $request->header('X-Chatom-Event'); // e.g. "message.created"
    $payload = $request->json()->all();

    match ($event) {
        'message.created' => handleMessageCreated($payload),
        'channel.created' => handleChannelCreated($payload),
        default           => null,
    };

    // Return 2xx promptly so chatom marks the delivery delivered.
    return response()->noContent();
});
```

```php [Plain PHP receiver]
$secret  = getenv('CHATOM_WEBHOOK_SECRET');
$body    = file_get_contents('php://input');
$expected = hash_hmac('sha256', $body, $secret);
$provided = $_SERVER['HTTP_X_CHATOM_SIGNATURE'] ?? '';

if (! hash_equals($expected, $provided)) {
    http_response_code(401);
    exit('Invalid signature');
}

$event   = $_SERVER['HTTP_X_CHATOM_EVENT'] ?? '';
$payload = json_decode($body, true);

// ... handle, then 2xx ...
http_response_code(204);
```

:::

::: tip Чек-лист приёмника
- **Проверяйте подпись** через `hash_equals` (constant-time) против **сырого** тела.
- **Возвращайте 2xx быстро.** Любой не-2xx триггерит повтор; медленный ответ может упереться в таймаут доставки (`chatom.webhooks.timeout`, по умолчанию 10s) и засчитаться как провал.
- **Будьте идемпотентны.** Доставка — **at-least-once** — одно и то же событие может законно прийти больше одного раза (напр. повтор после того, как ваш 2xx потерялся по дороге). Дедуплицируйте по стабильному ключу из payload (такому как `message_id`).
- **Делайте тяжёлую работу асинхронно.** Сначала подтвердите, затем обработайте в собственной очереди.
:::

## Удержание истории: `chatom:prune`

Отстоявшаяся обвязка вебхуков накапливается. `chatom:prune` высвобождает её, оставляя только историю старше окна удержания. **Активная работа никогда не затрагивается** — удаляются только полностью отстоявшиеся строки:

- **Строки outbox** со `status = 'dispatched'` старше отсечки.
- **Доставки** со `status IN ('delivered','dead')` старше отсечки.

Доставки `pending` / `failed` и строки outbox `pending` всегда сохраняются, независимо от возраста, поэтому ничего «в полёте» никогда не выметается из-под relay.

```bash
php artisan chatom:prune              # use chatom.webhooks.retention_days (default 30)
php artisan chatom:prune --days=7     # override the window
```

Отсечка — это `now()->subDays($days)`, сравниваемая с `created_at` каждой строки. Запускайте по ежедневному расписанию.

## Список событий вебхуков

События, на которые можно подписать эндпоинт, — это кейсы `Chatom\Enums\Webhooks\WebhookEvent`. Строковое значение — это одновременно wire-имя, несомое в `X-Chatom-Event` / payload, и значение, которое вы перечисляете в массиве `events` эндпоинта.

| Кейс enum | Wire-значение |
|---|---|
| `MessageCreated` | `message.created` |
| `MessageUpdated` | `message.updated` |
| `MessageDeleted` | `message.deleted` |
| `ChannelCreated` | `channel.created` |
| `ChannelUpdated` | `channel.updated` |
| `MemberAdded` | `member.added` |
| `MemberRemoved` | `member.removed` |
| `ReactionAdded` | `reaction.added` |
| `MessageRead` | `message.read` |

::: warning Подключённые события
Enum `WebhookEvent` определяет полный словарь, но в комплектном core-конвейере автоматически помещается только `message.created` (пайпом отправки `TriggerWebhooks`). Остальные события — полноправные члены протокола; помещайте их из собственных слушателей или пайпов, вызывая `WebhookDispatcher::dispatch()` с соответствующим кейсом. См. [события и консольные команды](/ru/reference/events-and-commands) — доменные события, на которые можно подцепиться.
:::

## Регистрация эндпоинта

В core нет REST-поверхности для управления эндпоинтами — управляйте строками `WebhookEndpoint` напрямую (сидеры, кастомный админ-экран, tinker). Сгенерируйте стойкий `signing_secret` и передайте его приёмнику вне канала.

```php
use Chatom\Models\Webhooks\WebhookEndpoint;
use Illuminate\Support\Str;

WebhookEndpoint::query()->create([
    'url'            => 'https://example.test/webhooks/chatom',
    'events'         => ['message.created', 'channel.created'],
    'signing_secret' => Str::random(64),
    'is_active'      => true,
    'failure_count'  => 0,
]);
```

::: tip Кастомные модели и таблицы
Модели и имена таблиц эндпоинтов, доставок и outbox полностью настраиваются под `chatom.models.*` и `chatom.table_names.*`. Резолвите их через `Chatom\Support\Config::model('webhook_endpoint')` и т.д., а не ссылаясь на классы по умолчанию напрямую, чтобы ваши переопределения учитывались. См. [конфигурацию](/ru/guide/configuration).
:::

## Конфигурация

Все настраиваемые параметры вебхуков живут под ключом `webhooks` файла `config/chatom.php`:

| Ключ | Env | По умолчанию | Назначение |
|---|---|---|---|
| `webhooks.timeout` | `CHATOM_WEBHOOK_TIMEOUT` | `10` | HTTP-таймаут (секунды) для одного POST-доставки. |
| `webhooks.max_attempts` | `CHATOM_WEBHOOK_MAX_ATTEMPTS` | `5` | Всего попыток до ухода доставки в dead-letter. |
| `webhooks.backoff` | — | `[10, 30, 60, 300]` | Задержка повтора (секунды) по попытке; последняя запись ограничивает. |
| `webhooks.disable_after_failures` | `CHATOM_WEBHOOK_DISABLE_AFTER` | `10` | Подряд идущих dead-letter до авто-отключения эндпоинта. |
| `webhooks.retention_days` | `CHATOM_WEBHOOK_RETENTION_DAYS` | `30` | Возраст, после которого `chatom:prune` высвобождает отстоявшиеся строки. |

## Сводка end-to-end

1. Сообщение отправляется. Внутри одной транзакции `PersistMessage` записывает сообщение, а `TriggerWebhooks` помещает строку outbox (`message.created`, идемпотентно по `event_id`). Оба коммитятся вместе либо откатываются вместе.
2. `chatom:relay` тикает: он перевзводит подошедшие повторы, затем захватывает строки outbox в статусе pending под блокировкой строк, переключает их в `dispatched` и создаёт по одной `WebhookDelivery` + задаче `DeliverWebhook` на каждый подписанный активный эндпоинт.
3. `DeliverWebhook` делает POST подписанного payload (`X-Chatom-Signature`, `X-Chatom-Event`). 2xx → `delivered`, и счётчик провалов эндпоинта сбрасывается. Иначе доставка паркуется в `failed` с backoff `next_retry_at` (relay перевзводит её), пока бюджет попыток не исчерпан, затем `dead` (DLQ), и счётчик провалов эндпоинта растёт — авто-отключая его за порогом.
4. Ваш приёмник проверяет HMAC по сырому телу, дедуплицирует и быстро возвращает 2xx.
5. `chatom:prune` высвобождает отстоявшийся outbox и историю терминальных доставок за окном удержания.

## Связанное

- [Realtime-broadcasting](/ru/realtime/broadcasting) — low-latency, best-effort родственный канал.
- [События и консольные команды](/ru/reference/events-and-commands) — доменные события и полный список команд.
- [Конфигурация](/ru/guide/configuration) — модели, имена таблиц и обвязка драйверов.
- [Панели](/ru/concepts/panels) — изоляция по панелям, которую несёт колонка `panel` в outbox.
