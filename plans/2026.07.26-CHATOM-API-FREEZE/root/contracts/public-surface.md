# Публичная поверхность chatom v2 — замораживаемый контракт

> Экспортируемый контракт плана `2026.07.26-CHATOM-API-FREEZE` (§7 Contracts). Разделы 1–5
> производит item **P2.1** (ревизия контрактов), разделы 6–8 — **P2.2** (фасад и точка входа
> консьюмера); флип строки §7 в `frozen` принадлежит P2.2 (D56). Нумерацию 6–8 P2.1 не
> занимает.
>
> Все факты кода — на дереве `45e14d5`; неизменность `packages/**` относительно якоря
> подтверждена пустым выводом `git diff --stat 45e14d5 HEAD -- packages`. Команды всех чисел —
> в разделе «Числа и как они получены».
>
> **Режим ревизии — D2 «код = черновик».** Вердикт выносится ПРОТИВ письменного критерия
> (`root/philosophy.md` разделы 2, 3, 6, 7), а не против текущей сигнатуры. Обоснования
> «уже реализовано», «тесты зелёные», «переделывать дорого» запрещены прямым решением
> владельца: релизных тегов `0`, консьюмеров вне монорепо нет, окно бесплатного слома открыто
> именно сейчас.
>
> `RAG:— (repo-grounded: packages/core/src/Contracts/** — 21 файл; plan.md §5 D1/D2/D11/D16/D17/D18;
> root/philosophy.md, root/glossary.md, root/core-boundary.md, root/layering-rules.md,
> root/baseline-surface.md; findings/current-code-surface.md §2 §10 §11; на 45e14d5)`

## 1. Контракты: вердикт на каждый интерфейс

**Что проверялось по КАЖДОМУ из 21 контракта** (одинаковая процедура, не выборочная):

1. **Точка чтения/испускания в коде** — есть ли вызывающая сторона вне самого интерфейса и его
   реализации (правило живой поверхности D17).
2. **Тест, охраняющий поведение** — прямая ссылка на контракт в `tests/**` либо тест сервиса,
   который через него проходит; отсутствие обоих названо явно.
3. **Качество ядра, которое контракт обслуживает** — компактность / расширяемость / надёжность /
   настраиваемость по `root/philosophy.md` §2, с указанием конкретного критерия.
4. **Адрес по границе D11** — берётся из `root/core-boundary.md` §1 (правило «в ядре остаётся
   объявленная ось драйвера»), не изобретается.
5. **Что заморозка ОБЯЗЫВАЕТ будущую реализацию** — какое свойство любой будущий бэкенд обязан
   поддерживать навсегда, если сигнатуру заморозить как есть.
6. **Типизация** — представление идентификатора, возвращаемые типы, привязка к Illuminate,
   дефолты параметров (сквозные оси — раздел 4).

**Распределение вердиктов:** `keep` — `6`, `redesign` — `13`, `move` — `2`, `rename` — `0`,
`drop` — `0` (на уровне контракта; на уровне метода `drop` и `rename` встречаются — строки
`CON-*.N`). Итого `21`. Команда пересчёта — раздел «Числа».

Высокая доля `redesign` (`13` из `21`) — не признак придирчивости, а измеренное свойство
черновика: `@api`/`@internal` в ядре — `0` вхождений, значит границу публичности до сих пор
никто не проводил, и «публичным» оказалось всё, что оказалось `public`. Каждая строка
`redesign` ниже несёт конкретную правку сигнатуры или семантики, а не пожелание.

**Адрес по D11** — ровно одно из `ядро` / `пакет: <рабочее-имя>` /
`контракт+Null в ядре → пакет: <рабочее-имя>`; рабочие имена пакетов финализирует P3.1.

