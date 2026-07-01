---
title: Участники, роли и гранты
---

# Участники, роли и гранты

Канал — это список **участников**, каждый из которых обладает **ролью**. Что роль может *делать* в
канале, не зашито в код — это считывается из **типа** канала, чей
`ChannelTypeDefinition` несёт матрицу грантов `role → action`. Авторизация (отправка,
редактирование, модерация) разрешается через единый read-only-эвалюатор `SenderAuthorization`,
который переиспользуют и конвейер отправки, и HTTP-политики, поэтому правила живут ровно в одном
месте.

Эта страница охватывает модель членства, матрицу грантов по типам каналов, три типизированных
пресета, как именно принимается решение, и почему типы каналов (ось *поведения*) намеренно
отделены от [панелей](/ru/concepts/panels) (ось *хранилища*).

[[toc]]

## Членство

Членство — это модель `ChannelMember` (`Chatom\Models\Members\ChannelMember`) — одна строка на
актора на канал, фиксирующая роль актора, состояние mute, курсор прочтения и денормализованный
счётчик непрочитанного.

### Строка участника

Колонки (из таблицы `chatom_members`) и их касты:

| Колонка                 | Тип              | Значение |
| ----------------------- | ---------------- | -------- |
| `user_id`               | id актора        | `Chatable` (см. [`getChatomId()`](/ru/concepts/members-and-grants)). |
| `channel_id`            | ссылка           | Канал, которому принадлежит это место. |
| `channel_role`          | `MemberRole`     | `owner` · `moderator` · `member` · `guest` — каст к enum. |
| `joined_at`             | datetime         | Когда место было создано. |
| `left_at`               | datetime, null   | Маркер **мягкого выхода**; `null` = активный участник. |
| `muted_until`           | datetime, null   | Истечение mute; значение в будущем означает заглушённость (см. [Mute](#mute)). |
| `last_read_message_id`  | ссылка, null     | Курсор прочтения — последнее сообщение, которое участник видел. |
| `last_read_at`          | datetime, null   | Метка времени курсора прочтения. |
| `unread_count`          | unsigned int     | Денормализованный счётчик непрочитанного (обновляется при записи, по умолчанию `0`). |
| `notifications`         | bool             | Настройка уведомлений на участника (по умолчанию `true`). |

::: tip Уникальность
`(channel_id, user_id)` уникальна — на актора на канал не более одного места, будь оно
активным или мягко-покинутым. Также есть индекс по `(user_id, left_at)`, чтобы запрос «каналы, в
которых я активен» был дешёвым.
:::

```php
use Chatom\Models\Members\ChannelMember;
use Chatom\Enums\Members\MemberRole;

$member->channel_role;          // MemberRole::Moderator (typed enum, not a string)
$member->channel_role->isPrivileged(); // true for Owner/Moderator, false for Member/Guest
$member->left_at;               // null while active
$member->muted_until?->isFuture(); // true while muted
```

### Роли

`MemberRole` (`Chatom\Enums\Members\MemberRole`) — это string-backed enum, который только
*именует* роль — он сам по себе не несёт грантов:

| Кейс        | Значение      | `isPrivileged()` |
| ----------- | ------------- | ---------------- |
| `Owner`     | `owner`       | `true`           |
| `Moderator` | `moderator`   | `true`           |
| `Member`    | `member`      | `false`          |
| `Guest`     | `guest`       | `false`          |

```php
MemberRole::Owner->isPrivileged();     // true
MemberRole::Member->isPrivileged();    // false
```

`isPrivileged()` — это удобный признак «является ли это управляющей ролью»; *фактические*
правила по каждому действию приходят из матрицы грантов типа канала, а не из этого метода.

### Добавление, удаление, смена роли

Членством управляют через `Chatom::channels()` (`ChannelService`). Актор всегда —
`Chatable`, никогда не Eloquent-`User`: chatom безголовый (headless).

```php
use Chatom\Facades\Chatom;
use Chatom\Enums\Members\MemberRole;

// Add (or reactivate) a member; defaults to MemberRole::Member.
$member = Chatom::channels()->addMember($channel, $actor, MemberRole::Moderator);

// Promote / demote.
$member = Chatom::channels()->updateRole($channel, $actor, MemberRole::Owner);

// Soft-remove (see below).
Chatom::channels()->removeMember($channel, $actor);
```

Каждое из них порождает доменное событие: `MemberAdded`, `MemberRoleChanged` (несущее
`previousRole`) и `MemberRemoved` (несущее `userId`). См.
[События](/ru/reference/events-and-commands).

### Мягкий выход

`removeMember()` **не** удаляет строку — он проставляет `left_at`, оставляя историческое место
нетронутым. Это сохраняет восстанавливаемость курсора прочтения, роли и времени входа, и
позволяет сообщениям, которые написал участник, сохранять валидную обратную ссылку.

Поскольку место `(channel_id, user_id)` уникально, повторное добавление ранее ушедшего актора
**реактивирует** ту же строку (очищая `left_at`), а не вставляет дубликат — так что
`addMember` — это точка входа get-or-reactivate, и `MemberAdded` срабатывает, независимо от
того, новый ли актор или возвращается.

::: warning Активный vs. ушедший
Только участники с `left_at = null` «в» канале. `SenderAuthorization::memberOf()`
возвращает **активное** членство; мягко-ушедший актор разрешается в `null` и трактуется ровно
как не-участник любой проверкой авторизации.
:::

### Mute

Mute — это ограниченное по времени молчание, хранимое на месте как `muted_until`:

```php
// Mute for an hour.
Chatom::channels()->mute($channel, $actor, now()->addHour());

// Mute indefinitely (null = no expiry to clear it past).
Chatom::channels()->mute($channel, $actor);

// Lift it.
Chatom::channels()->unmute($channel, $actor);
```

Участник считается заглушённым, когда `muted_until` задан **и находится в будущем**
(`SenderAuthorization::isMuted()`). Mute перекрывает любой грант: заглушённый участник не проходит
проверки `SendMessage` и реакций независимо от своей роли (см.
[Как разрешается авторизация](#how-authorization-resolves)).

### Курсор прочтения и непрочитанное

Прочтение моделируется как **курсор**, который продвигается вперёд, а не как флаг прочтения на
каждое сообщение. Строка участника хранит `last_read_message_id` / `last_read_at` и
денормализованный `unread_count`. Продвижение курсора управляется через `Chatom::readReceipts()`:

```php
// Advance to the latest message (default) or up to a specific one.
Chatom::readReceipts()->markRead($channel, $reader);
Chatom::readReceipts()->markRead($channel, $reader, $upToMessage);

$count = Chatom::readReceipts()->unreadCount($channel, $reader);
$total = Chatom::readReceipts()->totalUnread($reader);  // across all channels
```

`markRead()` двигает курсор только *вперёд* и порождает `MessagesRead` **только когда курсор
действительно сдвигается**. Счётчик непрочитанного, выводимый из курсора, исключает собственные
сообщения читателя, `silent`-сообщения и удалённые. Полную поверхность см. в
[Уведомления о прочтении и присутствие](/ru/features/presence).

## Матрица грантов

Что роль может делать, выражается матрицей `role → список-действий`, которая живёт на типе
канала, а не на роли. Действия — это enum `ChannelAction`
(`Chatom\Enums\ChannelTypes\ChannelAction`), каждое из которых — *грантируемая способность*:

| Действие             | Значение             | Используется |
| -------------------- | -------------------- | ------------ |
| `SendMessage`        | `send_message`       | Конвейер отправки (`AuthorizeSender`). |
| `EditOwnMessage`     | `edit_own_message`   | `MessagePolicy::update` (с владением). |
| `DeleteOwnMessage`   | `delete_own_message` | `MessagePolicy::delete` (путь владельца). |
| `DeleteAnyMessage`   | `delete_any_message` | `MessagePolicy::delete` (путь модерации). |
| `AddMembers`         | `add_members`        | `ChannelPolicy::addMember`. |
| `RemoveMembers`      | `remove_members`     | `ChannelPolicy::removeMember`. |
| `UpdateChannel`      | `update_channel`     | `ChannelPolicy::update` / `delete` / архивирование. |
| `PinMessage`         | `pin_message`        | `PinService::pin`. |
| `MuteMembers`        | `mute_members`       | Модерация. |
| `AddReaction`        | `add_reaction`       | `ReactionService` (с флагом `reactions` типа). |

Сама матрица держится в `ChannelTypeDefinition`
(`Chatom\Support\ChannelTypeDefinition`) — value-объекте `final readonly`, который также несёт
флаги поведения типа:

```php
final readonly class ChannelTypeDefinition
{
    public function __construct(
        public bool $typingEvents = true,
        public bool $readEvents = true,
        public bool $reactions = true,
        public bool $threads = false,
        public bool $attachments = true,
        public int $slowModeSeconds = 0,
        public array $grants = [],      // role-value => list<action-value>
        public array $extraPipes = [],  // extra MessagePipe FQCNs
    ) {}

    public function allows(MemberRole $role, ChannelAction|string $action): bool;
}
```

`allows()` — единственный примитив: он ищет значение роли в `$grants` и проверяет,
есть ли значение действия в этом списке (строгое сравнение). Определение **безопасно для
config-cache** — `fromArray()` гидрирует его из плоского скалярно-массивного конфиг-блоба, а
`with()` возвращает неизменяемую копию с переопределёнными выбранными полями.

::: tip Поведение vs. гранты на одном объекте
Определение намеренно смешивает матрицу грантов с дешёвыми синхронными флагами поведения
(`reactions`, `threads`, `slowModeSeconds`, …). Оно держит **только** глобальное для приложения,
кешируемое в конфиге состояние. Поведение, зависящее от инфраструктуры (push, поиск, automod),
*здесь не находится* — это привязки драйверов, разрешаемые через `ChatManager`.
:::

## Пресеты ChannelType

Существует три встроенных типа каналов — `messaging`, `team`, `support` — и, начиная с
типизированного рефакторинга, они определены в **типизированном PHP**, а не в конфиге.
`ChannelTypePresets` (`Chatom\Support\ChannelTypePresets`) — источник истины, и он строит каждую
матрицу грантов **из enum `ChannelAction` и `MemberRole`**, а не из магических строк.

::: tip Почему типизированные пресеты
Гранты пробегают по *закрытым* множествам — конечным enum `MemberRole` и `ChannelAction`.
Построение матрицы из кейсов enum означает, что переименование или удаление кейса распространяется
сюда по построению, без устаревших строковых литералов, которые надо гоняться. Грант владельца —
это буквально `ChannelAction::cases()`, так что добавление нового действия автоматически расширяет
полномочия владельца в каждом пресете.

(Напротив, `ids.strategies` и `drivers` — это *открытые* реестры, которые расширяет потребитель,
поэтому они остаются в конфиге — никакой enum там не подошёл бы.)
:::

### Три пресета с первого взгляда

| Поведение          | `messaging` | `team` | `support` |
| ------------------ | :---------: | :----: | :-------: |
| `typingEvents`     | вкл         | вкл    | вкл       |
| `readEvents`       | вкл         | вкл    | вкл       |
| `reactions`        | вкл         | вкл    | **выкл**  |
| `threads`          | выкл        | **вкл**| выкл      |
| `attachments`      | вкл         | вкл    | вкл       |
| `slowModeSeconds`  | 0           | 0      | **5**     |

- **`messaging`** — открытая социальная комната: говорят все, модераторы следят за порядком.
- **`team`** — как messaging, но участники могут также *приглашать* коллег, модераторы получают
  полную управляющую поверхность, и треды включены.
- **`support`** — служба поддержки: модераторы (агенты) могут удалить любое сообщение и
  притормозить комнату; реакции выключены, а 5-секундный порог slow-mode сдерживает флуд.

### Матрицы грантов

Каждая ячейка ниже взята дословно из `ChannelTypePresets`. Owner — это `ChannelAction::cases()`
(все действия) в каждом пресете.

#### `messaging`

| Действие          | Owner | Moderator | Member | Guest |
| ----------------- | :---: | :-------: | :----: | :---: |
| SendMessage       | ✅    | ✅        | ✅     | ✅    |
| EditOwnMessage    | ✅    | ✅        | ✅     | —     |
| DeleteOwnMessage  | ✅    | ✅        | ✅     | —     |
| DeleteAnyMessage  | ✅    | ✅        | —      | —     |
| AddMembers        | ✅    | —         | —      | —     |
| RemoveMembers     | ✅    | ✅        | —      | —     |
| UpdateChannel     | ✅    | —         | —      | —     |
| PinMessage        | ✅    | ✅        | —      | —     |
| MuteMembers       | ✅    | ✅        | —      | —     |
| AddReaction       | ✅    | ✅        | ✅     | ✅    |

#### `team`

| Действие          | Owner | Moderator | Member | Guest |
| ----------------- | :---: | :-------: | :----: | :---: |
| SendMessage       | ✅    | ✅        | ✅     | ✅    |
| EditOwnMessage    | ✅    | ✅        | ✅     | —     |
| DeleteOwnMessage  | ✅    | ✅        | ✅     | —     |
| DeleteAnyMessage  | ✅    | ✅        | —      | —     |
| AddMembers        | ✅    | ✅        | ✅     | —     |
| RemoveMembers     | ✅    | ✅        | —      | —     |
| UpdateChannel     | ✅    | —         | —      | —     |
| PinMessage        | ✅    | ✅        | —      | —     |
| MuteMembers       | ✅    | ✅        | —      | —     |
| AddReaction       | ✅    | ✅        | ✅     | ✅    |

Отличие от `messaging`: **участники могут `AddMembers`** (приглашать коллег).

#### `support`

| Действие          | Owner | Moderator | Member | Guest |
| ----------------- | :---: | :-------: | :----: | :---: |
| SendMessage       | ✅    | ✅        | ✅     | ✅    |
| EditOwnMessage    | ✅    | ✅        | ✅     | —     |
| DeleteOwnMessage  | ✅    | ✅        | ✅     | —     |
| DeleteAnyMessage  | ✅    | ✅        | —      | —     |
| RemoveMembers     | ✅    | ✅        | —      | —     |
| PinMessage        | ✅    | ✅        | —      | —     |
| MuteMembers       | ✅    | ✅        | —      | —     |
| AddReaction       | ✅¹   | —¹        | —      | —     |

¹ Owner держит `AddReaction` (оно есть в `cases()`), а Moderator получает его в матрице, но
флаг `reactions` типа **выключен** — поэтому `canReact()` возвращает `false` для всех (флаг
гейтит грант; см. [Реакции](#reactions-need-both-the-flag-and-the-grant)). `AddMembers`
и `UpdateChannel` здесь только для owner.

### Переопределение и расширение через конфиг

Три пресета живут в коде; **`config('chatom.channel_types')` — это поверхность переопределения**
(по умолчанию `[]`). `ChannelTypeRegistry::fromConfig()` строит реестр так:

1. Регистрирует все три типизированных дефолта из `ChannelTypePresets::definitions()`.
2. Для каждого типа из конфига гидрирует `ChannelTypeDefinition` через `fromArray()` и:
   - если имя типа **совпадает с дефолтом**, оно **целиком заменяет этот дефолт**;
   - если имя типа **новое**, оно **добавляется как кастомный тип**.

Так что пустой конфиг даёт *ровно* три типизированных дефолта; непустой конфиг переопределяет или
расширяет их.

```php
// config/chatom.php
'channel_types' => [

    // Override a built-in: make 'support' allow reactions and drop slow-mode.
    'support' => [
        'reactions' => true,
        'slow_mode_seconds' => 0,
        'grants' => [
            'owner'     => ['send_message', 'edit_own_message', 'delete_own_message',
                            'delete_any_message', 'add_members', 'remove_members',
                            'update_channel', 'pin_message', 'mute_members', 'add_reaction'],
            'moderator' => ['send_message', 'delete_any_message', 'add_reaction'],
            'member'    => ['send_message', 'edit_own_message', 'add_reaction'],
            'guest'     => ['send_message'],
        ],
    ],

    // Add a brand-new custom type.
    'broadcast' => [
        'reactions' => false,
        'threads' => false,
        'grants' => [
            'owner'  => ['send_message', 'update_channel', 'delete_any_message'],
            'member' => [],   // read-only audience
        ],
    ],
],
```

::: warning Переопределение заменяет, а не сливает
Запись в конфиге для существующего типа **заменяет всё определение** этого типа — никакого
глубокого слияния с типизированным дефолтом нет. Если вы переопределяете `support`, перечислите
заново каждый флаг поведения и каждый грант, который хотите сохранить. (Ключи, отсутствующие в
вашем массиве, откатываются к дефолтам конструктора `ChannelTypeDefinition`, а *не* к значениям
пресета.)
:::

## Как разрешается авторизация {#how-authorization-resolves}

Авторизация для действия участника read-only и централизована. Её реализуют два коллаборатора:

- **`SenderAuthorization`** (`Chatom\Services\ChannelTypes\SenderAuthorization`) — единый
  read-side-эвалюатор вопроса *«может ли этот актор сделать это действие в этом канале?»*. Без
  персистенции, без `Request`. Он разрешает активное членство, проверяет mute и сверяется с
  матрицей грантов типа канала.
- **Политики** (`ChannelPolicy`, `MessagePolicy`) — HTTP-слой доступа. Они **не**
  переизобретают правила; они *переиспользуют* `SenderAuthorization`.

### Эвалюатор

```php
final readonly class SenderAuthorization
{
    public function memberOf(string $channelId, string|int $userId, ?string $panel = null): ?ChannelMember;
    public function allows(ChannelMember $member, ChannelAction $action, string $channelType): bool;
    public function canReact(ChannelMember $member, string $channelType): bool;
    public function isMuted(ChannelMember $member): bool;
}
```

- **`memberOf()`** возвращает *активное* место (мягко-ушедший → `null`). Членство — это
  предусловие вызывающего: у не-участника нет `ChannelMember`, чтобы его передать.
- **`allows()`** работает по принципу muted-then-granted: заглушённый участник отклоняется сразу;
  иначе решает `definition->allows(role, action)` типа.
- **`canReact()`** — единственное составное правило (см. ниже).

Эвалюатор сначала разрешает определение типа из in-memory-`ChannelTypeRegistry`, а затем
откатывается к гидрации из `config('chatom.channel_types')`, если тип не зарегистрирован.

### Путь отправки

Отправка сообщения проходит через pipe `AuthorizeSender` конвейера (pipe 3, **перед**
`PersistMessage`), который вызывает эвалюатор и отклоняет типизированными исключениями:

| Условие                                | Исключение                 | HTTP |
| -------------------------------------- | -------------------------- | ---- |
| Не активный участник                   | `NotAMemberException`      | 403  |
| Участник заглушён                       | `MessageRejectedException` (`reason: muted`) | 422 |
| Роли не выдан `SendMessage`             | `MessageRejectedException` (`reason: not_allowed`) | 422 |

```php
// Pipeline\Pipes\AuthorizeSender (essence)
$member = $this->authorization->memberOf($data->channelId, $data->sender->getChatomId(), $data->panel);
if ($member === null) {
    throw new NotAMemberException(...);
}
if ($this->authorization->isMuted($member)) {
    throw new MessageRejectedException(reason: 'muted');
}
if (! $this->authorization->allows($member, ChannelAction::SendMessage, $channelType)) {
    throw new MessageRejectedException(reason: 'not_allowed');
}
```

Если канал нельзя разрешить, pipe для проверки гранта берёт тип по умолчанию `messaging`.

### HTTP-политики

`ChannelPolicy` и `MessagePolicy` — `readonly` (не `final`), чтобы панель могла их наследовать.
Они делегируют каждое решение общему эвалюатору:

| Метод политики                 | Требуемый грант (через `SenderAuthorization::allows`) |
| ------------------------------ | ----------------------------------------------------- |
| `ChannelPolicy::view`          | Только активное членство. |
| `ChannelPolicy::update`        | `UpdateChannel`. |
| `ChannelPolicy::delete`        | `UpdateChannel` (удаление/архивирование — управление). |
| `ChannelPolicy::addMember`     | `AddMembers`. |
| `ChannelPolicy::removeMember`  | `RemoveMembers`. |
| `MessagePolicy::update`        | Владение **и** `EditOwnMessage`. |
| `MessagePolicy::delete`        | `DeleteOwnMessage` если владелец, иначе `DeleteAnyMessage`. |

`MessagePolicy` опирается на владение: владение — это `message.sender_id === actor.getChatomId()`.
Ветка «any» — это путь модерации: модератору, удаляющему сообщение, которое он не писал, нужен
`DeleteAnyMessage`.

::: tip Переопределение политики на панель
`PanelPolicyResolver` выбирает класс политики для модели по её дискриминатору `panel`: панель
может подставить свою политику через `Panel::policies(['channel' => CustomChannelPolicy::class])`
и переиспользовать логику грантов через `parent::`. Переопределение **обязано расширять**
соответствующую дефолтную политику (и быть `readonly`), иначе разрешение бросает
`InvalidArgumentException` громко, а не на возможном вызове метода. Неизвестная/отсутствующая
панель откатывается к дефолту. Это правило *panel-override ?? global*, применённое к авторизации.
:::

### Реакциям нужны И флаг, И грант {#reactions-need-both-the-flag-and-the-grant}

Добавление реакции — единственный случай, который сверяется с двумя переключателями: флагом
поведения `reactions` типа канала **и** грантом `AddReaction` роли. `canReact()` обеспечивает оба
(и проверку not-muted через `allows()`):

```php
public function canReact(ChannelMember $member, string $channelType): bool
{
    if (! $this->definition($channelType)->reactions) {
        return false;                               // type disabled reactions entirely
    }
    return $this->allows($member, ChannelAction::AddReaction, $channelType);
}
```

Проверка только гранта пропустила бы реакции на типе, где они отключены (например,
`support`); проверка только флага проигнорировала бы матрицу ролей. `ReactionService`
переиспользует ровно этот метод, так что правило не дублируется на пути реакций.

## Типы каналов vs. панели: две ортогональные оси

Типы каналов и [панели](/ru/concepts/panels) — **намеренно раздельные ответственности**, и
стоит чётко различать, что есть что:

| | Тип канала (`ChannelTypeDefinition`) | Панель (`Panel`) |
| --- | --- | --- |
| **Ось** | *Поведение* — что делает комната | *Хранилище* — где живут данные |
| **Решает** | матрицу грантов, реакции/треды/slow-mode, дополнительные pipes | карту таблиц/моделей, стратегию id, драйверы, разрешённые типы, фичи |
| **Форма** | конфиг-сущность (типизированные пресеты + конфиг-переопределение) | fluent-builder / `ChatPanelProvider` |
| **Область** | глобальная для приложения, кешируемая в конфиге | на встраивание/тенант |

Панель **ссылается** на тип канала; она не вбирает в себя конфигурацию типа. Один и тот же тип
`team` ведёт себя одинаково, создан ли он на дефолтной панели или на кастомной панели на тенант —
меняется лишь подложка хранилища. И наоборот, панель может *ограничивать*, какие типы она
создаёт (`Panel::channelTypes([...])` → `allowedChannelTypes()`), что обеспечивается на момент
`create()` через `assertChannelTypeAllowed()`, но она никогда не меняет, что эти типы *значат*.

Именно эта ортогональность позволяет переиспользовать пресет поведения по множеству раскладок
хранилища и менять раскладки хранилища, не трогая авторизацию. См. [Панели](/ru/concepts/panels)
для оси хранилища и [Типы каналов](/ru/concepts/channels-and-messages#the-type-discriminator), если вы проектируете новый тип.

## См. также

- [Каналы и сообщения](/ru/concepts/channels-and-messages) — конвейер отправки, который вызывает
  `AuthorizeSender`.
- [Панели](/ru/concepts/panels) — ось хранилища.
- [События](/ru/reference/events-and-commands) — `MemberAdded` / `MemberRemoved` / `MemberRoleChanged` /
  `MessagesRead`.
- [Уведомления о прочтении и присутствие](/ru/features/presence) — курсор прочтения и механика
  непрочитанного.
