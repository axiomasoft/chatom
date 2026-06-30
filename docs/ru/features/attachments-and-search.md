---
title: Вложения и поиск
---

# Вложения и поиск

Две read/write-возможности, надстроенные над доменом сообщений: **вложения** позволяют клиенту один раз загрузить бинарный файл (за заменяемым [StorageDriver](/ru/reference/drivers)), а затем сослаться на его метаданные при отправке сообщения; **поиск** выполняет полнотекстовый запрос по телам сообщений в рамках канала за заменяемым [SearchDriver](/ru/reference/drivers). Обе возможности — тонкие HTTP-входы поверх panel-aware сервисов: ни Eloquent, ни логики хранилища в контроллерах нет.

## Вложения

Загрузка по замыслу выполняется в **два шага**: бинарные данные никогда не передаются внутри запроса на отправку сообщения. Сначала вы загружаете файл, получаете небольшой объект метаданных, а затем подставляете этот объект в `attachments[]` при отправке сообщения.

```
POST channels/{id}/attachments   ──▶  { type, url, size_bytes, name, meta }
                                          │
                                          ▼
POST channels/{id}/messages      ◀──  attachments: [ { type, url, size_bytes, ... } ]
```

Так запросы на отправку сообщения остаются небольшими и идемпотентными, слой хранилища сам владеет (устойчивым к коллизиям) именем файла, а одни и те же правила валидации применяются и на этапе загрузки, и снова на этапе отправки — успешно загруженный файл не может быть отклонён при отправке из-за типа или размера.

### Эндпоинт загрузки

```
POST {prefix}/channels/{channel}/attachments
```

Префикс маршрута по умолчанию — `api/v1/chatom` (настраивается через `CHATOM_ROUTE_PREFIX`). Как и любой маршрут chatom, он проходит через базовый middleware (`chatom.route.middleware`, по умолчанию `['api']`) плюс `chatom.user`, который разрешает действующего [Chatable](/ru/concepts/members-and-grants) и возвращает `401`, если разрешить его не удаётся.

Имя маршрута: `chatom.channels.attachments` → `AttachmentController@store`.

**Запрос** — `multipart/form-data` с единственным обязательным полем `file`:

| Поле | Тип | Примечания |
|-------|------|-------|
| `file` | file (обязательно) | Загружаемый файл. Дешёвый потолок в килобайтах выводится из `chatom.attachments.max_size.default` для правила `max:` в FormRequest; авторитетная per-type, panel-aware проверка выполняется в сервисе. |
| `panel` | string (опционально) | Селектор панели, передаваемый в запросе. Опустите для панели по умолчанию. |

::: code-group

```bash [cURL]
curl -X POST https://app.test/api/v1/chatom/channels/01J.../attachments \
  -H "Authorization: Bearer <token>" \
  -F "file=@./photo.png"
```

```php [PHP (HTTP-клиент)]
$metadata = Http::withToken($token)
    ->attach('file', file_get_contents('photo.png'), 'photo.png')
    ->post('https://app.test/api/v1/chatom/channels/01J.../attachments')
    ->json();
```

:::

**Ответ** — `201 Created` с метаданными вложения (форма `AttachmentResource` поверх value-объекта `AttachmentData`):

```json
{
  "data": {
    "type": "image",
    "url": "https://cdn.test/chatom/default/01J.../9f1c....png",
    "size_bytes": 84213,
    "name": "photo.png",
    "meta": {}
  }
}
```

::: tip Бинарные данные остаются за драйвером
Назад возвращаются только разрешённый `url`/локатор, `type`, `size_bytes`, `name` и `meta`. Сами байты живут за `StorageDriver` — домен сохраняет только метаданные.
:::

### Что делает контроллер

`AttachmentController@store` намеренно тонкий. По порядку:

1. **Разрешает канал** через panel-aware сервис каналов (`Chatom::channels()->find()`); `404 channel_not_found`, если канала нет.
2. **Авторизует** — актор должен иметь право *видеть* канал (членство). Не-участник получает `403 not_a_member`. Загрузка — это запись, но шлюзом доступа служит членство.
3. **Проверяет фичу** — на панели канала должна быть включена возможность `attachments`; иначе `422 attachments_disabled`.
4. **Передаёт управление** в `AttachmentService::upload()`, который валидирует и сохраняет, после чего возвращает `AttachmentResource` со статусом `201`.

В контроллере нет ни вызовов Eloquent, ни логики хранилища.

### `AttachmentService::upload()` — MIME → тип, валидация, хранение