| ID | Контракт / метод | Вердикт | Целевая сигнатура | Адрес по D11 | Обоснование | Источник |
|---|---|---|---|---|---|---|
| CON-01 | `AgentHandler` | redesign | `handle(SendMessageData $incoming, string\|int $channelId): ?SendMessageData` | ядро | Шов объявлен, механизма нет: вхождений `ChatAgent`/`AgentHandler` вне их собственных файлов — `0`, ссылок в тестах — `0`, реестра нет. Это конвенция 16 «честность недоделок» наоборот: объявленный хук, на котором консьюмер построит поведение и обнаружит пустоту. Вторая правка — возврат: `?string` замораживает «ответ бота = плоский текст» и навсегда лишает агента контент-документа (M-16), расширений и вложений; возврат `?SendMessageData` кладёт ответ в тот же вход, которым пользуется `MessageService::send()` (D10 памяти: ответ бота идёт через `send()`, не через raw create). **Статус D17 — `defer`:** в снапшот входит только вместе с точкой чтения `NEW-01`; **срок** — до объявления `1.0.0`; **адресат** — P8.3 (если реестра к тегу нет, вердикт становится `drop`) | packages/core/src/Contracts/AgentHandler.php:14; `grep -rn "ChatAgent\|AgentHandler" packages --include=*.php` вне двух собственных файлов → `0` (на 45e14d5); plan.md §5 D17 |
| CON-01.1 | `AgentHandler::handle(SendMessageData, string $channelId): ?string` | redesign | см. строку CON-01 | ядро | `string $channelId` противоречит оси `IdStrategy`: при стратегии auto-increment ключ канала — int, и контракт заставляет вызывающего кастовать (REV-04) | packages/core/src/Contracts/AgentHandler.php:16 |
| CON-02 | `Chatable` | keep | без изменений: `getChatomId(): string\|int`, `getChatomName(): string`, `getChatomAvatar(): ?string` | ядро | **Качество:** прямая материализация границы «chatom НЕ является системой идентичности» (`root/philosophy.md` §7) — пакет требует от актора контракт отображения, а не наследования своей модели; словарь называет это термином `actor`, и именно `Chatable` не даёт сузить актора до пользователя хоста (TERM-09). **Потребитель:** модель хоста, `AuthUserResolver`, `IdChatable`, все wire-ресурсы ядра, `packages/forum`. **Тест:** `tests/Feature/AttachmentUploadTest.php`, `tests/Feature/PanelPolicyOverrideTest.php`, `tests/Feature/BroadcastViewerReadTest.php`. **Что замораживаем:** три метода — минимальная проекция актора, без которой wire-формат не отрисовать; инфикс `Chatom` в именах сознателен — интерфейс реализуется на ЧУЖОЙ модели, где `getName()` столкнулся бы с методом хоста | packages/core/src/Contracts/Chatable.php:12; root/glossary.md строка «Актор» |
| CON-03 | `ChatAgent extends Chatable` | redesign | `handlerKey(): string` (сигнатура та же) + объявленная семантика резолва: ключ разрешается реестром `NEW-01` с fail-loud на неизвестном ключе | ядро | Сигнатура верна, решение — нет: `handlerKey(): string` есть строковый тег без объявленного реестра, то есть ровно антипаттерн «тег строковым литералом, расходящийся при опечатке» (конвенция 11б эталона). Реализация ключа сегодня не резолвится ничем (`AgentRegistry` — `0` вхождений), поэтому опечатка обнаруживается не при старте, а никогда. Заморозить надо не строку, а ПРАВИЛО: неизвестный ключ падает громко на boot, как `ChatManager` падает на неизвестном имени драйвера. Статус D17 `defer`, срок и адресат — те же, что у CON-01 | packages/core/src/Contracts/ChatAgent.php:12; findings/azguard-vaulter-conventions.md «Сводные конвенции» п. 11 |
| CON-04 | `IdStrategy` | keep | без изменений: `key()`, `reference()`, `actor()`, `cast()`, `modelConcern()` | ядро | **Качество:** настраиваемость — первая строка таблицы осей подменяемости (`root/philosophy.md` §3 «Стратегия идентификаторов», класс механизма config-swappable), и единственный контракт, определяющий форму КАЖДОЙ таблицы, включая панельные. **Потребитель:** `IdStrategyResolver` (`EXT-06`) и `6` schema-классов `packages/forum` — законная точка расширения по `root/layering-rules.md` §5. **Тест:** `tests/Feature/IdStrategySchemaTest.php`, `tests/Unit/IdStrategyTest.php`, `tests/Feature/BigintKeyStrategyModelsTest.php`. **Что замораживаем:** зависимость от `Illuminate\Database\Schema\Blueprint` принята сознательно — ядро знает `illuminate/*` по определению слоя (`root/layering-rules.md` §1); `modelConcern(): ?string` с `null` в значении «bigint не требует трейта» — не магия, а объявленное отсутствие | packages/core/src/Contracts/IdStrategy.php:15; root/core-boundary.md M-17 |
| CON-05 | `UserResolver` | redesign | `resolveFromRequest(Request $request): ?Chatable` — единственный метод контракта | ядро | Половина контракта мертва: вызовов `->resolveById(` в `packages/**` и `tests/**` — `0` (на `45e14d5`); `31` вхождение имени — это ОБЪЯВЛЕНИЯ метода в тест-фикстурах, вынужденные самим интерфейсом, а не потребление. Правило D17 прямо запрещает «keep по умолчанию» для элемента без точки чтения. Заморозив `resolveById`, мы обяжем каждого консьюмера реализовывать метод, которого никто не зовёт. Если резолв «id → актор» понадобится (гидрация отправителей ленты, ответ агента), он вводится ЗАНОВО и сразу пакетным (`resolveMany`), с собственной точкой чтения — адресат P2.5 | packages/core/src/Contracts/UserResolver.php:13; `grep -rn -e '>resolveById(' packages tests --include=*.php \| wc -l` → `0` |
| CON-05.1 | `UserResolver::resolveById(string\|int $id): ?Chatable` | drop | — (метод снимается) | ядро | `0` вызовов на `45e14d5`; правило живой поверхности D17 | packages/core/src/Contracts/UserResolver.php:17 |
| CON-06 | `Attachments\AttachmentProbe` | move | сигнатура не меняется; уезжает целиком вместе с доменом M-06 | пакет: chatom-attachments | Осью драйвера `chatom.drivers.*` НЕ является, значит правило `root/core-boundary.md` §1 «в ядре остаётся объявленная ось драйвера» его в ядре не удерживает: домен вложений уезжает — уезжает и контракт. Заморозка в ядре обязала бы ядро знать `AttachmentType` (enum уезжающего домена) и `UploadedFile` ради подсистемы, которой у консьюмера уровня L0 нет. `chatom-voice` приобретает зависимость от нового пакета: `VoiceServiceProvider` связывает `AttachmentProbe` с `FfprobeAttachmentProbe` | packages/core/src/Contracts/Attachments/AttachmentProbe.php:23; root/core-boundary.md §1 M-06 и §3 |
| CON-07 | `Attachments\AttachmentStoreRepository` | move | сигнатура не меняется; уезжает вместе с доменом M-06 | пакет: chatom-attachments | То же основание: не ось драйвера, домен уезжает. Дополнительно — контракт оперирует таблицей `chatom_attachments` (`TBL-05`), которой в шести таблицах ядра нет: держать в ядре контракт записи в чужую таблицу нарушало бы инвариант L4 | packages/core/src/Contracts/Attachments/AttachmentStoreRepository.php:18; root/core-boundary.md §2 |
| CON-08 | `Channels\ChannelRepository` | redesign | Разделяется надвое: `ChannelRepository` — `create`/`update`/`delete`/`find`/`findDirect`/`paginateForUser`/`getForUser`/`archive`/`unarchive`; `ChannelMemberRepository` (`NEW-06`) — `addMember`/`removeMember`/`updateMemberRole`/`setMemberMute`/`memberOf`/`activeMembers`/`membershipsOf`/`markMemberRead`/`isMember`/`roleOf`/`notifiableMemberIds` | ядро | `11` из `18` методов интерфейса — про членство и курсор прочтения, а не про канал. Это два разных модуля карты границы (M-01 канал + M-02 read-state) и два разных термина словаря (`channel` и `member` с собственной таблицей `chatom_members`), сшитые в один интерфейс. Цена сшивки конкретна: контракт объявлен swap-швом на не-Eloquent store (`bind()`, не `singleton`), и консьюмер, которому нужно подменить хранение КАНАЛОВ, обязан реализовать все `18` методов, включая курсор прочтения. Это прямое нарушение критерия расширяемости `root/philosophy.md` §2.2 («доработка проходит, не касаясь внутренностей»): шов есть, но он не разделяем. После релиза разделение интерфейса — major breaking, сейчас — бесплатно | packages/core/src/Contracts/Channels/ChannelRepository.php:20; root/glossary.md «Участник канала»; root/core-boundary.md M-01/M-02 |
| CON-08.1 | `ChannelRepository::findDirectChannel(string $channelId, ?string $panel = null): ?Channel` | rename | `ChannelRepository::findDirect(string\|int $id, ?string $panel = null): ?Channel` | ядро | Имя обещает поиск по паре участников («The canonical direct (1:1) channel for an ordered participant pair»), параметр — идентификатор канала. Замораживать метод, чей докблок противоречит его сигнатуре, значит замораживать неоднозначность: реализация свободна трактовать `$channelId` как хэш пары либо как ключ. Имя приводится к тому, что метод делает; форма детерминированного идентификатора прямого канала — P4.1 | packages/core/src/Contracts/Channels/ChannelRepository.php:103-107 |
| CON-08.2 | `ChannelRepository::archive(Channel $channel): void` | redesign | `archive(Channel $channel): void` + `unarchive(Channel $channel): void` | ядро | Асимметрия: `ChannelService` умеет `unarchive`, контракт — нет, значит снятие архива идёт через `update()` с сырым атрибутом. Реализатор swap-шва не может узнать из контракта, что архивация двусторонняя | packages/core/src/Contracts/Channels/ChannelRepository.php:116-119; findings/current-code-surface.md §3 |
| CON-08.3 | `ChannelRepository::paginateForUser(..., int $limit = 50, ...)` | redesign | `..., ?int $limit = null, ...` (null = `chatom.pagination.default_limit`) | ядро | Сквозное решение REV-06: литерал `50` в контракте дублирует `chatom.pagination.default_limit` (`50`) — два источника одного дефолта | packages/core/src/Contracts/Channels/ChannelRepository.php:61; packages/core/config/chatom.php:142 |
| CON-09 | `Drivers\BroadcastDriver` | keep | без изменений: `toChannel()`, `toUser()`, `toPresence()` — все `void` | контракт+Null в ядре → пакет: chatom-webhooks | **Качество:** настраиваемость — ось «Транспорт realtime-доставки» (`root/philosophy.md` §3, contract seam + config-swappable); одна из пяти осей `chatom.drivers.*`, по правилу `root/core-boundary.md` §1 остающихся в ядре объявлением вместе с `NullBroadcastDriver`, чтобы ядро в одиночестве резолвилось (УСЛ-3). **Потребитель:** `LaravelEchoBroadcastDriver`, `RedisBroadcastDriver`, `BroadcastMessage`-пайп — все уезжают в пакет доставки. **Тест:** `tests/Feature/LaravelEchoBroadcastDriverTest.php`, `tests/Unit/RedisBroadcastDriverTest.php`, `tests/Feature/BroadcastDomainEventsTest.php`. **Что замораживаем:** `void` — это НЕ забытый возврат, а объявленная гарантия «вещание fire-and-forget после коммита, без журнала и ретрая» (словарь: `broadcast` ≠ `delivery`); формулировку гарантии в тексте контракта событий фиксирует P2.3 | packages/core/src/Contracts/Drivers/BroadcastDriver.php:11; root/glossary.md «Вещание»; root/core-boundary.md §8 |
| CON-10 | `Drivers\PushDriver` | keep | без изменений: `send()`, `sendBulk()` | контракт+Null в ядре → пакет: chatom-push | **Качество:** настраиваемость — ось «Уведомления и push» (`root/philosophy.md` §3), ключ `chatom.drivers.push`. **Потребитель:** пайп `NotifyOfflineMembers` (уезжает в chatom-push), per-panel override драйвера. **Тест:** `tests/Feature/PanelDriverOverrideTest.php`. **Что замораживаем:** пара «одиночный + пакетный» уже правильная — `sendBulk(array $userIds, …)` есть прецедент, которого не хватило presence (BLOCK-1): контракт, спроектированный с пакетным вариантом сразу, не требует ломающей правки под нагрузкой. **Оговорка:** параметр `PushNotificationData` по `root/core-boundary.md` §3 уезжает в chatom-push — ось осталась бы в ядре с типом из feature-пакета (нарушение L1); разрешение — REV-05 | packages/core/src/Contracts/Drivers/PushDriver.php:13; root/core-boundary.md §3 chatom-push |
| CON-11 | `Drivers\SearchDriver` | redesign | `indexMessage(string\|int $channelId, string\|int $messageId, string $body, array $meta = [], ?string $panel = null): void`; `deleteMessage(string\|int $messageId, ?string $panel = null): void`; `search(string\|int $channelId, string $query, ?int $limit = null, ?string $panel = null): array<int, string\|int>` — возвращает ИДЕНТИФИКАТОРЫ, гидрация на вызывающем | контракт+Null в ядре → пакет: chatom-search | Возврат `Collection<int, mixed>` ничего не обещает: у драйвера БД это модели, у внешнего движка (Meili/Manticore) — скалярные id, и вызывающий не может быть написан против контракта. Это и есть незакрытый пункт `OQ-planning-8`, адресованный gap-листом ровно сюда. Второе: `deleteMessage(string $messageId)` без панели и канала недетерминирован для движка, индексирующего несколько панелей в одном индексе — контракт обязан нести тот же панельный скоуп, что и все остальные (REV-01). Заморозив `mixed`, мы навсегда обяжем каждую реализацию угадывать, что от неё ждут | packages/core/src/Contracts/Drivers/SearchDriver.php:14; research/04-gap-list.md OQ-planning-8 |
| CON-11.1 | `SearchDriver::search(string $channelId, string $query, int $limit = 20): Collection` | redesign | см. строку CON-11 | контракт+Null в ядре → пакет: chatom-search | `Collection<int, mixed>` + собственный литеральный дефолт `20`, расходящийся и с `pagination.default_limit` (`50`), и с `max_limit` (`100`) | packages/core/src/Contracts/Drivers/SearchDriver.php:25 |
| CON-12 | `Drivers\StorageDriver` | redesign | `store(UploadedFile\|string $file, string $path): string` (возвращает ЛОКАТОР); `delete(string $locator): bool`; `temporaryUrl(string $locator, int $ttlSeconds = 3600): string` | контракт+Null в ядре → пакет: chatom-attachments | Две правки, обе про заморозку чужой свободы. (1) Контракт называет своё значение `url` — `store()` возвращает «url/locator», а `delete(string $url)` и `temporaryUrl(string $url)` принимают url. Для presigned-S3 в БД обязан лежать КЛЮЧ, а не url (url временный и протухает), поэтому заморозка слова `url` обязывает каждый драйвер уметь обратное преобразование url → объект. Разбор block/buzz формулирует это правилом «storage is not authoritative»: право на файл выводится из БД, а не из знания url. (2) `store(UploadedFile …)` привязывает ось хранения к HTTP-загрузке: серверная запись (транскод голоса в chatom-voice, ретрай из очереди) `UploadedFile` не имеет. Развилку proxy-vs-presigned решает P2.5; форма локатора — здесь | packages/core/src/Contracts/Drivers/StorageDriver.php:13; findings/ref-block-buzz-deep.md §11 п. 11 |
| CON-12.1 | `StorageDriver::delete(string $url): bool`, `temporaryUrl(string $url, int $ttlSeconds = 3600): string` | rename | параметр `$url` → `$locator` (имя параметра — часть контракта, REV-03) | контракт+Null в ядре → пакет: chatom-attachments | Имя параметра у нас входит в замораживаемую сигнатуру (REV-03), поэтому переименование после релиза — ломающее; сейчас бесплатно | packages/core/src/Contracts/Drivers/StorageDriver.php:17-19 |
| CON-13 | `Extensions\ExtensionHandler` | redesign | `handle(string $actionId, mixed $value, ExtensionInstance $instance, Chatable $actor): array<string, mixed>` — где `ExtensionInstance` есть объявленная ядром форма экземпляра (id сообщения, id экземпляра, тип, данные), а не Eloquent-модель | ядро | Контракт требует `Illuminate\Database\Eloquent\Model $instance`, но реестр расширений объявляет ТРИ вида хранения — `child_table`, `inline`, `attachment` (`ExtensionTypeDefinition`). У `inline`-расширения модели не существует в принципе, значит интерактивное inline-расширение сегодня непредставимо: контракт противоречит собственному реестру. Это не стилевая придирка, а вычитаемое ограничение механизма расширяемости — того самого, который по D11 п. 2 остаётся в ядре именно потому, что «фреймворк есть сам механизм расширяемости». Второе следствие — привязка каждого обработчика к Eloquent там, где ядро для сообщений держит swap-шов репозитория | packages/core/src/Contracts/Extensions/ExtensionHandler.php:28; packages/core/src/Support/ExtensionTypeDefinition.php (storage `child_table\|inline\|attachment`) |
| CON-14 | `Extensions\ExtensionPayload` | redesign | `public static function rules(): array` (СТАТИЧЕСКИЙ); `public static function fromArray(array $data): static`; `public function toArray(): array` | ядро | Порядок «валидировать, потом гидрировать» в контракте вывернут: `DocumentValidator` обязан сперва вызвать `fromArray($data)` на НЕПРОВЕРЕННЫХ данных и только затем спросить `rules()` у полученного объекта. Контракт компенсирует это семантическим требованием «implementations should be lenient about absent optional keys» — непроверяемым обещанием, которое каждый реализатор нарушит по-своему, а ошибка выродится в общий сбой гидрации вместо адресного `extension_payload_invalid`. Статический `rules()` снимает зависимость по порядку целиком. `: self` → `: static` — возврат конкретного класса-реализации, а не интерфейса | packages/core/src/Contracts/Extensions/ExtensionPayload.php:23; packages/core/src/Content/DocumentValidator.php:505-506 |
| CON-14.1 | `ExtensionPayload::rules(): array` (instance) | redesign | `static rules(): array` | ядро | Валидация обязана быть доступна ДО гидрации | packages/core/src/Content/DocumentValidator.php:505-506 |
| CON-15 | `Extensions\ProvidesViewerProjection` | keep | без изменений: `projectForViewer(string $viewerId, array $instances): array` | ядро | **Качество:** надёжность и расширяемость одновременно — контракт сегрегирован от `ExtensionHandler` (render-only расширению нечего проецировать) и несёт ЗАПИСАННОЕ правило сложности: обработчику отдаётся вся страница разом и он обязан ответить одним пакетным запросом, состояние ключуется парой `(messageId, instanceId)`, а не одним `instanceId`. Это ровно тот класс защиты, который отсутствует у presence (BLOCK-1) и был потерян в `SearchDriver` (CON-11). **Потребитель:** `PollHandler` (`packages/poll`), хук `ViewerProjection` (`EXT-14`). **Тест:** `tests/Feature/ViewerProjectionReadPathTest.php`, `tests/Feature/BroadcastViewerExtensionStateTest.php`, `tests/Feature/ViewerProjectionCapabilitiesTest.php`. **Что замораживаем:** обязательство O(k), а не O(n·k) — снять его после релиза нельзя, и снимать не нужно | packages/core/src/Contracts/Extensions/ProvidesViewerProjection.php:32; root/core-boundary.md M-18 |
| CON-16 | `Mentions\MentionRepository` | redesign | `forUser(string\|int $userId, ?string $cursor = null, ?int $limit = null, ?string $panel = null): CursorPaginator`; `storeForMessage(string\|int $messageId, array $userIds, ?string $panel = null): void` | ядро | Поведение контракта верно и охраняется тестами (`tests/Feature/EloquentMentionRepositoryTest.php`, `tests/Feature/PersistMentionsTest.php`), домен `mention` остаётся в ядре по границе C (M-04). Правки — только сквозные: литеральный дефолт `50` вместо `chatom.pagination.default_limit` (REV-06) и `string $messageId` при консьюмерски выбираемой форме ключа (REV-04). Оставить их значит заморозить два расхождения ради нулевой выгоды | packages/core/src/Contracts/Mentions/MentionRepository.php:17,29; packages/core/config/chatom.php:142 |
| CON-17 | `Messages\MessagePipe` | redesign | `handle(SendMessageData $data, Closure $next): Message` | ядро | Возврат `mixed` на ЦЕНТРАЛЬНОМ шве расширяемости (`EXT-05`, M-14, УСЛ-2: пять внешних пайпов встраиваются в объявленные позиции) не обещает ничего — а именно этот контракт feature-пакет реализует, чтобы вклиниться в отправку. Фактический возврат детерминирован: каждый пайп возвращает результат `$next($data)`, а хвост конвейера возвращает `Message`; отказ выражается броском `MessageRejectedException`, не возвратом. Сужение до `Message` не меняет ни одного поведения и превращает шов из «верните что-нибудь» в проверяемый контракт (P2.8 сможет его канонизировать) | packages/core/src/Contracts/Messages/MessagePipe.php:17; root/core-boundary.md §4 |
| CON-18 | `Messages\MessageRepository` | redesign | `create()`, `find()`, `findByClientMessageId()`, `update()`, `getHistory(…, ?int $limit = null, …)`, `latestInChannel()`, `countUnread()` — с идентификаторами `string\|int`; вместо `softDelete(Message): void` — **два** различённых перехода: `deleteByAuthor(Message $message): void` и `deleteByModeration(Message $message, Chatable $actor): void` (форма tombstone и колонки — P4) | ядро | Публичный API принимает `DeleteScope` (`self` / `everyone`), но контракт хранения его не выражает, и `MessageService::delete()` вызывает `softDelete()` БЕЗОТНОСИТЕЛЬНО скоупа: `DeleteScope::SelfOnly` сегодня удаляет сообщение для ВСЕХ, а различие живёт только в полезной нагрузке события. Замораживать поверхность, где объявленный режим не имеет реализации, запрещено правилом D17 напрямую. Второе — авторское и модерационное удаления суть разные переходы с разными последствиями (публичный tombstone против приватной причины в аудите), и разбор block/buzz называет их разными контрактами; выражать оба одним `softDelete` значит навсегда лишить консьюмера возможности их различить | packages/core/src/Contracts/Messages/MessageRepository.php:20,52; packages/core/src/Services/Messages/MessageService.php:140-145; findings/ref-block-buzz-deep.md §11 п. 6 |
| CON-18.1 | `MessageRepository::softDelete(Message $message): void` | redesign | два метода — см. строку CON-18 (`NEW-04`) | ядро | Скоуп удаления не выражен контрактом; `DeleteScope::SelfOnly` не наблюдаем в хранении | packages/core/src/Services/Messages/MessageService.php:140-145 |
| CON-18.2 | `MessageRepository::getHistory(..., int $limit = 50, ...)` | redesign | `..., ?int $limit = null, ...` | ядро | REV-06: дубль дефолта пагинации | packages/core/src/Contracts/Messages/MessageRepository.php:59 |
| CON-19 | `Pins\PinRepository` | redesign | `pin()`, `unpin()`, `paginateForChannel(…, ?int $limit = null, …)` — с идентификаторами `string\|int` | ядро | Семантика контракта верна и явно записана (идемпотентность через `wasRecentlyCreated`, «событие = переход состояния»), домен `pin` остаётся в ядре по границе C (M-05); поведение охраняется `tests/Feature/PinServiceTest.php` и `tests/Feature/PinHttpTest.php` (прямых ссылок на контракт в тестах — `0`, охрана идёт через сервис). Правки только сквозные — REV-06 и REV-04 | packages/core/src/Contracts/Pins/PinRepository.php:15,46 |
| CON-20 | `Presence\PresenceStore` | redesign | `touch(string $scope, string $member, int $ttlSeconds): void`; `forget(string $scope, string $member): void`; `has(string $scope, string $member): bool`; `hasMany(string $scope, array $members): array<string, bool>`; `members(string $scope): array<int, string>`; `lastTouchedAt(string $scope, string $member): ?CarbonInterface` — метод `keys(string $pattern)` снимается | контракт+Null в ядре → пакет: chatom-presence | Блокирующая находка `BLOCK-1` целиком — разбор, три варианта и цена в разделе 2. Кратко: `keys(string $pattern)` замораживает перечисление по образцу как обязанность КАЖДОГО будущего бэкенда, а официальная дока Redis прямо запрещает `KEYS` в прикладном коде; путь отхода, названный докблоком самой реализации (перейти на `SCAN`), непортируем — «scan() wrapper has divergent cursor semantics between the phpredis and predis clients». Замена на скоуп-индекс снимает перечисление keyspace вовсе | packages/core/src/Contracts/Presence/PresenceStore.php:13; packages/core/src/Presence/RedisPresenceStore.php:30-34; findings/P0-P3-rag-sweep-2026-07-26.md F5, F5b |
| CON-20.1 | `PresenceStore::keys(string $pattern): array` | drop | — (метод снимается, замена — `members(string $scope)`) | контракт+Null в ядре → пакет: chatom-presence | Единственный вызов в ядре — `TypingService::typingIn()`; он перечисляет НАЗВАННЫЙ скоуп (`typing:{channel}:`), а не keyspace, то есть образец здесь эмулирует то, что скоуп даёт напрямую | packages/core/src/Services/Presence/TypingService.php:74 |
| CON-20.2 | `PresenceStore::touch/forget/exists/lastTouchedAt(string $key, …)` | redesign | пара `(string $scope, string $member)` вместо склеенного `$key`; `exists` → `has` + пакетный `hasMany` | контракт+Null в ядре → пакет: chatom-presence | Склеенный ключ есть скрытая схема внутри строки: контракт не объявляет, как её собирать, и каждая реализация склеивает по-своему. Пакетный `hasMany` закрывает вторую половину находки block/buzz: `PresenceService::onlineInChannel()` делает `exists()` НА КАЖДОГО участника — в канале на 500 человек это 500 обращений на один REST-вызов | packages/core/src/Services/Presence/PresenceService.php:84-93; findings/ref-block-buzz-deep.md §9 |
| CON-21 | `Reactions\ReactionRepository` | keep | без изменений: `add()`, `remove()`, `forMessage()`, `summaryFor()`, `ownReactionsForViewer()` | ядро | **Качество:** надёжность — контракт записывает идемпотентность обеих мутаций и правило «событие только на реальном переходе» (`wasRecentlyCreated` / `bool` возврата), то есть ровно то, что `root/philosophy.md` §2.3 требует от денормализованного поля и повторов. Плюс расширяемость чтения: `ownReactionsForViewer(array $messageIds, …)` — пакетный per-viewer оверлей одним запросом на страницу, тот же класс защиты, что `CON-15`. **Потребитель:** `ReactionService`, wire-ресурс сообщения, `packages/forum` (голоса строятся своим доменом, не через этот контракт). **Тест:** `tests/Feature/ReactionServiceTest.php` (прямых ссылок на контракт — `0`, охрана через сервис). **Что замораживаем:** параметров пагинации нет, поэтому REV-06 контракта не касается; владелец записи денормализованного `reaction_summary` — вопрос P4.3, не сигнатуры | packages/core/src/Contracts/Reactions/ReactionRepository.php:15; root/core-boundary.md M-03 |

