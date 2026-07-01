---
title: Справочник REST API
description: Полная HTTP-поверхность над чат-доменом chatom — аутентификация, все эндпоинты, форматы запросов/ответов, контракт ошибок и курсорная пагинация.
outline: [2, 3]
---

# Справочник REST API

chatom поставляет полную headless REST-поверхность над чат-доменом: тонкие контроллеры, валидация через Laravel `FormRequest`, ответы в виде `JsonResource` и единое отображение доменных исключений в HTTP-статусы. Каждый маршрут проходит через настроенный базовый middleware (по умолчанию `api`) плюс `chatom.user`, который разрешает действующего [Chatable](/ru/concepts/members-and-grants) и возвращает `401`, если разрешить его не удаётся.

На этой странице описаны все 28 маршрутов **ядра**, сгруппированных по доменам, а также аутентификация, контракт ошибок и курсорная пагинация. Поведение за пределами протокола — гранты по типам каналов, конвейер отправки, вещание — описано в разделах [Концепции](/ru/concepts/channels-and-messages) и [Realtime](/ru/realtime/broadcasting). Пакеты-компаньоны добавляют свою поверхность под тем же префиксом и авторизацией — см. [Эндпоинты пакета forum](#forum-package-endpoints) ниже.

## Базовый URL и имена маршрутов

Все маршруты регистрируются под настраиваемым префиксом и общим префиксом имён `chatom.`.

| Параметр | Ключ конфигурации | По умолчанию |
| --- | --- | --- |
| Префикс URL | `chatom.route.prefix` (`CHATOM_ROUTE_PREFIX`) | `api/v1/chatom` |
| Базовый middleware | `chatom.route.middleware` | `['api']` |
| Middleware аутентификации | добавляется автоматически | `chatom.user` |
| Префикс имени маршрута | фиксированный | `chatom.` |

Таким образом, `POST channels` разрешается в `POST /api/v1/chatom/channels`, имя маршрута `chatom.channels.store`. Стройте URL через `route('chatom.channels.store')`, а не хардкодьте префикс.

::: tip Тип содержимого
Эндпоинты записи принимают тела в формате JSON (`Content-Type: application/json`); эндпоинт загрузки вложений принимает `multipart/form-data`. Отправляйте `Accept: application/json`, чтобы ошибки валидации и доменные ошибки отдавались как JSON (см. [контракт ошибок](#error-contract)).
:::

## Аутентификация

chatom никогда не владеет аутентификацией. Middleware `chatom.user` ([`ResolveChatomUser`](https://github.com/axioma-studio/chatom)) разрешает действующего `Chatable` для каждого защищённого маршрута, кладёт его в атрибут запроса `chatom_user` и передаёт контроллерам. Если актора разрешить не удалось, запрос отклоняется с `401`.

### Как разрешается актор

Разрешение проходит через `UserResolver`:

```php
namespace Chatom\Contracts;

use Illuminate\Http\Request;

interface UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable;

    public function resolveById(string|int $id): ?Chatable;
}
```

- **По умолчанию — `AuthUserResolver`.** Когда `chatom.user.resolver` (`CHATOM_USER_RESOLVER`) равен `null`, действующим `Chatable` становится просто аутентифицированный пользователь guard'а, но только если этот пользователь реализует [`Chatable`](/ru/concepts/members-and-grants). Поиск по id (`resolveById`) идёт через настроенную `chatom.user.model` (`CHATOM_USER_MODEL`); если модель не настроена, разрешение по id возвращает `null`.
- **Кастомный резолвер.** Headless-потребитель (токен-аутентификация, шлюз, сервисная идентичность, бот) привязывает имя собственного класса `UserResolver` в `chatom.user.resolver`. Он может читать актора из чего угодно в запросе — bearer-токена, сессии или заголовка вроде `X-Chatom-Actor`.

::: warning `X-Chatom-Actor` не встроен
Встроенного заголовка `X-Chatom-Actor` **нет**. Это соглашение, используемое *кастомным* `UserResolver` (собственный набор тестов chatom поставляет резолвер, читающий `X-Chatom-Actor`). Чтобы действовать от имени заданного актора, подключите резолвер, отображающий идентичность вашего транспорта в `Chatable`. Примеры на этой странице предполагают наличие такого резолвера и используют `X-Chatom-Actor` исключительно для иллюстрации.
:::

```php
// config/chatom.php — указываем chatom на ваш резолвер
'user' => [
    'resolver' => \App\Chat\HeaderActorResolver::class, // CHATOM_USER_RESOLVER
    'model'    => \App\Models\User::class,              // CHATOM_USER_MODEL
],
```

```php
// Минимальный резолвер на основе заголовка
final class HeaderActorResolver implements \Chatom\Contracts\UserResolver
{
    public function resolveFromRequest(\Illuminate\Http\Request $request): ?\Chatom\Contracts\Chatable
    {
        $id = $request->header('X-Chatom-Actor');

        return $id ? \App\Models\User::find($id) : null;
    }

    public function resolveById(string|int $id): ?\Chatom\Contracts\Chatable
    {
        return \App\Models\User::find($id);
    }
}
```

### Ответ 401

Когда резолвер возвращает что-либо, что не является `Chatable`, middleware прерывает выполнение ещё до контроллера:

```http
HTTP/1.1 401 Unauthorized
Content-Type: application/json
```

```json
{
  "error": "unauthenticated",
  "message": "No chatom actor could be resolved for this request."
}
```

### Авторизация (гранты)

После аутентификации каждый эндпоинт применяет собственную авторизацию, выраженную через политики каналов/сообщений панели (`PanelPolicyResolver`), а для записей, проходящих через сервисы, — через матрицу грантов типа канала:

- **`view` (членство).** Большинство чтений в рамках канала и эфемерных записей требуют лишь, чтобы актор мог *просматривать* канал — то есть быть его участником. Не-участник получает `403 not_a_member`.
- **Гранты действий.** Мутации проверяют конкретный грант (обновление/удаление канала, добавление/удаление участника, редактирование/удаление сообщения, закрепление, реакция). Участник без нужного гранта получает `403 action_not_allowed` (или `403 reaction_not_allowed` для реакций). Матрица грантов определяется для каждого [типа канала](/ru/concepts/channels-and-messages); [панель](/ru/concepts/panels) может переопределить политики.

Столбец **Авторизация** для каждого эндпоинта ниже называет проверку, которую выполняет слой доступа.

## Каналы

### Список каналов

Курсорно-пагинированные каналы, к которым принадлежит актор.

| | |
| --- | --- |
| **Метод / путь** | `GET channels` |
| **Имя маршрута** | `chatom.channels.index` |
| **Авторизация** | аутентифицированный актор (результаты ограничены членствами актора) |

**Параметры запроса**

| Параметр | Тип | Примечания |
| --- | --- | --- |
| `type` | string | Фильтр по типу канала. |
| `panel` | string | Селектор панели (панель по умолчанию, если опущен). |
| `include_archived` | bool | Включать архивные каналы (по умолчанию `false`). |
| `cursor` | string | Курсорная пагинация — см. [Пагинацию](#cursor-pagination). |
| `limit` | int | Размер страницы, ограничен `chatom.pagination.max_limit` (100); по умолчанию `chatom.pagination.default_limit` (50). |

**Ответ** `200` — курсорно-пагинированная коллекция [ресурсов Channel](#channel-resource).

### Создать канал {#create-channel}

| | |
| --- | --- |
| **Метод / путь** | `POST channels` |
| **Имя маршрута** | `chatom.channels.store` |
| **Авторизация** | аутентифицированный актор (становится `Owner` канала) |

**Тело** (`CreateChannelRequest`)

| Поле | Правила | Примечания |
| --- | --- | --- |
| `type` | `required, string` | Ключ в реестре типов каналов. Неизвестный тип → `422 invalid_channel_type`. |
| `name` | `sometimes, nullable, string, max:255` | |
| `panel` | `sometimes, nullable, string` | |
| `member_ids` | `sometimes, array` из `string` | Начальные участники, помимо создателя. |
| `settings` | `sometimes, array` | Переопределения определения типа канала. |
| `extra_data` | `sometimes, array` | Запасной выход в JSONB. |

Создатель — это **разрешённый актор**, а никогда не поле тела запроса — его нельзя подделать.

**Ответ** `201` — [ресурс Channel](#channel-resource).

```bash
curl -X POST https://app.test/api/v1/chatom/channels \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H 'X-Chatom-Actor: 42' \
  -d '{"type":"group","name":"Launch","member_ids":["7","9"]}'
```

### Показать канал

| | |
| --- | --- |
| **Метод / путь** | `GET channels/{channel}` |
| **Имя маршрута** | `chatom.channels.show` |
| **Авторизация** | `view` (членство) — не-участник → `403 not_a_member` |

**Ответ** `200` — [ресурс Channel](#channel-resource). Неизвестный id → `404 channel_not_found`.

### Обновить канал

| | |
| --- | --- |
| **Метод / путь** | `PATCH channels/{channel}` |
| **Имя маршрута** | `chatom.channels.update` |
| **Авторизация** | грант `update` → `403 action_not_allowed` при отказе |

**Тело** (`UpdateChannelRequest`) — изменяемы только презентационные атрибуты; `type`/`id`/владение здесь не редактируются.

| Поле | Правила |
| --- | --- |
| `name` | `sometimes, nullable, string, max:255` |
| `settings` | `sometimes, array` |
| `extra_data` | `sometimes, array` |

**Ответ** `200` — обновлённый [ресурс Channel](#channel-resource).

### Удалить канал

| | |
| --- | --- |
| **Метод / путь** | `DELETE channels/{channel}` |
| **Имя маршрута** | `chatom.channels.destroy` |
| **Авторизация** | грант `delete` → `403 action_not_allowed` при отказе |

Мягко удаляет канал. **Ответ** `204 No Content`.

### Архивировать / разархивировать канал

| | |
| --- | --- |
| **Метод / путь** | `POST channels/{channel}/archive` · `POST channels/{channel}/unarchive` |
| **Имя маршрута** | `chatom.channels.archive` · `chatom.channels.unarchive` |
| **Авторизация** | грант `delete` → `403 action_not_allowed` при отказе |

**Ответ** `200` — [ресурс Channel](#channel-resource) с установленным `archived_at` (архивирование) или очищенным (разархивирование).

## Участники

### Добавить участника

| | |
| --- | --- |
| **Метод / путь** | `POST channels/{channel}/members` |
| **Имя маршрута** | `chatom.channels.members.store` |
| **Авторизация** | грант `addMember` → `403 action_not_allowed` при отказе |

**Тело** (`AddMemberRequest`)

| Поле | Правила | Примечания |
| --- | --- | --- |
| `user_id` | `required, string` | Id целевого актора (идентифицируется исключительно по id). |
| `role` | `sometimes`, enum `MemberRole` | `owner` · `moderator` · `member` · `guest`. По умолчанию `member`. |

**Ответ** `201` — [ресурс Member](#member-resource).

### Удалить участника

| | |
| --- | --- |
| **Метод / путь** | `DELETE channels/{channel}/members/{member}` |
| **Имя маршрута** | `chatom.channels.members.destroy` |
| **Авторизация** | грант `removeMember` → `403 action_not_allowed` при отказе |

`{member}` — это id целевого актора. **Ответ** `204 No Content`.

## Сообщения

### Список сообщений (история)

Курсорно-пагинированная история канала, сначала новые.

| | |
| --- | --- |
| **Метод / путь** | `GET channels/{channel}/messages` |
| **Имя маршрута** | `chatom.messages.index` |
| **Авторизация** | `view` (членство) → `403 not_a_member` |

**Параметры запроса** — `cursor`, `limit` (см. [Пагинацию](#cursor-pagination)).

**Ответ** `200` — курсорно-пагинированная коллекция [ресурсов Message](#message-resource).

### Отправить сообщение {#send-message}

| | |
| --- | --- |
| **Метод / путь** | `POST channels/{channel}/messages` |
| **Имя маршрута** | `chatom.messages.store` |
| **Авторизация** | `view` (членство) на слое доступа; грант отправки, ограничение частоты, проверки содержимого и вложений выполняются внутри [конвейера отправки](/ru/concepts/channels-and-messages) |

**Тело** (`SendMessageRequest`)

| Поле | Правила | Примечания |
| --- | --- | --- |
| `body` | `required_without:attachments, nullable, string` | Требуется либо тело, либо хотя бы одно вложение. |
| `type` | `sometimes`, enum `MessageType` | `regular` · `system` · `ephemeral` · `error` · `deleted`. По умолчанию `regular`. |
| `reply_to_id` | `sometimes, nullable, string` | |
| `parent_id` | `sometimes, nullable, string` | Корень треда. |
| `client_message_id` | `sometimes, nullable, string` | Идемпотентность / корреляция эхо. |
| `silent` | `sometimes, boolean` | Подавляет уведомления / инкремент непрочитанных. |
| `mentions` | `sometimes, array` из `string` | Id упомянутых акторов (конвейер также парсит упоминания из тела). |
| `attachments` | `sometimes, array` | Каждый элемент ссылается на уже загруженный бинарник (см. [Вложения](#attachments)). |
| `attachments.*.type` | `required, string` | `AttachmentType`: `image` · `document` · `voice` · `video`. |
| `attachments.*.url` | `required, string` | URL, возвращённый эндпоинтом загрузки. |
| `attachments.*.size_bytes` | `required, integer, min:0` | |
| `attachments.*.name` | `sometimes, nullable, string` | |
| `attachments.*.meta` | `sometimes, array` | ширина/высота/длительность/и т. д. |
| `extra_data` | `sometimes, array` | |

Канал и отправитель берутся из маршрута и разрешённого актора, а никогда не из тела запроса.

**Ответ** `201` — [ресурс Message](#message-resource).

Сбои, управляемые конвейером, отображаются в коды статуса: заветованное/отфильтрованное сообщение → `422 message_rejected`, slow-mode → `429 rate_limit_exceeded` (с `Retry-After`), запрещённое/слишком большое вложение → `422 attachments_disabled` / `413 attachment_too_large`. См. [таблицу исключений](#exception-status-table).

```bash
curl -X POST https://app.test/api/v1/chatom/channels/01J.../messages \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H 'X-Chatom-Actor: 42' \
  -d '{"body":"Hi @sam","mentions":["7"],"client_message_id":"c-1001"}'
```

### Редактировать сообщение

| | |
| --- | --- |
| **Метод / путь** | `PATCH messages/{message}` |
| **Имя маршрута** | `chatom.messages.update` |
| **Авторизация** | `update` (собственное сообщение + грант редактирования) → `403 action_not_allowed` при отказе |

**Тело** (`EditMessageRequest`)

| Поле | Правила | Примечания |
| --- | --- | --- |
| `body` | `required, string` | |
| `extra_data` | `sometimes, nullable, array` | `null` / отсутствие оставляет его без изменений. |

**Ответ** `200` — [ресурс Message](#message-resource) с проставленным `edited_at`. Неизвестный id → `404 message_not_found`.

### Удалить сообщение

| | |
| --- | --- |
| **Метод / путь** | `DELETE messages/{message}` |
| **Имя маршрута** | `chatom.messages.destroy` |
| **Авторизация** | `delete` (грант на собственное против любого сообщения) → `403 action_not_allowed` при отказе |

**Параметры запроса / тело**

| Параметр | Тип | Примечания |
| --- | --- | --- |
| `scope` | `DeleteScope` | `self` (скрыть только для актора) или `everyone` (удалить для всех участников). По умолчанию `self`. |

Мягко удаляет сообщение. **Ответ** `204 No Content`.

## Реакции

### Добавить реакцию

| | |
| --- | --- |
| **Метод / путь** | `POST messages/{message}/reactions` |
| **Имя маршрута** | `chatom.reactions.store` |
| **Авторизация** | проверяется сервисом (членство + флаг + грант) → `403 reaction_not_allowed` при отказе |

**Тело** (`AddReactionRequest`)

| Поле | Правила |
| --- | --- |
| `emoji` | `required, string, max:64` |

Идемпотентно: повторное добавление того же эмодзи возвращает существующую реакцию, не порождая дублирующее событие.

**Ответ** `201` — [ресурс Reaction](#reaction-resource). Неизвестное сообщение → `404 message_not_found`.

### Удалить реакцию

| | |
| --- | --- |
| **Метод / путь** | `DELETE messages/{message}/reactions` |
| **Имя маршрута** | `chatom.reactions.destroy` |
| **Авторизация** | проверяется сервисом |

**Тело** — то же поле `emoji`, что и при добавлении. Идемпотентно. **Ответ** `204 No Content`.

## Закрепления

### Закрепить сообщение

| | |
| --- | --- |
| **Метод / путь** | `POST messages/{message}/pin` |
| **Имя маршрута** | `chatom.pins.store` |
| **Авторизация** | проверяется сервисом (членство + грант `PinMessage`) → `403 action_not_allowed` для участника без гранта |

Идемпотентно. **Ответ** `201` — [ресурс Pin](#pin-resource). Неизвестное сообщение → `404 message_not_found`.

### Открепить сообщение

| | |
| --- | --- |
| **Метод / путь** | `DELETE messages/{message}/pin` |
| **Имя маршрута** | `chatom.pins.destroy` |
| **Авторизация** | проверяется сервисом |

Идемпотентно. **Ответ** `204 No Content`.

### Список закреплений

| | |
| --- | --- |
| **Метод / путь** | `GET channels/{channel}/pins` |
| **Имя маршрута** | `chatom.channels.pins` |
| **Авторизация** | `view` (членство) → `403 not_a_member` |

**Параметры запроса** — `cursor`, `limit`.

**Ответ** `200` — курсорно-пагинированная коллекция [ресурсов Pin](#pin-resource), каждый с жадно загруженным закреплённым `message`.

## Упоминания

### Входящие упоминания

Собственные упоминания действующего актора по всем каналам, сначала новые.

| | |
| --- | --- |
| **Метод / путь** | `GET mentions` |
| **Имя маршрута** | `chatom.mentions.index` |
| **Авторизация** | аутентифицированный актор (входящие ограничены актором — без дополнительного гранта) |

**Параметры запроса** — `panel`, `cursor`, `limit`.

**Ответ** `200` — курсорно-пагинированная коллекция [ресурсов Mention](#mention-resource), каждый с жадно загруженным упоминающим `message`.

## Вложения {#attachments}

### Загрузить вложение

Загрузите бинарник, затем сошлитесь на возвращённые метаданные внутри `attachments[]` при [отправке сообщения](#send-message).

| | |
| --- | --- |
| **Метод / путь** | `POST channels/{channel}/attachments` |
| **Имя маршрута** | `chatom.channels.attachments` |
| **Авторизация** | `view` (членство) → `403 not_a_member`; функция `attachments` панели должна быть включена |

**Тело** — `multipart/form-data` (`UploadAttachmentRequest`)

| Поле | Правила | Примечания |
| --- | --- | --- |
| `file` | `required, file` | Правило `max:` в килобайтах выводится из `chatom.attachments.max_size.default` (дешёвый потолок). |

Авторитетная, учитывающая панель и зависящая от типа проверка типа/размера выполняется в `AttachmentService` после загрузки: запрещённый тип или слишком большой файл → `413 attachment_too_large`; когда у панели вложения отключены → `422 attachments_disabled`.

**Ответ** `201` — [ресурс Attachment](#attachment-resource). Перенесите его форму в `attachments[]`, чтобы прикрепить его к сообщению.

```bash
curl -X POST https://app.test/api/v1/chatom/channels/01J.../attachments \
  -H 'Accept: application/json' -H 'X-Chatom-Actor: 42' \
  -F 'file=@/path/to/photo.jpg'
```

## Поиск

### Поиск сообщений в канале

| | |
| --- | --- |
| **Метод / путь** | `GET channels/{channel}/search` |
| **Имя маршрута** | `chatom.channels.search` |
| **Авторизация** | `view` (членство) → `403 not_a_member` |

**Параметры запроса**

| Параметр | Тип | Примечания |
| --- | --- | --- |
| `q` | string | Поисковый запрос. Отсутствие/пустота даёт пустой результат. |
| `limit` | int | Ограничен `chatom.pagination.max_limit`. |

Запускает настроенный [драйвер поиска](/ru/reference/drivers). **Ответ** `200` — коллекция [ресурсов Message](#message-resource) (попадания, без курсорной пагинации).

## Прочтения (отметки о прочтении)

chatom использует **курсор** прочтения для каждого участника (а не отметки по каждому сообщению).

### Отметить прочитанным

| | |
| --- | --- |
| **Метод / путь** | `POST channels/{channel}/read` |
| **Имя маршрута** | `chatom.reads.store` |
| **Авторизация** | `view` (членство) → `403 not_a_member` |

**Тело** (`MarkReadRequest`)

| Поле | Правила | Примечания |
| --- | --- | --- |
| `up_to` | `sometimes, nullable, string` | Продвинуть курсор до этого id сообщения. Отсутствие → последнее сообщение канала. |

**Ответ** `200` — простой JSON-объект:

```json
{ "channel_id": "01J...", "unread_count": 0 }
```

### Количество непрочитанных

| | |
| --- | --- |
| **Метод / путь** | `GET channels/{channel}/unread` |
| **Имя маршрута** | `chatom.reads.unread` |
| **Авторизация** | `view` (членство) → `403 not_a_member` |

**Ответ** `200`:

```json
{ "channel_id": "01J...", "unread_count": 12 }
```

## Печатает (эфемерное)

Состояние «печатает» эфемерно (ключ с TTL в хранилище присутствия) и вещается через настроенный драйвер; ничего не сохраняется.

### Начать / прекратить печатать

| | |
| --- | --- |
| **Метод / путь** | `POST channels/{channel}/typing/start` · `POST channels/{channel}/typing/stop` |
| **Имя маршрута** | `chatom.typing.start` · `chatom.typing.stop` |
| **Авторизация** | `view` (членство) → `403 not_a_member` |

**Ответ** `204 No Content`.

## Присутствие (эфемерное)

### Heartbeat

Обновить онлайн-TTL действующего актора (обновляется каждые `chatom.presence.heartbeat_ttl` секунд, по умолчанию 30).

| | |
| --- | --- |
| **Метод / путь** | `POST presence/heartbeat` |
| **Имя маршрута** | `chatom.presence.heartbeat` |
| **Авторизация** | аутентифицированный актор |

**Ответ** `204 No Content`.

### Онлайн в канале

| | |
| --- | --- |
| **Метод / путь** | `GET channels/{channel}/online` |
| **Имя маршрута** | `chatom.presence.online` |
| **Авторизация** | `view` (членство) → `403 not_a_member` |

**Ответ** `200` — id участников, находящихся сейчас онлайн:

```json
{ "channel_id": "01J...", "online": ["42", "7"] }
```

## Эндпоинты пакета forum {#forum-package-endpoints}

Опциональный пакет [`chatom/forum`](/ru/features/forum) монтирует Q&A-поверхность под **тем же** префиксом, базовым middleware и резолвером `chatom.user`, что и ядро, с префиксом имён маршрутов `chatom.forum.`. Полные формы запросов/ответов и семантика — на [странице возможности «Форум»](/ru/features/forum); поверхность вкратце:

| Метод / путь | Имя маршрута | Авторизация |
| --- | --- | --- |
| `GET forum/categories` | `chatom.forum.categories.index` | аутентифицированный актор |
| `GET forum/tags` | `chatom.forum.tags.index` | аутентифицированный актор |
| `POST forum/topics` | `chatom.forum.topics.store` | грант `CreateTopic` |
| `GET forum/topics` | `chatom.forum.topics.index` | аутентифицированный актор |
| `GET forum/topics/{slug}` | `chatom.forum.topics.show` | `view` (членство) |
| `POST forum/topics/{slug}/accept` | `chatom.forum.topics.accept` | грант `AcceptAnswer` |
| `POST forum/messages/{id}/vote` | `chatom.forum.messages.vote` | членство + грант `InteractWithExtension` |
| `POST forum/messages/{id}/flag` | `chatom.forum.messages.flag` | участник топика |
| `POST forum/messages/{id}/hide` | `chatom.forum.messages.hide` | грант `DeleteAnyMessage` |
| `POST forum/messages/{id}/restore` | `chatom.forum.messages.restore` | грант `DeleteAnyMessage` |
| `GET forum/topics/{slug}/flags` | `chatom.forum.topics.flags` | грант `DeleteAnyMessage` |
| `POST forum/flags/{id}/resolve` | `chatom.forum.flags.resolve` | грант `DeleteAnyMessage` |
| `POST forum/topics/{slug}/read` | `chatom.forum.topics.read` | участник топика |
| `GET forum/subscriptions` | `chatom.forum.subscriptions.index` | аутентифицированный актор |
| `POST forum/subscriptions` | `chatom.forum.subscriptions.store` | аутентифицированный актор |
| `PUT forum/subscriptions` | `chatom.forum.subscriptions.update` | аутентифицированный актор |
| `DELETE forum/subscriptions` | `chatom.forum.subscriptions.destroy` | аутентифицированный актор |
| `GET forum/search` | `chatom.forum.search` | аутентифицированный актор |

Форум дословно переиспользует [контракт ошибок](#error-contract) и [курсорную пагинацию](#cursor-pagination) ядра — отклонённый грант это `403 action_not_allowed`, неизвестный slug топика `404 channel_not_found`, ошибка принадлежности/валидации `422`.

## Формы ресурсов

Каждый ресурс — это read-only преобразование уже загруженной модели. Временные метки — строки ISO-8601 (или `null`).

### Ресурс Channel {#channel-resource}

```json
{
  "id": "01J...",
  "type": "group",
  "name": "Launch",
  "frozen": false,
  "member_count": 3,
  "settings": { },
  "extra_data": { },
  "last_message_at": "2026-06-30T10:11:12+00:00",
  "archived_at": null,
  "created_at": "2026-06-01T09:00:00+00:00",
  "updated_at": "2026-06-30T10:11:12+00:00"
}
```

### Ресурс Member {#member-resource}

```json
{
  "channel_id": "01J...",
  "user_id": "7",
  "role": "member",
  "unread_count": 0,
  "notifications": true,
  "joined_at": "2026-06-01T09:00:00+00:00",
  "left_at": null,
  "muted_until": null,
  "last_read_at": "2026-06-30T10:00:00+00:00",
  "last_read_message_id": "01J..."
}
```

### Ресурс Message {#message-resource}

```json
{
  "id": "01J...",
  "channel_id": "01J...",
  "sender_id": "42",
  "type": "regular",
  "status": "sent",
  "body": "Hi @sam",
  "silent": false,
  "reply_to_id": null,
  "parent_id": null,
  "reply_count": 0,
  "reaction_summary": { "👍": 2 },
  "client_message_id": "c-1001",
  "extra_data": { },
  "edited_at": null,
  "created_at": "2026-06-30T10:11:12+00:00",
  "updated_at": "2026-06-30T10:11:12+00:00",
  "viewer_state": null,
  "extra": null
}
```

`extra` равен `null`, пока активная [панель](/ru/concepts/panels) не обогатит представление через свой хук `presentMessage()`. `viewer_state` равен `null`, пока путь чтения не вычислит пер-зрительский overlay для действующего зрителя (собственные реакции, бит прочтения, права edit/delete, состояние расширений) — см. [Пер-зрительская проекция](/ru/features/per-viewer-projection).

### Ресурс Reaction {#reaction-resource}

```json
{ "id": "01J...", "message_id": "01J...", "user_id": "42", "emoji": "👍", "created_at": "2026-06-30T10:12:00+00:00" }
```

### Ресурс Pin {#pin-resource}

```json
{
  "id": "01J...",
  "channel_id": "01J...",
  "message_id": "01J...",
  "message": { },
  "pinned_by": "42",
  "pinned_at": "2026-06-30T10:13:00+00:00"
}
```

`message` присутствует только при жадной загрузке (чтения списков); голая запись закрепления его опускает.

### Ресурс Mention {#mention-resource}

```json
{
  "id": "01J...",
  "message_id": "01J...",
  "message": { },
  "created_at": "2026-06-30T10:11:12+00:00"
}
```

### Ресурс Attachment {#attachment-resource}

```json
{
  "type": "image",
  "url": "https://cdn.example/abc.jpg",
  "size_bytes": 84211,
  "name": "photo.jpg",
  "meta": { "width": 1280, "height": 720 }
}
```

## Контракт ошибок {#error-contract}

Каждая доменная ошибка отдаётся как JSON со стабильным машиночитаемым кодом `error` и человекочитаемым `message`. Форма единообразна по всей поверхности:

```json
{ "error": "channel_not_found", "message": "Unknown chatom channel [01J...]." }
```

::: tip Отдача в JSON
Рендерер доменных ошибок активируется, когда запрос `expectsJson()` (отправьте `Accept: application/json`) или путь совпадает с `api/*`. Иначе работает дефолтный обработчик фреймворка. Ошибки валидации из правил `FormRequest` следуют стандартной для Laravel форме `422` `{message, errors}`.
:::

### Таблица исключение → статус {#exception-status-table}

Исключения остаются статус-агностичными; отображение живёт в service provider. Код `error` — это snake_case базового имени исключения.

| Исключение | Статус | Код `error` | Когда |
| --- | --- | --- | --- |
| `ChannelNotFoundException` | `404` | `channel_not_found` | Неизвестный / недоступный id канала. |
| `MessageNotFoundException` | `404` | `message_not_found` | Неизвестный id сообщения. |
| `NotAMemberException` | `403` | `not_a_member` | Отказ по членству / `view`. |
| `ActionNotAllowedException` | `403` | `action_not_allowed` | У участника нет гранта действия. |
| `ReactionNotAllowedException` | `403` | `reaction_not_allowed` | Реакция не разрешена. |
| `RateLimitExceededException` | `429` | `rate_limit_exceeded` | Slow-mode / предел частоты. Добавляет заголовок `Retry-After` (секунды). |
| `AttachmentTooLargeException` | `413` | `attachment_too_large` | Файл превышает лимит размера для типа. |
| `MessageRejectedException` | `422` | `message_rejected` | Заветовано или отфильтровано по содержимому в конвейере отправки. |
| `AttachmentsDisabledException` | `422` | `attachments_disabled` | У панели отключены вложения. |
| `InvalidChannelTypeException` | `422` | `invalid_channel_type` | Неизвестный тип канала при создании. |
| `DirectChannelsUnsupportedException` | `422` | `direct_channels_unsupported` | Прямые каналы здесь не поддерживаются. |
| любое другое `ChatomException` | `400` | snake_case имени класса | Запасной вариант для неотображённых доменных ошибок. |

Плюс короткое замыкание аутентификации (не `ChatomException`, испускается middleware):

| Условие | Статус | Код `error` |
| --- | --- | --- |
| Актор не разрешён | `401` | `unauthenticated` |

`429` несёт `Retry-After`:

```http
HTTP/1.1 429 Too Many Requests
Retry-After: 30
Content-Type: application/json

{ "error": "rate_limit_exceeded", "message": "Rate limit exceeded, retry after 30s." }
```

## Курсорная пагинация {#cursor-pagination}

Эндпоинты списков (`channels.index`, `messages.index`, `channels.pins`, `mentions.index`) используют **курсорную** пагинацию Laravel — непрозрачную, стабильную при вставках и эффективную на масштабе (без `OFFSET`). Они принимают те же два параметра:

| Параметр | Тип | Примечания |
| --- | --- | --- |
| `cursor` | string | Непрозрачный курсор из `meta.next_cursor` предыдущей страницы. Опустите для первой страницы. |
| `limit` | int | Размер страницы. Ограничен `chatom.pagination.max_limit` (по умолчанию 100); по умолчанию `chatom.pagination.default_limit` (50). |

Ответ — стандартная для Laravel курсорно-пагинированная коллекция ресурсов: `data`, `links` и `meta`:

```json
{
  "data": [ { } ],
  "links": {
    "first": null,
    "last": null,
    "prev": "https://app.test/api/v1/chatom/channels?cursor=...",
    "next": "https://app.test/api/v1/chatom/channels?cursor=eyJ..."
  },
  "meta": {
    "path": "https://app.test/api/v1/chatom/channels",
    "per_page": 50,
    "next_cursor": "eyJ...",
    "prev_cursor": null
  }
}
```

Чтобы перейти на следующую страницу, передайте `meta.next_cursor` обратно как `cursor`. `null` в `next_cursor` отмечает последнюю страницу. История (`messages.index`), а также закрепления/упоминания упорядочены сначала новыми.

::: tip Непагинированные списки
`channels.search` возвращает плоскую коллекцию попаданий по сообщениям (ограниченную драйвером через `limit`), а `presence.online` / `reads.unread` возвращают простые JSON-объекты — ни один из них не использует курсорную пагинацию.
:::

## См. также

- [Каналы и сообщения](/ru/concepts/channels-and-messages) — доменная модель и конвейер отправки за этими эндпоинтами.
- [Участники, роли и гранты](/ru/concepts/members-and-grants) — `Chatable`, роли и матрица грантов, на которую ссылаются столбцы **Авторизация**.
- [Панели](/ru/concepts/panels) — таблицы, функции, политики и драйверы для каждой панели, выбираемые через параметр `panel`.
- [Справочник драйверов](/ru/reference/drivers) — драйверы поиска, хранилища и присутствия за поиском/вложениями/присутствием.
- [События и консольные команды](/ru/reference/events-and-commands) — доменные события, которые испускают эти мутации.