```php
public function upload(Channel $channel, UploadedFile $file, ?string $panel = null): AttachmentData
```

Сервис — это read-only вычислитель поверх настроек панели и драйвера хранилища; он не сохраняет ни одну доменную сущность. Он делает четыре вещи:

**1. Выводит тип из MIME файла.** Заявленный клиентом тип при загрузке никогда не используется; тип выводится из `UploadedFile::getMimeType()`:

| Префикс MIME | `AttachmentType` |
|-------------|------------------|
| `image/*` | `image` |
| `video/*` | `video` |
| `audio/*` | `voice` |
| всё остальное | `document` |

::: warning Четыре вида медиа
`AttachmentType` — это ровно `image`, `document`, `voice`, `video`. Обратите внимание: `audio/*` отображается в **`voice`** (а не «audio»), и отдельного обобщённого случая `file` нет — не-медиа загрузки становятся `document`.
:::

**2. Проверяет, что тип разрешён.** Сверяясь со списком `attachments.allowed_types` панели. Пустой список (значение по умолчанию) разрешает все типы. Недопустимый тип бросает `MessageRejectedException` → `422 message_rejected` с причиной `attachment_type_not_allowed`.

**3. Проверяет, что размер в пределах лимита.** Сверяясь с per-type потолком в байтах из `attachments.max_size`, с откатом к ключу `default`. Нулевой или не заданный лимит означает *без ограничений*. Слишком большой файл бросает `AttachmentTooLargeException` → `413 attachment_too_large`, передавая в теле как лимит, так и фактический размер.

**4. Сохраняет бинарные данные** через panel-aware `StorageDriver` под per-panel, per-channel префиксом пути:

```
chatom/{panel-slug}/{channel-key}/{driver-chosen-filename}
```

Сервис задаёт только префикс директории; драйвер сам добавляет своё устойчивое к коллизиям имя файла. Возвращаемый `AttachmentData` несёт `type`, `url`, `sizeBytes`, исходное клиентское имя и пустой массив `meta` (ширина/высота/длительность/осциллограмма — забота потребителя; заполните `meta` сами перед отправкой, если хотите их сохранить).