## 2. Блокирующие находки перед заморозкой

Три находки заведены адресатами сюда решением D18; item не закрывается, пока каждая не
получила непустой вердикт и записанную цену нерешения. «Оставить как есть» — легальный
вердикт, но только с ценой в отдельной колонке.

| Тег | Находка | Вердикт | Целевая форма | Цена, если не решить до freeze | Источник |
|---|---|---|---|---|---|
| BLOCK-1 | `PresenceStore::keys(string $pattern)` в публичном контракте замораживает `KEYS`-семантику: сигнатура обязывает любую будущую реализацию поддерживать перечисление по образцу | **Принят вариант (б) — множество-индекс присутствия по скоупу**, с пакетным опросом (вариант «а») как второй операцией; `keys(pattern)` снимается. Вариант (а) в одиночку отвергнут: он чинит `onlineInChannel()`, но НЕ чинит `typingIn()` — перечислить набирающих текст по списку ключей нельзя, список заранее неизвестен. Вариант (в) «оставить с записанной ценой» отвергнут: цена не разовая, она наследуется каждой будущей реализацией | Контракт говорит скоупами, а не образцами: `touch(scope, member, ttl)`, `forget(scope, member)`, `has(scope, member)`, `hasMany(scope, members): array<string,bool>`, `members(scope): array<int,string>`, `lastTouchedAt(scope, member)`. Скоуп — именованное множество (`online`, `typing:{channelId}`). Портируемость проверена по трём существующим реализациям: Redis — множество с отсечкой по времени; Cache — `CachePresenceStore` УЖЕ ведёт индекс живых ключей ради `keys()`, то есть скоуп у него уже есть, просто не объявлен; Array — карта в памяти. Целевые сигнатуры — строка `CON-20` | Заморозив `keys(pattern)`, мы навсегда обязываем каждый бэкенд presence сканировать keyspace по образцу. Официальная дока Redis: «O(N) with N being the number of keys in the database» и «**Don't use `KEYS` in your regular application code**» — с оговоркой, которую мы обязаны сохранить при переносе: про «блокирует сервер» дока НЕ говорит и приводит контрпример по константам (1 млн ключей ≈ 40 мс); усиление принадлежит докблоку chatom, не Redis. Официальный запрет сильнее констант. Путь отхода, названный самим докблоком (перейти на `SCAN`), непортируем: «Laravel's scan() wrapper has divergent cursor semantics between the phpredis and predis clients». После `1.0.0` снятие метода из публичного интерфейса — major breaking; сегодня — правка одного файла и одного вызывающего (`TypingService::typingIn()`) | packages/core/src/Contracts/Presence/PresenceStore.php:22; packages/core/src/Presence/RedisPresenceStore.php:30-34; packages/core/src/Presence/CachePresenceStore.php:16-24; `RAG:✅ 2026-07-26 — findings/P0-P3-rag-sweep-2026-07-26.md F5 и F5b: https://redis.io/docs/latest/commands/keys/ («consider using SCAN **or sets**»), https://redis.io/docs/latest/commands/scan`; findings/ref-block-buzz-deep.md §9 «самая опасная находка для заморозки» |
| BLOCK-2 | Роль `bot` отсутствует в `MemberRole` (`4` кейса: Owner, Moderator, Member, Guest), хотя D10 вводит ботов как полноправных участников | **Кейс `bot` в `MemberRole` НЕ вводится — доказанный вариант «бот берёт обычную роль».** Доказательство: роль по словарю есть «роль актора В КАНАЛЕ», вход таблицы грантов; машинность же есть свойство САМОГО актора (`ChatAgent extends Chatable`), не его положения в канале. Ввести `bot` роль значит склеить две ортогональные оси и получить неразрешимый случай: automod-бот обязан иметь грант `DeleteAnyMessage`, то есть быть `Moderator`, — и тогда он неотличим от человека-модератора ровно там, где различие нужно (квоты, анти-петля). Ось «человек ↔ машина» выносится из роли и остаётся у актора | (1) `MemberRole` замораживается четырьмя кейсами без изменений. (2) Машинность актора резолвится реестром `NEW-01` через `ChatAgent`. (3) Два следствия, которые обязаны быть закрыты ДО заморозки соответствующих контрактов, иначе решение остаётся половинчатым: **метка машинного происхождения на сообщении** (анти-петля агентов, барьер по типу) — адресат **P2.3**; **отдельная ось лимитов для машинных акторов** (сегодня slow-mode один на всех: бот с человеческой квотой — либо спам, либо помеха) — адресат **P2.4** | Ошибка необратима в обе стороны, и это надо назвать честно. Не ввести кейс сейчас и понадобиться позже: добавление кейса в backed enum аддитивно для чтения, но ломает исчерпывающий `match` в коде консьюмера (`UnhandledMatchError` в рантайме) — класс поломки, который SemVer-политика обязана назвать явно (адресат P2.7). Ввести кейс сейчас и не понадобиться: замороженный enum несёт значение, под которое каждый консьюмер обязан писать ветку грантов, а automod-бот всё равно окажется вне схемы. Цена бездействия (оставить молча) выше обеих: enum замораживается с необъявленным пробелом, и первый же консьюмер с ботами получит бота с грантами гостя либо человека — без записанного правила, какое из двух верно | packages/core/src/Enums/Members/MemberRole.php:11; packages/core/src/Contracts/ChatAgent.php:12; root/glossary.md «Роль участника», «Актор»; findings/00-memory-canon.md §2 D10; findings/ref-block-buzz-deep.md §7 факт 2 и «Вердикт для chatom» |
| BLOCK-3 | Матрица прав одномерна: `ChannelTypeDefinition::allows(MemberRole $role, ChannelAction $action)` смотрит только на роль АКТЁРА, поэтому «модератор удаляет модератора» и «модератор исключает владельца» сегодня разрешены | **Вводится второе измерение — ранг роли, а не трёхмерная таблица грантов.** Полная матрица `грант[роль актёра][действие][роли цели]` отвергнута: она умножает конфиг на число ролей, а консьюмер обязан заполнять её целиком. Ранговое правило даёт то же свойство за одно сравнение и остаётся config-cache safe | (1) `MemberRole::level(): int` — детерминированный ранг (Owner 3, Moderator 2, Member 1, Guest 0); существующий `isPrivileged()` выражается через него. (2) Подмножество `ChannelAction` объявляется **направленными** действиями (совершаемыми НАД другим участником): `DeleteAnyMessage`, `RemoveMembers`, `MuteMembers` и смена роли. (3) Правило: направленное действие требует гранта И `актёр.level > цель.level`; равные ранги запрещены по умолчанию. (4) Опциональное послабление на уровне типа канала — флаг `peer_moderation` в `ChannelTypeDefinition` (по умолчанию `false`). (5) Инвариант «последнего владельца нельзя исключить или понизить» — часть контракта, не деталь реализации. Форма ключей конфигурации — P2.4; точка применения (`SenderAuthorization`, политики) — код, P7 | Сегодня `MessagePolicy` выбирает `DeleteOwnMessage`/`DeleteAnyMessage` ТОЛЬКО по признаку авторства, а `ChannelPolicy::removeMember` проверяет один грант `RemoveMembers` — роль цели не читается нигде. Заморозив одномерную матрицу, мы объявляем публичным обещанием модель прав, в которой модератор может снести владельца канала, и любое последующее ужесточение станет ломающим изменением поведения (запрос, который работал, начнёт получать 403) — а такое изменение SemVer прячет хуже, чем смену сигнатуры: тесты консьюмера краснеют без единой правки его кода. Дополнительно ломается сам смысл гранта: `ChannelTypePresets` раздаёт `DeleteAnyMessage` модератору в трёх пресетах из четырёх | packages/core/src/Support/ChannelTypeDefinition.php:39-43; packages/core/src/Policies/Messages/MessagePolicy.php:49-56; packages/core/src/Policies/Channels/ChannelPolicy.php:67-71; packages/core/src/Support/ChannelTypePresets.php:104-106,137-140,172-174; findings/ref-block-buzz-deep.md §7 факты 4-6 |

## 3. Отсутствующее нужное

Ревизия работает в обе стороны (`root/philosophy.md` §6): не только вычищает лишнее, но и
заводит нужное, чего в черновике нет. Правило D17 применяется и здесь: у КАЖДОЙ строки
названы будущая точка чтения и item, который обязан её произвести, — новый элемент без
точки чтения в снапшот не входит так же, как старый.

| Тег | Что | Зачем (кто потребитель) | Адрес | Основание |
|---|---|---|---|---|
| NEW-01 | `AgentRegistry` — реестр обработчиков агентов поверх `ChatAgent`/`AgentHandler`: `handlerKey` → `AgentHandler`, регистрация FQCN-строками в конфигурации, fail-loud на неизвестном ключе на boot | Точка чтения для `CON-01`/`CON-03`, без которой обе строки остаются мёртвыми объявлениями; потребитель — будущий мост `chatom-botkit` (вне скоупа плана, `OQ-planning-15`) и любой консьюмер с ботами. Будущая точка чтения: listener на `MessageSent`, разбирающий упоминание агента, — тот же механизм, что описан каноном D10 | ядро | Вхождений `AgentRegistry` в `packages/` — `0` при наличии двух контрактов агентов; шов объявлен, механизма нет. Производитель точки чтения — отдельный план работ по коду (планируется P7.2); срок — до `1.0.0` (P8.3). Форма регистрации повторяет `ChatManager`: FQCN-строки, config-cache safe, fail-fast на неизвестном имени. `RAG:— (repo-grounded: findings/00-memory-canon.md §2 D10; packages/core/src/ChatManager.php)` |
| NEW-02 | Трейт `InteractsWithChatom` — дефолтная реализация `Chatable` на модели консьюмера | DX-обёртка точки входа: докблок `Contracts/Chatable.php:9` обещает её дословно («the InteractsWithChatom trait provides a default implementation»), ADR-001 объявляет её основным путём; файла нет — упоминаний `InteractsWithChatom` в `packages/` ровно `1`, и это то самое обещание | ядро (DX-обёртка) | **Пробел зафиксирован здесь, вердикт выносит P2.2.** «Состав и правило паритета фасада» и судьба DX-обёрток прямо исключены из Scope этого item'а и входят в Scope P2.2 (разделы 6–8 этого же артефакта); gap-лист адресует `CONTRA-8` туда же. P2.1 обязан назвать пробел, а не решить за фазу-владельца: два законных исхода — ввести трейт либо снять док-обещание (тогда правка докблока — работа P7, а страница документации — P8.1) |
| NEW-03 | `GrantableAction` — минимальный шов оси действий: контракт, который реализуют backed-enum'ы действий (ядровый `ChannelAction` и собственные enum'ы feature-пакетов) | Позволяет `packages/forum` выражать `create_topic`/`accept_answer`/`manage_tags` СВОИМ типизированным enum'ом через ту же матрицу грантов, из-за чего форумные кейсы можно убрать из ядрового `ChannelAction` (доменная утечка `TERM-01`/`GAP-01`), не теряя типизации. Потребитель: `ChannelTypeDefinition::allows()`, `SenderAuthorization`, policies | ядро | Ядровый enum `ChannelAction` несёт три форумных кейса — утечка домена feature-пакета в замораживаемый enum ядра; словарь запрещает поднимать термины `topic`/`tag` в ядро. Точка чтения существует уже сегодня: `allows(MemberRole $role, ChannelAction\|string $action)` принимает строку, то есть механизм работает и без типизации — контракт лишь возвращает ей проверяемость. Форму реестра и объявление точки расширения фиксирует P2.6, ключи конфигурации — P2.4 |
| NEW-04 | Второй контракт удаления: авторское (`deleteByAuthor`) и модерационное (`deleteByModeration`) как РАЗНЫЕ переходы, с публичным tombstone и приватной причиной в аудите | Сегодня оба выражены одним `softDelete()`, а публичный `DeleteScope::SelfOnly` вообще не наблюдаем в хранении. Потребитель: `MessageService::delete()`, политики, wire-ответ и broadcast (что видит участник после удаления) | ядро | `MessageService::delete()` вызывает `softDelete()` безотносительно `DeleteScope`; скоуп живёт только в событии. Реализация строки — `CON-18`. Колонки и форма tombstone — P4; отражение в wire-формате и событиях — P2.5/P2.3. `RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §11 п. 6` |
| NEW-05 | Пакетный и скоуповый опрос присутствия: `hasMany(scope, members)` и `members(scope)` вместо перечисления keyspace | Материализация целевой формы `BLOCK-1`. Потребители существуют уже сегодня и оба страдают: `TypingService::typingIn()` (перечисление) и `PresenceService::onlineInChannel()` (`exists()` на каждого участника — 500 обращений к Redis на один REST-вызов в канале на 500 человек) | контракт+Null в ядре → пакет: chatom-presence | Строка ведёт учёт «нужного, чего нет» отдельно от вердикта по существующему контракту; сам вердикт и целевые сигнатуры — `CON-20`, разбор и цена — `BLOCK-1`. Дублирования решения нет: здесь фиксируется факт «пакетного контракта в коде не существует», там — что делать с существующим |
| NEW-06 | `ChannelMemberRepository` — контракт членства и курсора прочтения, отделённый от `ChannelRepository` | Консьюмер, подменяющий хранение каналов, не обязан реализовывать управление членством и read-state, и наоборот. Потребители: `SenderAuthorization`, `ReadReceiptService`, пайп `AuthorizeSender`, push-fan-out | ядро | `11` из `18` методов `ChannelRepository` относятся к членству и read-state — два отдельных модуля карты границы (M-01, M-02) и два отдельных термина словаря. Продукт `redesign` строки `CON-08`; здесь перечислен как новый публичный элемент, чтобы реестр отсутствующего был полным |