::: tip Те же правила, что и в пайплайне отправки
Проверки типа/размера здесь зеркалят send-pipe `ValidateAttachments` — те же ключи конфигурации (`attachments.allowed_types`, `attachments.max_size`), те же исключения и коды ошибок. Именно этот контракт делает round trip «загрузка → отправка» безопасным: проваладированная загрузка не будет повторно отклонена по типу или размеру при отправке. См. [Пайплайн сообщений](/ru/advanced/extending#custom-send-pipeline-pipes).
:::

### Прикрепление при отправке сообщения

Ответ на загрузку — это ровно та форма, которую вы кладёте в `attachments[]` в запросе на отправку сообщения. `SendMessageRequest` валидирует каждый элемент:

| Поле | Правило |
|-------|------|
| `attachments.*.type` | required, string |
| `attachments.*.url` | required, string |
| `attachments.*.size_bytes` | required, integer, `min:0` |
| `attachments.*.name` | optional, nullable string |
| `attachments.*.meta` | optional, array |

Сообщение может нести вложения **без** тела — `body` имеет правило `required_without:attachments`.

```json
// POST channels/{id}/messages
{
  "attachments": [
    {
      "type": "image",
      "url": "https://cdn.test/chatom/default/01J.../9f1c....png",
      "size_bytes": 84213,
      "name": "photo.png",
      "meta": {}
    }
  ]
}
```

При отправке они становятся экземплярами `AttachmentData` внутри `SendMessageData`, и пайп `ValidateAttachments` перепроверяет тип и размер по панели перед тем, как сообщение будет сохранено.

### StorageDriver — точка замены (swap seam)

```php
interface StorageDriver
{
    public function store(UploadedFile $file, string $path): string; // returns url/locator
    public function delete(string $url): bool;
    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string;
}
```

Встроенные реализации:

| Имя | Класс | Поведение |
|------|-------|-----------|
| `flysystem` (по умолчанию) | `FlysystemStorageDriver` | Пишет на настроенный диск через Laravel `Storage` (Flysystem). Сохраняет под именем файла из UUID, сохраняя исходное расширение — клиентское имя для пути никогда не используется. Возвращает `disk->url(...)`. `temporaryUrl()` подписывает URL на дисках, которые это поддерживают, и деградирует до обычного URL на тех, что не поддерживают (например, local-драйвер). |
| `null` | `NullStorageDriver` | Fail-fast заглушка: `store()` бросает `StorageDriverUnavailableException`, а не сохраняет фантомный локатор. `delete()` — no-op (`false`); `temporaryUrl()` — сквозной проброс identity. |

Активный драйвер задаётся в `chatom.drivers.storage` (env `CHATOM_STORAGE`, по умолчанию `flysystem`) и переопределяется per panel через `driver('storage', '<name>')`. Диск Flysystem — это `chatom.attachments.disk` (env `CHATOM_ATTACHMENTS_DISK`), с откатом к диску приложения по умолчанию, когда он не задан — так один и тот же код работает с local, S3 или любым адаптером Flysystem.

### Конфигурация вложений

```php
// config/chatom.php
'drivers' => [
    'storage' => env('CHATOM_STORAGE', 'flysystem'), // flysystem|null
],

'attachments' => [
    'disk' => env('CHATOM_ATTACHMENTS_DISK'), // null = app default disk
    'allowed_types' => [],                    // empty = allow all AttachmentType values
    'max_size' => [
        'default' => 25 * 1024 * 1024,        // 25 MB; per-type keys override
    ],
],
```

Per-type переопределения используют значение `AttachmentType` в качестве ключа, например:

```php
'max_size' => [
    'default' => 25 * 1024 * 1024,
    'image'   => 10 * 1024 * 1024,
    'video'   => 100 * 1024 * 1024,
],
```

Всё — `allowed_types`, `max_size`, драйвер хранилища и флаг возможности `attachments` — разрешается per panel; см. [Панели](/ru/concepts/panels).

### Ответы с ошибками (вложения)

| Условие | Статус | Код `error` |
|-----------|--------|--------------|
| Неизвестный канал | `404` | `channel_not_found` |
| Актор не участник канала | `403` | `not_a_member` |
| Возможность `attachments` выключена для панели | `422` | `attachments_disabled` |
| Тип вне allow-list панели | `422` | `message_rejected` (причина `attachment_type_not_allowed`) |
| Файл превышает per-type / default лимит размера | `413` | `attachment_too_large` |
| Драйвер хранилища — `null` | (драйвер бросает `StorageDriverUnavailableException`) | — |

Все ошибки chatom используют общую JSON-форму `{ "error": "<code>", "message": "<human-readable>" }`.

## Поиск

Полнотекстовый поиск по телам сообщений в рамках канала, сначала самые новые, за заменяемым `SearchDriver`. Для поиска от актора требуется лишь право *видеть* канал.

### Эндпоинт поиска

```
GET {prefix}/channels/{channel}/search?q=<term>&limit=<n>
```

Имя маршрута: `chatom.channels.search` → `SearchController@index`.

| Query-параметр | Примечания |
|-------------|-------|
| `q` | Поисковый запрос. Отсутствующий/пустой/из одних пробелов запрос даёт пустой результат (без ошибки). |
| `limit` | Опционально. Ограничивается значением `chatom.pagination.max_limit` (100); при отсутствии берётся `chatom.pagination.default_limit` (50). |
| `panel` | Опциональный селектор панели. |

**Запрос:**

```bash
curl -G https://app.test/api/v1/chatom/channels/01J.../search \
  -H "Authorization: Bearer <token>" \
  --data-urlencode "q=invoice" \
  --data-urlencode "limit=20"
```

**Ответ** — коллекция `MessageResource` из подходящих сообщений (та же форма, что и у эндпоинта истории сообщений), сначала самые новые:

```json
{
  "data": [
    { "id": "01J...", "channel_id": "01J...", "body": "the invoice is attached", "...": "..." }
  ]
}
```

### Что делает контроллер

`SearchController@index` зеркалит другие read-эндпоинты:

1. **Разрешает канал** (panel-aware); `404 channel_not_found`, если его нет.
2. **Авторизует** — актор должен иметь право видеть канал; не-участник получает `403 not_a_member`.
3. **Запускает** `SearchService::search()` с обрезанным `q` и ограниченным `limit` и возвращает попадания через `MessageResource`.

### `SearchService` — диспетчеризация драйвера и гидрация

```php
public function search(Channel $channel, string $query, ?int $limit = null): Collection
```

Сервис — read-only вычислитель поверх настроенного `SearchDriver`. Он:

1. Читает **панель** канала из его дискриминатора и разрешает переопределение драйвера `search` для этой панели (панель `??` глобально).
2. Вызывает `search(channelId, query, limit)` драйвера.
3. **Нормализует обе формы результата в модели `Message`**, чтобы HTTP-слой всегда видел модели:
   - Драйвер, возвращающий уже гидрированные модели `Message` (драйвер по умолчанию `DatabaseSearchDriver`), пробрасывается без изменений.
   - У драйвера, возвращающего скалярные id (внешний движок вроде Manticore/Meilisearch), каждый id разрешается через read-репозиторий (panel-aware). Id, чьей строки больше нет, **отбрасываются**, так что устаревший внешний индекс никогда не покажет фантомное попадание.

`limit` ограничивается значением `pagination.max_limit`, по умолчанию `pagination.default_limit` — та же граница, что применяет каждый list-эндпоинт.

### SearchDriver — точка замены (swap seam)

```php
interface SearchDriver
{
    public function indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void;
    public function deleteMessage(string $messageId): void;

    /** @return Collection<int, mixed>  Message models or scalar ids */
    public function search(string $channelId, string $query, int $limit = 20): Collection;
}
```

Контракт работает со скалярными идентификаторами — он не должен зависеть от Eloquent. Встроенные реализации:

| Имя | Класс | Поведение |
|------|-------|-----------|
| `database` (по умолчанию) | `DatabaseSearchDriver` | Без инфраструктуры: таблица сообщений **и есть** индекс. `indexMessage`/`deleteMessage` — намеренные no-op (строка уже существует / удаление следует за строкой сообщения). `search()` выполняет ограниченное каналом, регистронезависимое совпадение по подстроке и возвращает гидрированные модели `Message`. |
| `null` | `NullSearchDriver` | No-op драйвер, возвращающий пустую коллекцию. |

Активный драйвер задаётся в `chatom.drivers.search` (env `CHATOM_SEARCH`, по умолчанию `database`) и переопределяется per panel через `driver('search', '<name>')`.

### Как сопоставляет Database-драйвер

Драйвер по умолчанию предпочитает **переносимость мощности**. Его запрос — это `LIKE %term%` с двумя намеренными условиями, чтобы он вёл себя одинаково на SQLite, PostgreSQL и MySQL:

- `LOWER(body) LIKE LOWER(?)` — переносимая регистронезависимость (в частности, `LIKE` в PostgreSQL по умолчанию регистрозависим).
- `ESCAPE '\'` — без явного escape-символа у SQLite/PostgreSQL нет значения по умолчанию, поэтому пользовательский запрос с буквальным `_` или `%` (например, `file_name`, `50%`) трактовал бы их как wildcard-ы и никогда не находил бы совпадений. Драйвер сначала экранирует в запросе `\`, `%`, `_`.

Строки ограничиваются по `channel_id`, фильтруются по непустым телам, упорядочиваются от новых к старым (`created_at` desc, затем key desc) и обрезаются до `limit`. Пустой запрос / запрос из пробелов сразу замыкается на пустую коллекцию.

::: warning Компромисс Database-драйвера
`LIKE` даёт вам точное совпадение по подстроке **без ранжирования и без устойчивости к опечаткам**. Для оценки релевантности или нечёткого совпадения подключите специализированный драйвер-движок (Manticore/Meilisearch). Они реализовали бы `indexMessage`/`deleteMessage` для питания внешнего индекса и возвращали бы скалярные id из `search()` — которые `SearchService` затем гидрирует и очищает от устаревших за вас. Per-engine PostgreSQL-драйвер вместо этого использовал бы `ILIKE` / `pg_trgm`, но это оптимизация поверх данного переносимого базиса.
:::

::: tip Panel awareness при чтении
Database-драйвер разрешает модель сообщения через карту моделей **панели по умолчанию**, поэтому per-panel подкласс `Message` на собственной таблице ищется корректно. Per-panel аргумент `$panel` пока не входит в контракт `SearchDriver` — его прокинут сюда, как только добавят.
:::

### Ответы с ошибками (поиск)

| Условие | Статус | Код `error` |
|-----------|--------|--------------|
| Неизвестный канал | `404` | `channel_not_found` |
| Актор не участник канала | `403` | `not_a_member` |
| Пустой `q` / из одних пробелов | `200` | — (пустой результат) |

## См. также

- [Справочник по драйверам](/ru/reference/drivers) — полные контракты StorageDriver / SearchDriver и их регистрация
- [Панели](/ru/concepts/panels) — возможности, драйверы и настройки per panel
- [Пайплайн сообщений](/ru/advanced/extending#custom-send-pipeline-pipes) — где `ValidateAttachments` выполняется при отправке
- [Справочник REST API](/ru/reference/rest-api) — полная поверхность маршрутов и сопоставление кодов ошибок