## 4. Сквозные решения по сигнатурам

Оси, которые нельзя решать контракт-за-контрактом: решение принимается один раз и
применяется ко всем строкам раздела 1.

| Тег | Ось | Решение | Почему | Влияние на P2.7/P2.8 |
|---|---|---|---|---|
| REV-01 | Хвостовой `?string $panel = null` | Правило по форме первого аргумента: метод, принимающий ИДЕНТИФИКАТОР, получает `?string $panel = null` ПОСЛЕДНИМ параметром; метод, принимающий МОДЕЛЬ, панель не принимает (дискриминатор несёт сама модель). Драйверы, `PresenceStore`, `MessagePipe`, `ExtensionHandler` панель не принимают — они не адресуют хранилище | Сегодня правило соблюдается фактически, но нигде не записано, поэтому `SearchDriver::deleteMessage()` выпал из него незамеченным (CON-11): движок, индексирующий несколько панелей, не может выполнить удаление детерминированно. Записанное правило превращает пропуск из вкусовщины в проверяемое отклонение | P2.7 классифицирует добавление `?string $panel = null` в хвост как аддитивное (MINOR) — но только при сохранении позиции; P2.8 проверяет правило машинно по сигнатуре (последний параметр + имя `panel`), а не глазами |
| REV-02 | Форма возвращаемых типов: привязка публичного контракта к Illuminate | Привязка ПРИНИМАЕТСЯ и фиксируется поимённо: `Illuminate\Contracts\Pagination\CursorPaginator` (контракт, не реализация) для лент, `Illuminate\Support\Collection` для ограниченных наборов, `Illuminate\Database\Eloquent\Model` — только там, где предмет и есть модель домена. Отвергается `mixed` в любом публичном возврате и `Collection<int, mixed>` без параметра типа | Ядро по определению слоя знает `illuminate/*`, и отказ от Illuminate-типов дал бы собственную иерархию коллекций — цену, которую платить незачем. Но привязка обязана быть ЯВНОЙ и одинаковой: сегодня `MessagePipe` возвращает `mixed`, `SearchDriver` — `Collection<int, mixed>`, и оба «типа» не обещают ничего. `ExtensionHandler` — единственная строка, где Eloquent-привязка отвергнута (CON-13): предмет там не модель домена, а экземпляр расширения, у которого модели может не быть | P2.7 объявляет сужение возврата (`mixed` → `Message`) ломающим для реализатора контракта и аддитивным для вызывающего — разные стороны шва получают разную классификацию; P2.8 канонизирует FQCN возвращаемых типов, а не короткие имена |
| REV-03 | Имена параметров как часть контракта | **Имена параметров ВХОДЯТ в замороженный контракт.** Расхождение с Laravel принимается сознательно и записывается: Laravel исключает named arguments из BC-гарантии, эталонные пакеты экосистемы — включают в канонизацию снапшота, а кодстайл chatom предписывает вызовы именованными аргументами | Выбрать «как Laravel» и «как эталон экосистемы» одновременно нельзя — это взаимоисключающие варианты, а не нюанс формулировки. Решает состав вызывающего кода: если наш собственный код зовёт контракты именованными аргументами, переименование параметра ломает нас же, и объявлять его небьющим — самообман. `RAG:✅ 2026-07-26 — findings/P0-P3-rag-sweep-2026-07-26.md F4: «Named arguments are not covered by Laravel's backwards compatibility guidelines» https://laravel.com/docs/13.x/releases` | P2.7 классифицирует переименование параметра как MAJOR и обязан записать расхождение с Laravel явно (консьюмер придёт с ожиданием Laravel-политики); P2.8 включает имена параметров в канонизацию снапшота — иначе правило недоказуемо |
| REV-04 | Представление идентификатора: `string\|int` против `string` | **`string\|int` для ЛЮБОГО идентификатора сущности chatom и актора** — канал, сообщение, участник, пин, реакция, экземпляр расширения. `string` остаётся только там, где значение не есть ключ (`$emoji`, `$actionId`, `$scope`, `$pattern`, имя панели) | Сегодня акторы типизированы `string\|int`, а ключи сущностей — `string`, хотя `IdStrategy` даёт консьюмеру выбор из трёх форм ключа, включая auto-increment bigint (охраняется `tests/Feature/BigintKeyStrategyModelsTest.php`). Контракт, жёстко требующий `string`, молча противоречит объявленной оси настраиваемости `root/philosophy.md` §3 и заставляет каждого вызывающего кастовать — что код и делает (`(string) $channel->getKey()`). Обратное решение («всё `string`») тоже возможно, но оно означало бы объявить `AutoIncrementIds` второсортной стратегией, чего D11/P4 не решали | P2.7: расширение `string` → `string\|int` аддитивно для вызывающего и ломающе для реализатора — та же двусторонняя классификация, что REV-02; P2.8 канонизирует union целиком, а не первый член |
| REV-05 | Значимые типы объявленной оси драйвера | **Тип, входящий в сигнатуру контракта, оставшегося в ядре объявленной осью, остаётся в ядре вместе с ним.** Конкретно: `PushNotificationData` остаётся в ядре, хотя `root/core-boundary.md` §3 числит его в составе уезжающего chatom-push | Иначе ядро несёт `use` из пространства имён feature-пакета — прямое нарушение инварианта L1 и direction-теста УСЛ-5, которые сегодня дают `0`. Это не переоткрытие D11: решение D11 назначает адрес МОДУЛЮ, а не форме параметра объявленной оси; тот же приём уже применён P1.4 к вложениям — слот в DTO, в wire-ответе и в форме таблицы назван «остатком в ядре» и ценой решения, а не дефектом. Расхождение с §3 `root/core-boundary.md` названо явно и передано владельцу состава пакетов | P2.7 относит такие типы к публичной поверхности ядра наравне с контрактом (их правка ломает ось); P2.8 включает их в снапшот ядра. Синхронизация строки «Уезжает» в `root/core-boundary.md` §3 chatom-push — адресат **P3.1** (финализация состава пакетов) |
| REV-06 | Nullable и дефолты пагинации | **`?int $limit = null` вместо `int $limit = 50`** во всех контрактах; `null` означает «взять `chatom.pagination.default_limit`». Литеральный дефолт из замораживаемой сигнатуры уходит | `limit = 50` встречается в контрактах `4` раза и дублирует `chatom.pagination.default_limit` (`50`) — второй источник одного дефолта, ровно та ошибка, от которой защищает конвенция типизированной обёртки конфигурации («дефолт продублирован в трёх местах и расходится»). Расхождение уже началось: `SearchDriver::search()` несёт собственный дефолт `20`, не совпадающий ни с `default_limit` (`50`), ни с `max_limit` (`100`). Замороженный литерал делает настраиваемость (`root/philosophy.md` §2.4) ложной: ключ есть, а сигнатура его перебивает | P2.7: смена значения дефолта в сигнатуре — ломающая, смена значения в конфигурации — нет; после правки ось остаётся одна. P2.8 проверяет отсутствие числовых литералов в дефолтах публичных методов пагинации |
| REV-07 | Гранулярность прав: операция против поля | **Гранулярность остаётся на уровне ОПЕРАЦИИ** (`UpdateChannel` целиком); поле-уровневые гранты в замораживаемый контракт не вводятся. Консьюмер, которому нужно «участник правит тему, админ правит имя», пользуется объявленным швом — переопределением политики панели (`Panel::policies()`, `PanelPolicyResolver`, `EXT-11`) | Разбор block/buzz показывает работающую поле-гранулярность (topic/purpose — членам, name/visibility — админам) и требует решить вопрос ЯВНО, иначе консьюмер обойдёт ядро. Решение «нет» обосновано составом: поле-уровневая матрица умножается на число колонок канала, а колонки замораживает P4 — то есть матрица строилась бы на ещё не утверждённом наборе. Ключевое отличие от BLOCK-3: там пропуск делает публичное обещание ЛОЖНЫМ (модератор сносит владельца), здесь — лишь неполным, и неполноту закрывает объявленный шов, а не обход ядра | P2.7 фиксирует, что расширение `ChannelAction` новыми кейсами аддитивно, а дробление существующего кейса на поле-уровневые — ломающее; P2.8 снимок enum'а действий охраняет от тихого дробления. `RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §7 факт 7 и «Вердикт для chatom»` |

## 5. Что не решается здесь

Строка называет вопрос, который ревизия контрактов подняла или которого коснулась, и
единственного владельца решения. Отсутствие строки в этой таблице не делает вопрос
решённым в разделах 1–4.

| Вопрос | Адресат |
|---|---|
| Состав фасада `Chatom\Facades\Chatom`, правило паритета «докблок ↔ реализация», поведение при отсутствующем feature-пакете; **вердикт по трейту `InteractsWithChatom` (`NEW-02`)** и по `Testing/`-фейкам ядра | P2.2 (разделы 6–8 ЭТОГО артефакта) |
| Имена и payload событий; метка машинного происхождения сообщения и барьер анти-петли (следствие `BLOCK-2`); гарантия «вещание после коммита, fire-and-forget» как записанное обязательство `CON-09`; отражение двух видов удаления (`NEW-04`) в событиях | P2.3 |
| Дерево config-ключей и per-panel override; ключи ранга и флага `peer_moderation` (следствие `BLOCK-3`); отдельная ось лимитов для машинных акторов (следствие `BLOCK-2`); инфраструктурно-нейтральные дефолты `chatom.drivers.*`; ключ `pagination.default_limit` как единственный источник дефолта (`REV-06`) | P2.4 |
| Роуты, конверт ответа, курсоры, коды ошибок и лимиты; развилка proxy-vs-presigned для локатора вложения (`CON-12`); слот вложений в wire-ответе ядра; резолв «id → актор» пакетным методом, если он понадобится (следствие `CON-05`); вердикты по остальным `ENUM-*`, чьи значения уходят на провод (`MessageStatus` — уже адресован `TERM-04`, `MessageType`, `DeleteScope`) | P2.5 |
| Реестр точек расширения и разложение pipeline по объявленным позициям; форма реестра оси действий (`NEW-03`); судьба `Panel::host` по правилу D17; статус `PanelRegistry`, `ChatomDocument`, `MessageResource`, `SenderAuthorization`, `MessageExtensionResolver`, `ViewerProjection`, `Support\Config` — `7` обращений `packages/forum`, классифицированных «требует контракта» | P2.6 |
| Разметка `@api`/`@internal` (в ядре сегодня `0` вхождений) и определение ломающего изменения по каждому классу элемента; классификация всех решений раздела 4; классификация добавления кейса в backed enum (следствие `BLOCK-2`) | P2.7 |
| Механизм исполняемого снапшота и его канонизация: имена параметров (`REV-03`), FQCN возвращаемых типов (`REV-02`), union идентификаторов (`REV-04`), машинная проверка правила панельного параметра (`REV-01`) | P2.8 |
| Имена пакетов на Packagist, вендор, composer-констрейнты и метапакет; **синхронизация строки «Уезжает» chatom-push в `root/core-boundary.md` §3 с решением `REV-05`** | P3.1 |
| Namespace-канон вынесенных модулей, раскладка папок, канон ServiceProvider, порядок безопасного переезда классов | P3.2, P3.3, P3.4, P3.5 |
| Таблицы, колонки и индексы, которых требует изменённый контракт: форма tombstone и различение двух удалений (`NEW-04`), детерминированный идентификатор прямого канала (`CON-08.1`), форма ключа под три ID-стратегии (`REV-04`), владелец записи денормализованного `reaction_summary` | P4.1, P4.2, P4.3 |
| Реализация тестов и arch-тестов, охраняющих решения этого раздела; бутстрап «ядро в одиночестве» (УСЛ-3); отсутствие прямых тестов на `CON-19`/`CON-21`/`CON-07` (охрана идёт через сервисы) | P5.1, P5.2 |
| Правка `packages/**` под утверждённые здесь сигнатуры, снятие док-обещания в докблоке `Chatable`, устранение `2` дефектов обращения `forum` в ядро | P7 (планирует), отдельный план работ по коду (исполняет) |

## 6. Фасад и точка входа консьюмера

Раздел замораживает СОСТАВ точки входа: что консьюмер получает через
`Chatom\Facades\Chatom`, чего не получает сознательно и что происходит при обращении к
возможности, уехавшей в feature-пакет. Вердикты по самим контрактам — раздел 1; разметка
`@api`/`@internal` — P2.7; механизм снапшота — P2.8. Разделы 1–5 этим разделом не
переписываются.

**Живость фасада (D17) — названа, а не подразумевается.** Вызовов фасада в монорепо — `0`
(на `45e14d5`), резолвов алиаса `app('chatom')` — `0`, тестов, трогающих корневой менеджер, —
`0` (команды — «Числа разделов 6–8»). Это не «мёртвый код»: собственные пакеты монорепо
(`forum`, `poll`, `voice`) — СЛОИ, а не консьюмеры, и обязаны ходить через внедрение
зависимостей, а не через фасад — обратное нарушило бы `L3`/`L7`
(`RAG:— (repo-grounded: root/layering-rules.md §2 L3, L7)`). Но правило D17 требует точки
чтения И теста, а внешний консьюмер (FlexCRM, трек `clients/*`) доказательством внутри репо
быть не может. Поэтому вердикты раздела действуют с ЗАПИСАННЫМ условием: класс `FAC-*`
входит в снапшот P2.8 только вместе с **тестом точки входа** — резолв алиаса `chatom`, вызов
каждого прокси, паритет докблока (раздел 8). Адресат теста — **P5.1**; срок — до объявления
`1.0.0` (**P8.3**). Теста нет к тегу — фасад в снапшот не входит, а не «замораживается на
слово».

**Правило возврата: сервис замораживается КЛАССОМ, а не интерфейсом.** Прокси отдают
конкретные `final readonly`-классы сервисов, и интерфейсов на них НЕ заводится. (1) Сервис —
оркестрация, а не шов подмены: подменив `MessageService`, консьюмер обойдёт конвейер отправки
и вместе с ним гранты типа канала, slow-mode и валидацию содержимого — то есть ровно те
гарантии, которые ядро обещает; расширение идёт объявленными швами (`EXT-05` пайпы, `EXT-02`
панели, `EXT-04` расширения), а не заменой оркестратора. (2) Хранение — другое дело, и там шов
есть: репозитории объявлены через `bind()` (раздел 1), и именно поэтому они НЕ отдаются
фасадом (список ниже). (3) Цена решения записана: публичным становится каждый `public`-метод
пяти классов сервисов, поэтому граница публичности проводится разметкой `@api`/`@internal`
**на методах** — обязанность **P2.7** (сегодня разметки в ядре `0`, раздел «Числа» выше).
(4) Расхождения с конвенцией эталона нет: она требует «интерфейсы в `Contracts/**` + facade над
Manager», и интерфейсы у chatom есть — это `21` контракт раздела 1; фасад же стоит над
Manager'ом, как у vaulter. `RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md
«Сводные конвенции» п. 7 (vaulter `Vaulter\Facades\Vaulter` над `VaulterManager`)`

| ID | Прокси | Возврат | Вердикт | Целевая сигнатура | Адрес по D11 | Поведение без пакета | Источник |
|---|---|---|---|---|---|---|---|
| FAC-01 | `channels()` | `ChannelService` | keep | `channels(): ChannelService` — без изменений | ядро | не применимо (ядро) | packages/core/src/Chatom.php:39; root/core-boundary.md M-01 |
| FAC-02 | `messages()` | `MessageService` | keep | `messages(): MessageService` — без изменений | ядро | не применимо (ядро) | packages/core/src/Chatom.php:44; root/core-boundary.md M-01 |
| FAC-03 | `reactions()` | `ReactionService` | keep | `reactions(): ReactionService` — без изменений | ядро | не применимо (ядро) | packages/core/src/Chatom.php:49; root/core-boundary.md M-03 |
| FAC-04 | `pins()` | `PinService` | keep | `pins(): PinService` — без изменений; строка `@method` в докблоке фасада ОБЯЗАТЕЛЬНА (раздел 8) | ядро | не применимо (ядро) | packages/core/src/Chatom.php:54; research/04-gap-list.md GAP-02 |
| FAC-05 | `readReceipts()` | `ReadReceiptService` | keep | `readReceipts(): ReadReceiptService` — без изменений | ядро | не применимо (ядро) | packages/core/src/Chatom.php:59; root/core-boundary.md M-02 |
| FAC-06 | `typing()` | `TypingService` | move | — снимается с фасада ядра вместе с сервисом; прокси объявляет ФАСАД ПАКЕТА `chatom-presence` | пакет: chatom-presence | fail-loud: `MissingChatomPackageException` с именем пакета к установке | packages/core/src/Chatom.php:64; root/core-boundary.md M-07 и §3 chatom-presence |
| FAC-07 | `presence()` | `PresenceService` | move | — снимается с фасада ядра вместе с сервисом; прокси объявляет ФАСАД ПАКЕТА `chatom-presence` | пакет: chatom-presence | fail-loud: `MissingChatomPackageException` с именем пакета к установке | packages/core/src/Chatom.php:69; root/core-boundary.md M-07 и §3 chatom-presence |
| FAC-08 | `panel(string $name = 'default')` | `Panel` | keep | `panel(string $name = 'default'): Panel`; бросает `UnknownPanelException` — бросок есть часть контракта, а не деталь реализации | ядро | не применимо (ядро) | packages/core/src/Chatom.php:79; packages/core/src/Exceptions/Panels/UnknownPanelException.php |
| FAC-09 | `panels()` | `PanelRegistry` | keep | `panels(): PanelRegistry` — без изменений; поверхность самого реестра (`EXT-02`) замораживает P2.6 | ядро | не применимо (ядро) | packages/core/src/Chatom.php:87; root/core-boundary.md M-12 |
| FAC-10 | `registerPanel(...)` | `void` | drop | — снимается; рантайм-регистрация остаётся ОДНА — через реестр (`panels()->register()` и `panels()->registerProvider()`) | ядро | не применимо (ядро) | packages/core/src/Chatom.php:96; packages/core/src/Panels/PanelRegistry.php:22,27 |

Сигнатура `FAC-10` на `45e14d5` — `registerPanel(ChatPanelProvider|Panel $panel): void`
(union записан вне таблицы: символ `|` внутри ячейки ломает машинную проверку столбцов).

**Почему `FAC-04` — `keep`, а не «дополнить докблок».** Прокси `pins()` публичен, домен пинов
остаётся в ядре (`M-05`), потребитель — консьюмер, работающий с закреплениями; значит
документированная поверхность обязана его нести, и правка докблока — СЛЕДСТВИЕ вердикта, а не
сам вердикт. Обратный исход (`pins()` признаётся `@internal` и уходит с фасада) отвергнут:
пины — такая же возможность уровня домена, как реакции, и их сокрытие сделало бы состав фасада
произвольным. Чем такой дрейф ловится ВПРЕДЬ — раздел 8; сам дрейф измерен: `9` строк
`@method` против `10` прокси (на `45e14d5`, команды — «Числа разделов 6–8»).

**Почему `FAC-06`/`FAC-07` — `move`, а не «оставить прокси в ядре».** Сервисы уезжают с `M-07`,
и прокси уехать ОБЯЗАН: оставленный в ядре, он несёт возвратный тип из пространства имён
feature-пакета, то есть `use` ядра на пакет — прямое нарушение `L1` и direction-теста `УСЛ-5`,
которые сегодня дают `0`. Три варианта рассмотрены:

- **(а) фасад пакета (принят).** `chatom-presence` объявляет собственный фасад со своим
  `@method`-докблоком; ядро о нём не знает. Правило паритета (раздел 8) применяется к нему как
  шаблон, снапшот пакета канонизирует его отдельно от снапшота ядра.
- **(б) макрос на корневом менеджере (`Macroable`), регистрируемый пакетом** — отвергнут:
  макрос не имеет статической сигнатуры, и снапшот P2.8 его не канонизирует, то есть заморозка
  перестала бы охранять ровно ту часть поверхности, которая появляется динамически; IDE-паритет
  тоже теряется.
- **(в) оставить прокси в ядре с нетипизированным возвратом** — отвергнут дважды: нарушает
  `REV-02` (запрет `mixed` в публичном возврате) и не снимает `L1`, если тип всё же назван.

**Fail-loud вместо тихой деградации.** Ядро несёт РЕЕСТР известных вынесенных имён точки входа
(`typing`, `presence` — и далее по мере выноса) со значением «какой пакет ставить», и обращение
к такому имени бросает `MissingChatomPackageException` с текстом, называющим пакет. Тихий
`null` запрещён прямо (`Code Guidance` item'а): он превращает отсутствие слоя в загадочную
ошибку у консьюмера. Прецедент в ядре уже есть — `StorageDriverUnavailableException`
(«silently faking a locator would persist a reference to bytes that were never written, so the
core fails fast»), эталон экосистемы — `Vaulter::for()`.
`RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md п. 8 (vaulter: fail-loud при
отсутствии пакета)` · `RAG:— (repo-grounded: packages/core/src/Exceptions/Drivers/StorageDriverUnavailableException.php:9-15)`.
Имя исключения — рабочее; неймспейс и окончательное имя финализирует **P3.2**, значения реестра
(имена пакетов) — **P3.1**. Реестр вынесенных имён САМ является публичной поверхностью:
добавление имени в него классифицирует **P2.7**.

**Что фасад НЕ отдаёт** (каждый пункт — с инвариантом, который нарушил бы доступ):

1. **Репозитории** (`Contracts/**Repository`) — `L7`: репозиторий есть шов подмены хранения, а
   не путь консьюмера; отданный фасадом, он приглашает писать в таблицы мимо конвейера
   отправки, и гранты типа канала, slow-mode и валидация содержимого перестают быть гарантией.
2. **Конвейер и пайпы** (`MessagePipe`, `chatom.pipeline.send_message`) — `L5`: порядок и
   позиции объявляются реестром (P2.6) и обязаны быть детерминированы независимо от факта
   установки пакета; доступ к конвейеру из фасада сделал бы порядок изменяемым в рантайме.
3. **Драйверы** (`BroadcastDriver`, `PushDriver`, `SearchDriver`, `StorageDriver`,
   `PresenceStore`) и `ChatManager` — `L1` и D11: ось драйвера объявлена конфигурацией
   (`chatom.drivers.*`, config-cache safe); прямой вызов драйвера мимо сервиса обходит
   транзакционные гарантии («после коммита», идемпотентность).
4. **Внутренние сервисы-механизмы** (`SenderAuthorization`, `MessageExtensionResolver`,
   `ViewerProjection`, `DocumentValidator`, `ExtensionActionService`, `IdStrategyResolver`) —
   `L7`: это механизмы, а не возможности; их публикация заморозила бы внутренности, которые
   правятся при каждом изменении поведения ядра. Часть из них получает КОНТРАКТ для
   feature-пакетов — но это точка расширения (P2.6), а не строка фасада.
5. **Модели Eloquent и query-builder** — `L4`/`L7`: модель приходит к консьюмеру как ЗНАЧЕНИЕ
   из сервиса; фасад не отдаёт построитель запросов, иначе форма таблиц становится публичным
   контрактом раньше, чем её утвердит P4.
6. **Панельные и типовые реестры на запись сверх `FAC-09`** — `L5`: штатный путь регистрации —
   FQCN-строки в `chatom.panels` (config-cache safe, канон D2 памяти проекта); рантайм-путь
   остаётся один и объявлен реестром.

**Состав после решений раздела — `7` прокси ядра:** `channels`, `messages`, `reactions`,
`pins`, `readReceipts`, `panel`, `panels` (`10` сегодня минус `2` уехавших минус `1` снятый).
Следствие для конструктора корневого менеджера: сегодня он принимает `8` зависимостей (`7`
сервисов и реестр панелей) и потому не резолвится, если пакет presence не установлен, —
целевых зависимостей `6`. Это правка кода: планирует **P7**, исполняет отдельный план работ.

## 7. DX-обёртки и Testing-фейки

Правило принятия решения для обоих вердиктов ниже — **асимметрия цены**: ввести обёртку
ПОЗЖЕ аддитивно (новый трейт и новый неймспейс `Testing/` — MINOR, классификацию даёт P2.7),
заморозить её СЕЙЧАС — навсегда. Поэтому обёртка вводится только там, где её отсутствие
делает уже данное обещание ложным, а не там, где она «была бы удобна».

| Тег | Обёртка | Вердикт | Потребитель | Адрес | Если не вводим — что делаем с обещанием в доке |
|---|---|---|---|---|---|
| DX-01 | Трейт `InteractsWithChatom` — дефолтная реализация `Chatable` на модели консьюмера (`NEW-02`) | **не вводим** | Консьюмер, реализующий `Chatable` на своей модели пользователя (FlexCRM — первый) | ядро (если бы вводился) | Обещание СНИМАЕТСЯ в трёх местах: докблок `Contracts/Chatable.php:9` — правка кода, планирует **P7**; страницы `docs/**/advanced/extending.md` (EN и RU) — **P8.1**; `ADR-001` помечается `superseded` этим решением — **P8.4** (каталог ADR). Взамен документация несёт ПРИМЕР реализации трёх методов в quick-start, а не обещание готового трейта |
| DX-02 | `packages/core/src/Testing/` — фейки ядра для тестов консьюмера (конвенция 11г эталона) | **не вводим сейчас** | Консьюмер и feature-пакеты, пишущие тесты против ядра | ядро (если бы вводился) | Обещания в доке НЕТ (каталог `Testing/` не упомянут ни в одном документе, поэтому снимать нечего). Тестовая поверхность ядра ОБЪЯВЛЯЕТСЯ из уже существующих элементов: `5` инфраструктурно-нейтральных реализаций (`NullBroadcastDriver`, `NullPushDriver`, `NullSearchDriver`, `NullStorageDriver`, `NullAttachmentProbe`) плюс `ArrayPresenceStore` плюс `19` событий ядра под `Event::fake()`. Состав тестовой поверхности документирует **P5.1**, страницу «тестирование консьюмера» — **P8.1** |

**Почему `DX-01` — «не вводим».** Трейт обязан реализовать три метода `Chatable`
(`getChatomId`, `getChatomName`, `getChatomAvatar`). Только первый выводится из контракта
Eloquent (`getKey()`); два других — угадывание колонок ЧУЖОЙ модели (`name`, `avatar_url`) либо
новая ось конфигурации «в каком атрибуте лежит имя актора». И то, и другое возвращает в ядро
предположение о форме модели идентичности — ровно то, что философия ядра запрещает:
«chatom НЕ является системой идентичности», а `Chatable` существует ИМЕННО как отказ от таких
предположений (`RAG:— (repo-grounded: root/philosophy.md §7; root/glossary.md «Актор»; строка
`CON-02` раздела 1)`). Выгода — экономия девяти строк у консьюмера — не покрывает цену
навсегда замороженной догадки. Решение обратимо: доказанный спрос (несколько консьюмеров,
написавших одинаковую реализацию) вводит трейт аддитивно, и адресат пересмотра назван — **P8.3**
(последняя точка перед `1.0.0`). Цена решения записана и в другую сторону: обещание в доке
живёт с `2026-06` (`1` упоминание в ядре, `2` страницы документации, `ADR-001`), и его снятие —
работа трёх адресатов выше; невыполненное обещание — это `CONTRA-8` gap-листа, и оно
закрывается ЗДЕСЬ вердиктом, а не переносом.

**Почему `DX-02` — «не вводим сейчас».** Конвенция 11г эталона требует фейков как гарантии шва
(`RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md «Сводные конвенции» п. 11г`), но у
chatom эта гарантия уже материализована другим способом: каждая из пяти осей драйвера обязана
иметь реализацию без внешней инфраструктуры (правило `root/core-boundary.md` §1, условие
`УСЛ-3` «ядро в одиночестве»), и эти реализации и есть фейки — им не хватает только
объявленной роли. Второй набор классов дублировал бы их и удвоил поверхность. Цена названа:
(а) у консьюмера нет идиомы `Chatom::fake()`, привычной по `Bus::fake()`/`Mail::fake()`, и
ассерты пишутся на события (`Event::fake()`); (б) роль `Null*`-реализаций как тестовой
поверхности обязана быть ЗАПИСАНА — иначе она остаётся устным знанием (адресаты в таблице).
Расхождение с конвенцией эталона названо явно, а не умолчано.

## 8. Правило паритета докблок ↔ реализация

**Формулировка.** Множество `@method`-строк докблока фасада ТОЖДЕСТВЕННО множеству публичных
прокси корневого менеджера — не только по числу, но и поимённо, с точностью до имени метода,
возвращаемого типа, списка параметров, их типов, ИМЁН и значений по умолчанию (имена параметров
входят в контракт — `REV-03`). Список исключений ПУСТ, и пустота списка есть часть правила:
метод менеджера, которому не место в докблоке, не должен быть публичным вовсе — он размечается
`@internal` (P2.7) либо не появляется на менеджере. Правило применяется К КАЖДОМУ пакету со
своим фасадом (после выноса `M-07` — к фасаду `chatom-presence`), а не только к ядру.

**Машинная проверка — три уровня, все три существуют как команда или тест:**

1. **Дешёвый числовой гейт** (воспроизводим сегодня, годится для CI-шага и для ревью):
   число `@method` равно числу публичных методов менеджера за вычетом конструктора —
   `grep -c '@method' packages/core/src/Facades/Chatom.php` против
   `grep -cE '^\s+public function' packages/core/src/Chatom.php`. На `45e14d5` даёт `9` против
   `11` (то есть `9` против `10` прокси) — измеренный дрейф `GAP-02`. Гейт ловит только
   расхождение ЧИСЛА и потому недостаточен как единственная проверка.
2. **Тест паритета рефлексией** (полная форма правила): `ReflectionClass` корневого менеджера
   даёт публичные методы без конструктора, парсер докблока фасада — объявленные `@method`;
   сравниваются отсортированные канонизированные сигнатуры (имя, возврат, параметры с именами и
   дефолтами). Расхождение в любую сторону — красный тест с печатью обеих сторон. Тот же тест
   выполняет условие живости фасада раздела 6: он резолвит алиас `chatom` и вызывает каждый
   прокси. Адресат — **P5.2** (arch-тесты и машинная охрана заморозки), совместно с **P5.1**
   (бутстрап «ядро в одиночестве», где фасад обязан резолвиться при нуле пакетов).
3. **Снапшот поверхности** (P2.8): класс `FAC-*` входит в исполняемый api-freeze вместе с
   докблоком фасада — канонизируются и сигнатуры прокси, и строки `@method`, поэтому тихое
   расхождение не переживает регенерацию снапшота. Регенерация — только осознанная (env-переменная
   плюс запись решения), CI переменную не ставит. `RAG:✅ 2026-07-26 —
   findings/azguard-vaulter-conventions.md «Сводные конвенции» п. 8`

**Код-ревью как форма проверки здесь НЕ допускается**: правило целиком выражается сравнением
двух машинно извлекаемых множеств, и ровно тот случай, когда ревью применяли по умолчанию, уже
дал дрейф `pins()` — прокси живёт в менеджере с момента написания, а в докблоке его нет.

**Что делать при расхождении** (правило, а не рекомендация): красный паритет чинится
**приведением докблока к реализации**, если прокси признан публичным (вердикт `FAC-*` в разделе
6), либо **снятием прокси**, если он публичным не признан. «Дополнить докблок, чтобы позеленело»
без вердикта в разделе 6 — подмена решения оформлением и дефект ревизии.

**Ввод исключения** (если когда-нибудь понадобится метод менеджера без строки `@method`)
требует новой D-записи в `## 5. Decision Log` плана-владельца и строки в этом разделе; молчаливое
исключение в коде теста — дефект.

### Числа разделов 6–8

Команды выполняются из корня репозитория; дерево — `45e14d5`, неизменность `packages/**`
относительно якоря подтверждена пустым выводом `git diff --stat 45e14d5 HEAD -- packages`.

- Строк `@method` в докблоке фасада — `9` (на `45e14d5`):
  `grep -c '@method' packages/core/src/Facades/Chatom.php`.
- Публичных методов корневого менеджера — `11`, из них прокси — `10` (конструктор не прокси)
  (на `45e14d5`): `grep -cE '^\s+public function' packages/core/src/Chatom.php`.
- Вызовов фасада (`Chatom::<метод>()`) в `packages/**` и `tests/**` — `0` (на `45e14d5`):
  `grep -rn "Chatom::" packages tests --include=*.php | grep -v "Chatom::class" | grep -v "src/Chatom.php" | grep -v "src/Facades/Chatom.php" | wc -l`;
  резолвов алиаса — `0`: `grep -rn "app('chatom')" packages tests --include=*.php | wc -l`;
  импортов фасада вне ядра — `0`:
  `grep -rn "use Chatom\\\\Facades\\\\Chatom" packages tests --include=*.php | wc -l`.
- Вызовов `registerPanel(` вне самого менеджера и докблока фасада — `0` (на `45e14d5`):
  `grep -rn "registerPanel(" packages tests --include=*.php | grep -v "src/Chatom.php" | grep -v "src/Facades/Chatom.php" | grep -v "ForumServiceProvider" | wc -l`
  (у `packages/forum` собственный приватный метод с тем же именем, регистрирующий панель
  дописыванием FQCN в `chatom.panels`, — фасад он не трогает:
  `packages/forum/src/ForumServiceProvider.php:127-140`).
- Публичных методов реестра панелей — `6` (`register`, `registerProvider`, `get`, `has`, `all`,
  `default`) (на `45e14d5`): `grep -cE '^\s+public function' packages/core/src/Panels/PanelRegistry.php`.
- Каталог `packages/core/src/Testing` — не существует, файлов `0` (на `45e14d5`):
  `ls packages/core/src/Testing 2>/dev/null | wc -l`.
- Упоминаний `InteractsWithChatom` в `packages/**` — `1` (докблок `Contracts/Chatable.php:9`),
  файлов трейта — `0` (на `45e14d5`): `grep -rn "InteractsWithChatom" packages/ | wc -l` и
  `find packages -name 'InteractsWithChatom.php' | wc -l`; страниц документации, повторяющих
  обещание, — `2` (EN и RU `advanced/extending.md`).
- Инфраструктурно-нейтральных реализаций осей драйвера в ядре — `5` (`NullBroadcastDriver`,
  `NullPushDriver`, `NullSearchDriver`, `NullStorageDriver`, `NullAttachmentProbe`) плюс
  `ArrayPresenceStore` (на `45e14d5`):
  `ls packages/core/src/Drivers/*/Null*.php packages/core/src/Support/Attachments/Null*.php | wc -l`.
- Событий ядра — `19` (на `45e14d5`): `find packages/core/src/Events -name '*.php' | wc -l`.

## Числа и как они получены

Команды выполняются из корня репозитория; дерево — `45e14d5`, неизменность `packages/**`
относительно якоря подтверждена пустым выводом `git diff --stat 45e14d5 HEAD -- packages`.

- Контрактов ядра — `21` (на `45e14d5`): `find packages/core/src/Contracts -name '*.php' | wc -l`.
- Распределение вердиктов раздела 1 — `keep` `6`, `redesign` `13`, `move` `2`, `rename` `0`,
  `drop` `0`; предмет счёта — сам этот файл, поэтому якорь — item-коммит:
  `awk -F'|' '/^\| CON-[0-9]+ \|/ {gsub(/ /,"",$4); print $4}' plans/2026.07.26-CHATOM-API-FREEZE/root/contracts/public-surface.md | sort | uniq -c`.
- Вхождений `AgentRegistry` в `packages/` — `0` (на `45e14d5`):
  `grep -rn "AgentRegistry" packages/ | wc -l`.
- Файлов трейта `InteractsWithChatom` — `0`, упоминаний имени — `1` (на `45e14d5`):
  `find packages -name 'InteractsWithChatom.php' | wc -l` и
  `grep -rn "InteractsWithChatom" packages/ | wc -l`.
- Вхождений `ChatAgent`/`AgentHandler` вне их собственных файлов — `0`, ссылок в тестах — `0`
  (на `45e14d5`):
  `grep -rn "ChatAgent\|AgentHandler" packages --include=*.php | grep -v "Contracts/ChatAgent.php\|Contracts/AgentHandler.php" | wc -l`
  и `grep -rn "ChatAgent\|AgentHandler" tests | wc -l`.
- Вызовов `->resolveById(` в `packages/**` и `tests/**` — `0` (на `45e14d5`):
  `grep -rn -e '>resolveById(' packages tests --include=*.php | wc -l`; вызовов
  `->resolveFromRequest(` — `1` (`Http/Middleware/ResolveChatomUser.php:37`).
- Вызовов `PresenceStore::keys()` в `packages/**` — `1` (на `45e14d5`):
  `grep -rn -e 'presence->keys(' packages --include=*.php | wc -l` →
  `packages/core/src/Services/Presence/TypingService.php:74`.
- Вхождений `limit = 50` в контрактах — `4` (на `45e14d5`):
  `grep -rn 'limit = 50' packages/core/src/Contracts | wc -l`; значение
  `chatom.pagination.default_limit` — `50`, `max_limit` — `100`
  (`packages/core/config/chatom.php:141-144`).
- Вхождений `@api`/`@internal` в ядре — `0` (на `45e14d5`):
  `grep -rn "@api\b\|@internal\b" packages/core/src --include=*.php | wc -l`.
- Кейсов `MemberRole` — `4`; форумных кейсов в ядровом `ChannelAction` — `3`
  (`CreateTopic`, `AcceptAnswer`, `ManageTags`), `packages/core/src/Enums/ChannelTypes/ChannelAction.php:12`.
- Контрактов, пересекающих границу D11, — `2` (`CON-06`, `CON-07`); остальные `19` остаются
  в ядре, из них `5` — объявленными осями драйвера (`root/core-boundary.md` §1).
