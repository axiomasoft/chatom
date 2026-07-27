# REST-контракт chatom v2 — роуты, конверт, курсоры, ошибки, лимиты

**Статус:** производится item'ом `P2.5` плана `2026.07.26-CHATOM-API-FREEZE`; строка
`root/contracts/rest-wire.md` секции `## 7. Contracts` переводится этим же item'ом
`draft` → `frozen` (D56 — единственный производитель артефакта).

**Что здесь замораживается.** Wire-формат HTTP: состав и адресация `46` эндпоинтов
(`28` core + `18` forum, D12), правило версионирования и депрекации, конверт ответа,
форма курсора, реестр машинно-читаемых кодов ошибок, представление данных на проводе,
лимиты и их наблюдаемость, форма ссылки на медиа. Это единственный контракт фазы, который
потребляется машиной ВНЕ PHP: TS SDK `clients/*` уже написан против него, а по D1 трек SDK
вне скоупа — значит «поправим в клиенте» здесь запрещённый ход, и раздел 8 обязателен
(mitigation R5 пре-мортема).

**Tree anchor всех чисел и команд — `45e14d5`.** Дерево `packages/**` и `clients/**` на
момент производства артефакта совпадает с якорем байт-в-байт
(`git diff --stat 45e14d5 HEAD -- packages clients docs planning` → пустой вывод).

**Правило D17 действует.** Элемент wire-поверхности (роут, код ошибки, кейс enum'а, поле
конверта) входит в замораживаемый контракт, только если у него есть точка испускания в коде
И тест. Элемент без точки — `drop` либо явный `defer` с адресатом и сроком.

---

## 1. Роуты: вердикт на каждый из 46

**Критерий вердикта строки.** `keep` — метод, путь, имя маршрута и статус-код не меняются;
`rename` — меняется только путь либо имя; `redesign` — меняется метод, статус-код, состав
параметров либо семантика ЭТОГО эндпоинта; `move` — роут уезжает в feature-пакет, identity
сохраняется; `drop` — роут снимается. При совпадении оснований действует более сильный
вердикт (`drop` > `redesign` > `rename` > `move` > `keep`) — та же конвенция, которой
`root/contracts/public-surface.md` §1 пользовался для `CON-*`.

**Сквозные правила разделов 3–6 меняют форму ответа ВСЕХ 46 роутов** (единый конверт,
обязательный `meta.cursor`, единый конверт ошибки, идентификаторы строками). Это записано
здесь один раз и НЕ дублируется сорока шестью `redesign` в колонке «Вердикт»: иначе колонка
вырождается в одно значение и перестаёт нести информацию о том, что изменилось у КОНКРЕТНОГО
эндпоинта. Ни один роут не «сохраняется как есть» в смысле байтов ответа — сохраняется его
адресация.

**Адрес по D11** берётся из `root/core-boundary.md` §1/§2, не изобретается: ядро сохраняет
`22` из `28` роутов, уезжают шесть — `RTE-15` (поиск), `RTE-16` (вложения), `RTE-01`,
`RTE-26`, `RTE-27`, `RTE-28` (presence и typing).

**Колонка «Без пакета»** отвечает на вопрос «что видит клиент, когда feature-пакет не
установлен» — правило `REST-RULE-9` раздела 2.

### 1.1. Core (`RTE-01`…`RTE-28`)

| ID | Метод + путь (факт) | Имя | Вердикт | Целевой метод + путь | Целевое имя | Адрес по D11 | Без пакета |
|---|---|---|---|---|---|---|---|
| RTE-01 | POST presence/heartbeat | chatom.presence.heartbeat | move | POST presence/heartbeat | chatom.presence.heartbeat | пакет: chatom-presence | заглушка ядра 501 feature_unavailable, пакет chatom-presence |
| RTE-02 | GET channels | chatom.channels.index | keep | GET channels | chatom.channels.index | ядро (M-01) | ядро: роут есть всегда |
| RTE-03 | POST channels | chatom.channels.store | keep | POST channels | chatom.channels.store | ядро (M-01) | ядро: роут есть всегда |
| RTE-04 | GET channels/{channel} | chatom.channels.show | keep | GET channels/{channel} | chatom.channels.show | ядро (M-01) | ядро: роут есть всегда |
| RTE-05 | PATCH channels/{channel} | chatom.channels.update | keep | PATCH channels/{channel} | chatom.channels.update | ядро (M-01) | ядро: роут есть всегда |
| RTE-06 | DELETE channels/{channel} | chatom.channels.destroy | keep | DELETE channels/{channel} | chatom.channels.destroy | ядро (M-01) | ядро: роут есть всегда |
| RTE-07 | POST channels/{channel}/archive | chatom.channels.archive | keep | POST channels/{channel}/archive | chatom.channels.archive | ядро (M-01) | ядро: роут есть всегда |
| RTE-08 | POST channels/{channel}/unarchive | chatom.channels.unarchive | keep | POST channels/{channel}/unarchive | chatom.channels.unarchive | ядро (M-01) | ядро: роут есть всегда |
| RTE-09 | POST channels/{channel}/members | chatom.channels.members.store | keep | POST channels/{channel}/members | chatom.channels.members.store | ядро (M-01) | ядро: роут есть всегда |
| RTE-10 | DELETE channels/{channel}/members/{member} | chatom.channels.members.destroy | keep | DELETE channels/{channel}/members/{member} | chatom.channels.members.destroy | ядро (M-01) | ядро: роут есть всегда |
| RTE-11 | GET channels/{channel}/messages | chatom.messages.index | keep | GET channels/{channel}/messages | chatom.messages.index | ядро (M-01) | ядро: роут есть всегда |
| RTE-12 | POST channels/{channel}/messages | chatom.messages.store | keep | POST channels/{channel}/messages | chatom.messages.store | ядро (M-01) | ядро: роут есть всегда |
| RTE-13 | PATCH messages/{message} | chatom.messages.update | keep | PATCH messages/{message} | chatom.messages.update | ядро (M-01) | ядро: роут есть всегда |
| RTE-14 | DELETE messages/{message} | chatom.messages.destroy | redesign | DELETE messages/{message}?scope=self либо everyone | chatom.messages.destroy | ядро (M-01) | ядро: роут есть всегда |
| RTE-15 | GET channels/{channel}/search | chatom.channels.search | redesign | GET channels/{channel}/search | chatom.channels.search | пакет: chatom-search | заглушка ядра 501 feature_unavailable, пакет chatom-search |
| RTE-16 | POST channels/{channel}/attachments | chatom.channels.attachments | redesign | POST channels/{channel}/attachments | chatom.channels.attachments | пакет: chatom-attachments | заглушка ядра 501 feature_unavailable, пакет chatom-attachments |
| RTE-17 | GET mentions | chatom.mentions.index | keep | GET mentions | chatom.mentions.index | ядро (M-04) | ядро: роут есть всегда |
| RTE-18 | POST messages/{message}/reactions | chatom.reactions.store | keep | POST messages/{message}/reactions | chatom.reactions.store | ядро (M-03) | ядро: роут есть всегда |
| RTE-19 | DELETE messages/{message}/reactions | chatom.reactions.destroy | redesign | DELETE messages/{message}/reactions/{emoji} | chatom.reactions.destroy | ядро (M-03) | ядро: роут есть всегда |
| RTE-20 | POST messages/{message}/extensions/{instance}/actions | chatom.extensions.actions | keep | POST messages/{message}/extensions/{instance}/actions | chatom.extensions.actions | ядро (M-15) | ядро: роут есть всегда |
| RTE-21 | POST messages/{message}/pin | chatom.pins.store | keep | POST messages/{message}/pin | chatom.pins.store | ядро (M-05) | ядро: роут есть всегда |
| RTE-22 | DELETE messages/{message}/pin | chatom.pins.destroy | keep | DELETE messages/{message}/pin | chatom.pins.destroy | ядро (M-05) | ядро: роут есть всегда |
| RTE-23 | GET channels/{channel}/pins | chatom.channels.pins | keep | GET channels/{channel}/pins | chatom.channels.pins | ядро (M-05) | ядро: роут есть всегда |
| RTE-24 | POST channels/{channel}/read | chatom.reads.store | keep | POST channels/{channel}/read | chatom.reads.store | ядро (M-02) | ядро: роут есть всегда |
| RTE-25 | GET channels/{channel}/unread | chatom.reads.unread | keep | GET channels/{channel}/unread | chatom.reads.unread | ядро (M-02) | ядро: роут есть всегда |
| RTE-26 | POST channels/{channel}/typing/start | chatom.typing.start | move | POST channels/{channel}/typing/start | chatom.typing.start | пакет: chatom-presence | заглушка ядра 501 feature_unavailable, пакет chatom-presence |
| RTE-27 | POST channels/{channel}/typing/stop | chatom.typing.stop | move | POST channels/{channel}/typing/stop | chatom.typing.stop | пакет: chatom-presence | заглушка ядра 501 feature_unavailable, пакет chatom-presence |
| RTE-28 | GET channels/{channel}/online | chatom.presence.online | move | GET channels/{channel}/online | chatom.presence.online | пакет: chatom-presence | заглушка ядра 501 feature_unavailable, пакет chatom-presence |

**Обоснования нетривиальных строк core.**

- **`RTE-14` `redesign`.** `204 No Content` не различает два перехода, которые `NEW-04`
  объявил РАЗНЫМИ (авторское удаление против модерационного), и не отдаёт tombstone, из-за
  чего клиент обязан рефетчить ленту, чтобы узнать, что осталось на месте удалённого
  сообщения. Индустрия здесь единодушна: мягкое удаление сохраняет каркас строки (Matrix
  redaction, ActivityPub Tombstone, GetStream `type: deleted`), а hard-delete рвёт треды и
  курсоры. Целевая форма: `200` + ресурс сообщения в tombstone-состоянии; параметр `scope`
  остаётся в query и становится НАБЛЮДАЕМЫМ (сегодня `DeleteScope::SelfOnly` удаляет для
  всех — `MessageService::delete()` зовёт `softDelete()` безотносительно скоупа). Колонки
  tombstone — P4.1. `RAG:✅ 2026-07-26 — findings/ref-chat-systems.md «Антипаттерны» п. 4`
- **`RTE-15` `redesign`.** Ответ сегодня — плоская коллекция без курсора
  (`MessageResource::collection($results)` над массивом), при этом `limit` принимается: клиент
  получает «первые N без способа взять следующие», то есть ровно тот случай, где о конце
  выборки судить нечем. Целевая форма — тот же курсорный конверт, что у остальных лент
  (`REST-RULE-3`). Возврат драйвера меняется на идентификаторы (`CON-11`), гидрация — на
  вызывающем; для wire-формата это не видно, потому что наружу уходит тот же ресурс сообщения.
- **`RTE-16` `redesign`.** Ответ загрузки не несёт идентификатора вложения вовсе
  (`grep -c "'id'" packages/core/src/Http/Resources/AttachmentResource.php` → `0` на
  `45e14d5`), поэтому единственный способ сослаться на загруженный файл при отправке — прислать
  обратно `url`, `type` и `size_bytes`, которые сервер принимает НА ВЕРУ
  (`SendMessageRequest` валидирует `attachments.*.url` как строку, `size_bytes` как целое).
  Целевая форма — раздел 7: ответ несёт непрозрачный `attachment_id`, тело отправки принимает
  только его.
- **`RTE-19` `redesign`.** Эмодзи передаётся ТЕЛОМ запроса `DELETE`
  (`clients/client/src/client.ts` `reactions.remove` кладёт `body: input`), а тело `DELETE`
  не имеет определённой семантики и вырезается частью промежуточных узлов. Предмет удаления
  обязан быть в самом request-target: `DELETE messages/{message}/reactions/{emoji}`, сегмент
  percent-кодируется (SDK уже кодирует сегменты через `encodeURIComponent`). Идемпотентность
  (`204` на отсутствующей реакции) сохраняется.
- **`RTE-01`/`RTE-26`/`RTE-27`/`RTE-28` `move`.** Уезжают с модулем M-07; путь и имя
  маршрута сохраняются намеренно — `route('chatom.presence.online')` у консьюмера обязан
  пережить вынос (`REST-RULE-8`).

### 1.2. Forum (`RTE-F-01`…`RTE-F-18`)

Пакет `packages/forum` монтируется под ТЕМ ЖЕ префиксом и той же базовой цепочкой middleware,
что ядро, и берёт группу имён `chatom.forum.` — то есть forum-эндпоинт неотличим от
core-эндпоинта для клиента. Адрес по D11 у всех восемнадцати один: `chatom-forum` остаётся
отдельным пакетом (`root/core-boundary.md` §3, «Существующие пакеты»).

| ID | Метод + путь (факт) | Имя | Вердикт | Целевой метод + путь | Целевое имя | Адрес по D11 | Без пакета |
|---|---|---|---|---|---|---|---|
| RTE-F-01 | GET forum/categories | chatom.forum.categories.index | keep | GET forum/categories | chatom.forum.categories.index | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-02 | GET forum/tags | chatom.forum.tags.index | keep | GET forum/tags | chatom.forum.tags.index | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-03 | POST forum/topics | chatom.forum.topics.store | keep | POST forum/topics | chatom.forum.topics.store | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-04 | GET forum/topics | chatom.forum.topics.index | keep | GET forum/topics | chatom.forum.topics.index | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-05 | GET forum/search | chatom.forum.search | redesign | GET forum/search | chatom.forum.search | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-06 | GET forum/topics/{slug} | chatom.forum.topics.show | keep | GET forum/topics/{slug} | chatom.forum.topics.show | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-07 | POST forum/topics/{slug}/accept | chatom.forum.topics.accept | keep | POST forum/topics/{slug}/accept | chatom.forum.topics.accept | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-08 | POST forum/messages/{id}/vote | chatom.forum.messages.vote | redesign | POST forum/messages/{id}/vote | chatom.forum.messages.vote | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-09 | POST forum/messages/{id}/flag | chatom.forum.messages.flag | keep | POST forum/messages/{id}/flag | chatom.forum.messages.flag | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-10 | POST forum/messages/{id}/hide | chatom.forum.messages.hide | keep | POST forum/messages/{id}/hide | chatom.forum.messages.hide | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-11 | POST forum/messages/{id}/restore | chatom.forum.messages.restore | keep | POST forum/messages/{id}/restore | chatom.forum.messages.restore | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-12 | GET forum/topics/{slug}/flags | chatom.forum.topics.flags | keep | GET forum/topics/{slug}/flags | chatom.forum.topics.flags | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-13 | POST forum/flags/{id}/resolve | chatom.forum.flags.resolve | keep | POST forum/flags/{id}/resolve | chatom.forum.flags.resolve | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-14 | POST forum/topics/{slug}/read | chatom.forum.topics.read | keep | POST forum/topics/{slug}/read | chatom.forum.topics.read | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-15 | GET forum/subscriptions | chatom.forum.subscriptions.index | keep | GET forum/subscriptions | chatom.forum.subscriptions.index | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-16 | POST forum/subscriptions | chatom.forum.subscriptions.store | keep | POST forum/subscriptions | chatom.forum.subscriptions.store | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-17 | PUT forum/subscriptions | chatom.forum.subscriptions.update | drop | нет: синоним RTE-F-16 снимается | нет | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |
| RTE-F-18 | DELETE forum/subscriptions | chatom.forum.subscriptions.destroy | redesign | DELETE forum/subscriptions?target_type=&target_id= | chatom.forum.subscriptions.destroy | пакет: chatom-forum | роут не регистрируется, заглушки нет (REST-RULE-9) |

**Обоснования нетривиальных строк forum.**

- **`RTE-F-05` `redesign`.** Один эндпоинт отдаёт ДВЕ разные формы ответа: курсорную
  коллекцию для сортировки «recent» и «голую» ограниченную коллекцию без `meta` для
  relevance-top-N на PostgreSQL (`ForumSearchController::respond()`). Клиент не может ни
  отличить «страниц больше нет» от «этот эндпоинт не пагинируется», ни написать один разбор
  ответа. Целевая форма: конверт всегда один, `meta.cursor` присутствует всегда, у режима
  top-N он равен `null` с самого первого ответа — то есть «конец» выражается тем же
  признаком, что и везде. Дополнительно эндпоинт несёт собственный дефолт лимита `20`,
  расходящийся с `chatom.pagination.default_limit` (`50`, `CFG-08.1` — единственный источник
  дефолта): дефолт снимается, HTTP-слой берёт конфигурационный.
- **`RTE-F-08` `redesign`.** Ответ обёрнут в собственный ключ `{vote}`
  (`new JsonResponse(['vote' => …])`), то есть третий конверт в одном API помимо `{data}` и
  «голого объекта». Приводится к `REST-RULE-1`.
- **`RTE-F-17` `drop`.** `PUT` и `POST` привязаны к ОДНОМУ экшену-upsert'у, то есть роут —
  чистый синоним. Цена синонима уже материализовалась в SDK: `clients/forum/src/client.ts`
  делает `"PUT" as HttpMethod`, потому что глагола нет в объединении методов транспорта, —
  контракт заставил клиента обойти собственную типизацию. Вдобавок `PUT` без идентификатора
  ресурса в request-target (цель подписки приезжает телом) не является `PUT` по смыслу.
  Остаётся один идемпотентный upsert — `RTE-F-16`.
- **`RTE-F-18` `redesign`.** Цель удаления приезжает ТЕЛОМ `DELETE` — та же проблема, что
  `RTE-19`; переносится в query-параметры.
- **`RTE-F-06`/`RTE-F-07`/`RTE-F-12`/`RTE-F-14` `keep` с записанным условием.** Эти четыре
  адресуют ресурс `slug`'ом, тогда как core адресует идентификатором. Это легальная публичная
  адресация форума, но она превращает СТАБИЛЬНОСТЬ slug'а в замораживаемое обещание:
  переименование темы после релиза обязано либо не менять slug, либо сохранять редирект.
  Требование записано `REST-RULE-10`; носитель гарантии (колонка и правило её изменения) —
  **P4.1**.

---

## 2. Версионирование и депрекация

**`REST-RULE-8`. Замораживается ОТНОСИТЕЛЬНЫЙ путь и ИМЯ маршрута, а не абсолютный URL.**
Монтажная точка принадлежит консьюмеру: `chatom.route.prefix` — его ключ (`CFG-01.1`,
`frozen`, дефолт `api/v1/chatom`), и пакет не вправе обещать абсолютный путь, которого не
контролирует. Контракт замораживает (а) путь ПОСЛЕ монтажной точки, (б) имя маршрута
`chatom.*` / `chatom.forum.*`. Имя маршрута — стабильный МАШИННЫЙ идентификатор эндпоинта,
путь — производная. Это уже фактический контракт SDK: `ChatomClientOptions.baseUrl`
принимает origin вместе с префиксом, а методы клиента складывают относительные пути.
Следствие: вынос модуля в feature-пакет (раздел 1) обязан сохранить И относительный путь,
И имя — иначе `route()` у консьюмера ломается на установке пакета, которая по замыслу
аддитивна.

**`REST-RULE-9`. Отсутствие feature-пакета наблюдаемо машинно, а не через `404`.** Роут,
который был в ядре ДО выноса (`RTE-01`, `RTE-15`, `RTE-16`, `RTE-26`, `RTE-27`, `RTE-28`),
ядро продолжает регистрировать заглушкой, отвечающей `501` с кодом `feature_unavailable` и
именем недостающего пакета в теле. Основание — то же, по которому ядро сохраняет пять
объявленных осей `chatom.drivers.*` вместе с `Null`-реализациями (`root/core-boundary.md`
§2, УСЛ-3): обещание, данное установившему ядро, не отзывается молча. `404` для этой цели
непригоден — он неотличим от «канала нет» и от опечатки в пути.
Роуты, которых ядро НИКОГДА не обещало (все `RTE-F-*`), заглушки не получают: forum есть
отдельный продукт, а не ось ядра, и регистрировать под него заглушки значило бы вписать
знание о feature-пакете в ядро (нарушение инварианта `L1`).
Цена решения записана: ядро несёт один класс-заглушку и шесть строк регистрации ради
честности — альтернатива («пусть будет 404») дешевле на шесть строк и дороже на каждый
инцидент, где SDK не отличает не установленный пакет от неверного пути.
**Отложенное расширение:** отдельный эндпоинт «что установлено» (capabilities) в v1 НЕ
вводится — `501` даёт ту же информацию по факту обращения, а реестр возможностей требует
собственного словаря и собственной заморозки. Адресат пересмотра по доказанному спросу —
**P8.3**.

**`REST-RULE-10`. Идентификатор в пути обязан быть стабильным либо переживать смену
редиректом.** Замораживая путь, мы замораживаем и СПОСОБ адресации: `RTE-*` адресуют ресурс
идентификатором, `RTE-F-06`/`RTE-F-07`/`RTE-F-12`/`RTE-F-14` — slug'ом темы. Идентификатор в
пути обязан удовлетворять одному из двух: (а) он неизменен на всём жизненном цикле ресурса,
либо (б) прежнее значение продолжает разрешаться в ресурс (редирект `301`) в течение
объявленного окна. Третьего варианта — «slug меняется вместе с заголовком, старые ссылки
умирают» — контракт не допускает: это молчаливый `404` на ранее работавшем URL, то есть
ломающее изменение, совершаемое ДЕЙСТВИЕМ ПОЛЬЗОВАТЕЛЯ, а не релизом. Какой из двух вариантов
выбран для slug'а темы и какой колонкой это обеспечено — **P4.1**.

**`REST-RULE-11`. Версионируется ПУТЬ ЦЕЛИКОМ, мажорно; отдельный эндпоинт не версионируется.**
Сегмент мажорной версии живёт внутри монтажной точки (дефолт `api/v1/chatom` несёт `v1`).
Выбор — модель Discord (`/v10` в пути + lifecycle), а не Slack (без версий, эволюция
методами) и не Matrix (версия на эндпоинт): версия на эндпоинт требует от клиента вести
матрицу «путь × версия», а chatom замораживает конверт и коды ошибок СКВОЗНЫМИ — расщепить
их по эндпоинтам нельзя, не расщепив сам контракт.
`RAG:✅ 2026-07-26 — findings/ref-chat-systems.md «Развилки», строка «Версионирование API»`

**Цена, записанная честно.** Префикс — одно свободное строковое значение конфигурации, и
пакет НЕ может машинно гарантировать присутствие сегмента версии: консьюмер вправе смонтировать
поверхность как `/chat`. Поэтому обещание версии адресовано консьюмеру документацией, а
машинный якорь эндпоинта — имя маршрута, а не путь. Проверка «дефолтный префикс несёт сегмент
версии» — **P5.2**, страница установки — **P8.1**. Переоткрывать `CFG-01.1` (например,
разделив ключ на монтажную точку и неперeопределяемый сегмент версии) этот item НЕ вправе:
строка `root/contracts/config-schema.md` заморожена P2.4.

**`REST-RULE-12`. Депрекация ОТДЕЛЬНОГО эндпоинта — окно, заголовки, документирование.**

| Что | Обязательство |
|---|---|
| Окно | не менее одного MINOR-релиза между объявлением депрекации и снятием; снятие — только в MAJOR |
| Заголовок «устарел» | `Deprecation` — момент вступления депрекации в силу (RFC 9745, structured-field date) |
| Заголовок «перестанет отвечать» | `Sunset` — момент, после которого эндпоинт вправе не отвечать (RFC 8594, HTTP-date) |
| Ссылка на объяснение | `Link` с `rel="deprecation"` на страницу миграции; при наличии преемника — `Link` с `rel="successor-version"` |
| Документирование | строка в UPGRADING с преемником и датой; без неё депрекация не объявлена |
| Что НЕ является депрекацией | молчаливое прекращение поддержки, ответ `410` без предшествующих заголовков, удаление в MINOR |

`RAG:✅ 2026-07-27 — RFC 9745 «The Deprecation HTTP Response Header Field»
https://www.rfc-editor.org/info/rfc9745/ ; RFC 8594 «The Sunset HTTP Header Field»
https://datatracker.ietf.org/doc/html/rfc8594`

Состояние на `45e14d5`: вхождений `deprecat*` в `routes/**` и `Http/**` обоих пакетов — `0`,
то есть механизма нет вовсе; он вводится этим контрактом и реализуется отдельным планом работ
по коду. Классификацию «снятие эндпоинта = MAJOR» и «добавление эндпоинта = MINOR» выносит
**P2.7**.

---

## 3. Конверт ответа и форма курсора

### 3.1. Факт: конвертов сегодня три

Сорок шесть эндпоинтов отвечают в трёх несовместимых формах. Разбор core (`28` роутов) на
`45e14d5`:

| Форма | Сколько | Кто |
|---|---|---|
| `204 No Content` без тела | `8` | RTE-01, 06, 10, 14, 19, 22, 26, 27 |
| `{data: …}` — ресурс либо коллекция | `17` | все `JsonResource`-эндпоинты, включая `4` курсорных (`{data, links, meta}`) |
| «голый» объект без обёртки | `3` | RTE-24, RTE-25, RTE-28 (`new JsonResponse([...])` вручную) |

В forum к этому добавляется четвёртая форма — собственный ключ `{vote}` (`RTE-F-08`) — и
пятая ситуация: один эндпоинт с двумя формами (`RTE-F-05`). Итого клиент обязан знать форму
ответа для каждого эндпоинта отдельно, что и произошло: `clients/forum/src` распаковывает
`{data}` и `{vote}` явно, а `clients/client/src` не распаковывает вовсе (раздел 8).

### 3.2. `REST-RULE-1`. Единый конверт успешного ответа

**Решение: `{data, meta}` на ВСЕХ ответах с телом; `204` — только там, где тела нет по
существу.**

```
{
  "data": <ресурс либо массив ресурсов>,
  "meta": { … }        // присутствует всегда; для непагинируемого ответа — {}
}
```

- `data` — единственный контейнер полезной нагрузки; ключ не переименовывается и не
  исчезает ни на одном эндпоинте.
- `meta` — служебный блок: курсор (`REST-RULE-3`), лимиты, будущие аддитивные поля.
  Присутствует ВСЕГДА, чтобы клиент не ветвился на его наличии.
- Блок `links` Laravel-пагинатора из контракта **снимается**: он несёт абсолютные URL,
  собранные из `path` запроса, то есть протаскивает монтажную точку консьюмера в тело ответа
  и противоречит `REST-RULE-8`. Единственный переносимый признак продолжения — курсор.
- **Альтернатива «оставить конверт как есть» отвергнута** и это отдельный вердикт, а не
  умолчание: цена «как есть» — клиент, который обязан помнить форму каждого из 46 ответов, и
  два SDK одного проекта, разошедшихся ровно на этом (раздел 8). Обоснование «уже
  реализовано» запрещено D2, а стоимость приведения до первого тега равна нулю.

**Что меняется у трёх «голых» эндпоинтов** (`RTE-24`, `RTE-25`, `RTE-28`): тело
заворачивается в `data`. Что меняется у `RTE-F-08`: ключ `vote` заменяется на `data`.

### 3.3. `REST-RULE-2`. `204` — закрытый список

`204 No Content` допустим ТОЛЬКО там, где у операции нет наблюдаемого результата, кроме
факта успеха: `RTE-06`, `RTE-10`, `RTE-19`, `RTE-22`, `RTE-26`, `RTE-27`, `RTE-01`,
`RTE-F-18`. `RTE-14` из списка выходит (раздел 1: удаление отдаёт tombstone). Новый эндпоинт
не вправе выбрать `204` «потому что нечего вернуть» — он обязан объяснить, почему у операции
нет наблюдаемого результата.

### 3.4. `REST-RULE-3`. Форма курсора и правило конца выборки

```
"meta": { "cursor": "<непрозрачная строка>" | null, "prev_cursor": "<строка>" | null, "per_page": 50 }
```

1. **Курсор непрозрачен.** Клиент не разбирает его, не конструирует и не сравнивает — он
   только возвращает полученное значение параметром `?cursor=`.
2. **Конец выборки определяется ТОЛЬКО пустым курсором.** `meta.cursor === null` — и никак
   иначе. Дословно у Slack: «Avoid the temptation to check the size of results against the
   limit to conclude the results have been completely returned»; признак конца — «An empty,
   null, or non-existent `next_cursor` in the response indicates no further results».
   `RAG:✅ 2026-07-26 — findings/P0-P3-rag-sweep-2026-07-26.md F8;
   https://docs.slack.dev/apis/web-api/pagination`
3. **Запрет обратного признака — часть контракта, а не совет клиенту.** Любое место
   контракта либо документации, где клиенту предлагается посчитать элементы, чтобы понять,
   есть ли следующая страница, — дефект контракта. Причина конкретна: страница вправе вернуть
   МЕНЬШЕ `limit` при фильтрации (скрытые модерацией сообщения, невидимые каналы), и SDK,
   остановившийся по счёту, теряет хвост ленты молча.
4. **Ключ курсора обязан быть проверяемо пригодным.** Требование (форма, не колонка): ключ
   сортировки `NOT NULL`, монотонный и уникальный в пределах выборки либо дополненный
   тайбрейкером-идентификатором; ключ принадлежит пагинируемой таблице; выражения в
   `order by` — только алиасированные. Это не пожелание, а ограничения `cursorPaginate`,
   которыми пользуются все четыре core-ленты.
   `RAG:✅ 2026-07-26 — findings/ref-laravel-pkg-and-highload.md B1;
   https://laravel.com/docs/12.x/pagination#cursor-pagination`
   **Нарушение зафиксировано в коде:** лента каналов сортируется
   `orderByDesc('last_message_at')` при `last_message_at` объявленном `nullable()`
   (`packages/core/src/Schema/PanelTablesBuilder.php:218`), то есть канал без сообщений
   попадает в ключ курсора значением `NULL`, которого `cursorPaginate` не поддерживает.
   Инвариант `S1` (`root/contracts/scale-contract.md`) уже требует обратного —
   расхождения контракта с контрактом нет, есть расхождение КОДА с обоими. Адресат колонки —
   **P4.2**, адресат правки — **P7**.
5. **Реплей после обрыва.** Клиент, потерявший realtime-соединение, добирает пропущенное тем
   же курсором, начиная с ПОСЛЕДНЕГО подтверждённого элемента включительно (ε-перекрытие в
   один элемент), и дедуплицирует по идентификатору. Контракт обязуется: повтор уже виденного
   элемента при реплее — нормальное поведение, а не ошибка; пропуск — ошибка. Основание —
   разбор block/buzz: клиент не полагается только на живые события, а сшивает их с историей
   через курсор. `RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §11 п. 21`
6. **`limit` зажат с ОБЕИХ сторон.** Сегодня `min((int) $limit, Config::paginationMax())` без
   нижней границы: `?limit=0` даёт пустую страницу с непустым курсором, `?limit=-5` —
   поведение, определяемое драйвером БД. Контракт: `limit` целое в
   `[1, chatom.pagination.max_limit]`, значение вне диапазона — `422 validation_failed`, а не
   молчаливое приведение. Числа — `CFG-08.1`/`CFG-08.2` (`50` и `100`, `frozen`).

---

## 4. Реестр машинно-читаемых кодов ошибок

### 4.1. `REST-RULE-4`. Код объявляется, а не выводится из имени класса

Сегодня код собирается из имени PHP-класса: `class_basename` минус суффикс `Exception`,
затем snake_case (`ChatomServiceProvider::errorCode()`). Это означает, что **переименование
PHP-класса молча меняет публичный код ошибки** — ломающее изменение wire-контракта, которое
не видно ни в одном тесте сигнатур и которое P3.2 (namespace-канон) способен совершить
случайно. Правило: каждое исключение публичной поверхности объявляет свой код ЯВНО
(константа/метод, возвращающий замороженный литерал), вывод из имени класса снимается
полностью — не как fallback, а совсем; неизвестному исключению соответствует ровно один
код `internal_error`. Паритет «класс ↔ код» проверяется снимком **P2.8**.

### 4.2. `REST-RULE-5`. Конверт ошибки — один на все случаи

```
{ "error": "<машинный код>", "message": "<человеческий текст>", "reason": "<уточнение>"?, "errors": {…}? }
```

- `error` — обязателен ВСЕГДА, в том числе на ошибке валидации. Сегодня `422` от
  `FormRequest` приходит в форме `{message, errors}` БЕЗ ключа `error` — вторая форма тела
  ошибки, из-за которой SDK держит две ветки разбора (`isDomainErrorBody` и
  `isValidationBody`) и подставляет несуществующий на сервере код `validation_failed`
  самостоятельно. Добавление `error` аддитивно и закрывает расхождение.
- `reason` — необязательное машинное уточнение внутри кода; сегодня существует ровно у
  `message_rejected` (`too_many_links`, `attachment_type_not_allowed`, `muted`, …). Набор
  значений `reason` — открытый по построению (его расширяет пайп, в том числе из
  feature-пакета), поэтому клиент обязан иметь ветку «неизвестный reason» и НЕ вправе строить
  на нём исчерпывающий разбор.
- `errors` — только у `validation_failed`, форма Laravel (поле → массив сообщений).
- Текст `message` предназначен человеку и **не является контрактом**: его правка не ломающая.
  Клиент, ветвящийся на `message`, ветвится на неконтрактном значении.

### 4.3. Реестр

Формат несёт предписанные ТЗ поля (`Код`, `HTTP`, `Когда`, `Источник (исключение)`,
`Стабилен`) плюс устойчивый идентификатор строки `ERR-*` — как во всех остальных реестрах
плана (`RTE-*`, `CFG-*`, `EVT-*`) и как того требует машинная проверка item'а.
Колонка **HTTP** — ЦЕЛЕВОЙ статус; отличие от фактического названо в колонке «Когда».

| ID | Код на проводе | HTTP | Когда | Источник (исключение) | Стабилен |
|---|---|---|---|---|---|
| ERR-01 | `unauthenticated` | 401 | актор не резолвится на защищённом роуте | нет — `ResolveChatomUser` middleware | да |
| ERR-02 | `channel_not_found` | 404 | канал не найден в панели запроса | `Channels\ChannelNotFoundException` | да |
| ERR-03 | `message_not_found` | 404 | сообщение не найдено в панели запроса | `Messages\MessageNotFoundException` | да |
| ERR-04 | `extension_instance_not_found` | 404 | экземпляр расширения не найден у сообщения | `Extensions\ExtensionInstanceNotFoundException` | да |
| ERR-05 | `not_a_member` | 403 | актор не участник канала либо не вправе его видеть | `NotAMemberException` | да |
| ERR-06 | `action_not_allowed` | 403 | грант на действие отсутствует у роли актора | `ActionNotAllowedException` | да |
| ERR-07 | `reaction_not_allowed` | 403 | реакция запрещена правилом канала либо типа | `Reactions\ReactionNotAllowedException` | да |
| ERR-08 | `rate_limit_exceeded` | 429 | превышен лимит; ответ несёт `Retry-After` | `RateLimitExceededException` | да |
| ERR-09 | `attachment_too_large` | 413 | заявленный размер вложения выше потолка панели | `Attachments\AttachmentTooLargeException` | да |
| ERR-10 | `message_rejected` | 422 | пайп отверг отправку; уточнение — в `reason` | `Messages\MessageRejectedException` | да |
| ERR-11 | `attachments_disabled` | 422 | вложения выключены флагом панели | `Attachments\AttachmentsDisabledException` | да |
| ERR-12 | `invalid_channel_type` | 422 | тип канала отсутствует в реестре типов | `ChannelTypes\InvalidChannelTypeException` | да |
| ERR-13 | `extension_not_interactive` | 422 | действие адресовано неинтерактивному расширению | `Extensions\ExtensionNotInteractiveException` | да |
| ERR-14 | `direct_channels_unsupported` | 422 | прямой канал не поддержан текущей формой ключа | `Channels\DirectChannelsUnsupportedException` | да |
| ERR-15 | `unknown_extension` | 422 | содержимое ссылается на незарегистрированный тип расширения; сегодня `400` по умолчанию | `Extensions\UnknownExtensionException` | да |
| ERR-16 | `unknown_panel` | 422 | параметр `panel` запроса не объявлен в реестре панелей; сегодня `400` по умолчанию | `Panels\UnknownPanelException` | да |
| ERR-17 | `duplicate_extension` | 409 | повтор `instanceId` расширения в одном сообщении; сегодня `400` по умолчанию | `Extensions\DuplicateExtensionException` | да |
| ERR-18 | `storage_driver_unavailable` | 503 | драйвер хранения недоступен; сегодня `400` по умолчанию, то есть клиентская ошибка на серверном сбое | `Drivers\StorageDriverUnavailableException` | да |
| ERR-19 | `invalid_extension_definition` | 500 | определение расширения в конфигурации некорректно — ошибка установки, не запроса; сегодня `400` | `Extensions\InvalidExtensionDefinitionException` | да |
| ERR-20 | `validation_failed` | 422 | `FormRequest` не пропустил тело либо параметры; тело дополняется ключом `error` | нет — `Illuminate\Validation\ValidationException` | да |
| ERR-21 | `feature_unavailable` | 501 | эндпоинт вынесенного модуля при неустановленном пакете (`REST-RULE-9`) | новый — заглушка ядра | да |
| ERR-22 | `internal_error` | 500 | необъявленное исключение публичной поверхности | `ChatomException` (базовый) | да |

**Покрытие исключений ядра.** Файлов исключений — `19`, из них базовый `ChatomException` —
`1`, конкретных — `18`. Все `18` присутствуют в реестре (`ERR-02`…`ERR-19`); базовый —
`ERR-22`. Строки `ERR-01`, `ERR-20`, `ERR-21` описывают коды, у которых исключения нет по
построению (middleware, валидация фреймворка, заглушка).

**Пять исправленных статусов — не косметика.** Сегодня `match` покрывает `13` из `18`
конкретных исключений, остальные пять падают в `default => 400`. Из них два (`ERR-18`,
`ERR-19`) — не ошибки клиента вовсе: недоступное хранилище и битая конфигурация расширения
приходят к клиенту как «плохой запрос», из-за чего разумный клиент их не ретраит и не
эскалирует. Заморозить это значит заморозить неверную классификацию: смена `400 → 503` после
релиза меняет наблюдаемое поведение и по классификации **P2.7** ломающая.

**`ERR-08` несёт заголовок.** `Retry-After` обязателен на каждом `429` — сегодня он и
ставится (`RateLimitExceededException::retryAfter()`), правило лишь делает его контрактом,
а не деталью реализации.

---

## 5. Представление данных на проводе

**`REST-RULE-6`. Идентификаторы.** Правило в одну фразу: ID на проводе — всегда строка.
Любой идентификатор сущности chatom и актора сериализуется строкой независимо от выбранной
`IdStrategy` — включая стратегию auto-increment bigint. Причина
внешняя и проверенная: максимальное безопасное целое в JavaScript — 2⁵³−1, и числовой
идентификатор в JSON переполняется у первого же потребителя на JS. Дословно у Discord:
«Snowflake IDs are up to 64 bits in size, they are always returned as strings in the HTTP API
to prevent integer overflows in some languages».
`RAG:✅ 2026-07-26 — findings/P0-P3-rag-sweep-2026-07-26.md F9;
https://docs.discord.com/developers/reference`
Это ровно та ось, где `REV-04` допускает `string либо int` в PHP-сигнатуре: на проводе
компромисса нет.
**Нарушение в коде названо поимённо.** `MessageResource` приводит к строке `id`,
`channel_id`, `sender_id`, но отдаёт СЫРЫМИ `reply_to_id` и `parent_id`; `MemberResource`
отдаёт сырым `last_read_message_id`. Под bigint-стратегией одно и то же сообщение приезжает
клиенту строкой в поле `id` и числом в поле `reply_to_id` — то есть сравнение
`message.id === other.reply_to_id` ложно при равных значениях. Адресат правки — **P7**,
адресат теста — **P5.1**.

**`REST-RULE-7`. Время.** ISO-8601 со ЯВНЫМ смещением (`toIso8601String()`), сериализация в
UTC. Отсутствие значения — `null`, не пустая строка и не `0`. Формат — часть контракта:
переход на unix-таймстемпы либо на строку без смещения ломающий.

**Enum'ы на проводе.** Значение — backed-строка PHP-enum'а; набор ЗАКРЫТ, и добавление
значения ломающее для потребителя с исчерпывающим разбором (`match` в PHP,
exhaustive `switch` в TS) — классифицирует **P2.7**, здесь фиксируется двусторонность.
Вердикты по трём enum'ам, адресованным сюда `root/contracts/public-surface.md` §5:

| Enum | Кейс | Присвоений в `packages/*/src` | Вердикт | Обоснование |
|---|---|---|---|---|
| `MessageType` | `regular` | `3` | keep | единственный присваиваемый тип |
| `MessageType` | `system` | `0` | defer | системные сообщения о вступлении и выходе — объявленное намерение без генератора; срок — до `1.0.0`, адресат — **P7.2**, гейт — **P8.3** |
| `MessageType` | `ephemeral` | `0` | defer | эфемерный тип нужен как дискриминатор, чтобы эфемерное не смешалось с обычным в одной таблице; срок — до `1.0.0`, адресат — **P7.2**, гейт — **P8.3** |
| `MessageType` | `error` | `0` | drop | точки присвоения нет, потребителя нет, семантика не определена ничем |
| `MessageType` | `deleted` | `0` | drop | конфликтует с tombstone: смена ТИПА на `deleted` стирает исходный тип сообщения, тогда как каркас обязан сохраниться; удаление выражается отдельным полем, форма — **P4.1** |
| `MessageStatus` | `sent` | `4` | keep | единственное присваиваемое состояние отправленного |
| `MessageStatus` | `hidden` | `6` | keep | ось видимости, присваивается модерацией |
| `MessageStatus` | `pending` | `0` | defer | премодерация объявлена отложенной прямо в коде маршрутов forum; срок — до `1.0.0`, адресат — **P7.2**, гейт — **P8.3** |
| `MessageStatus` | `sending` | `0` | drop | состояние КЛИЕНТА, серверу не принадлежит: оптимистичная отправка живёт в SDK и на провод не выходит |
| `MessageStatus` | `delivered` | `0` | drop | `TERM-04`: доставка получателю не наблюдается ядром; `message.delivered` в v1 не вводится (P2.3) |
| `MessageStatus` | `read` | `0` | drop | `TERM-04`: прочтение — свойство ПАРЫ «участник × канал», а не сообщения; источник истины — курсор `last_read_message_id` (`S5`) |
| `DeleteScope` | `self`, `everyone` | оба присваиваются входом `RTE-14` | keep | набор верен; ломающим было бы не значение, а сегодняшняя НЕнаблюдаемость `self` — закрывается `NEW-04` и строкой `RTE-14` |

Итог по `TERM-04`: enum статуса перестаёт обслуживать два понятия сразу — на проводе остаётся
ось ВИДИМОСТИ (`sent`, `hidden`, отложенно `pending`), а «доставлено/прочитано» выражается
курсором read-state. Снятие трёх кейсов до первого тега бесплатно; после — ломающее.

---

## 6. Лимиты, защита и пара «интервал клиента ↔ TTL сервера»

### 6.1. Факт на `45e14d5`

Единственный лимит в монорепо — slow-mode отправки: `EnforceRateLimit` берёт
`slow_mode` панели либо `slowModeSeconds` типа канала и бьёт по ключу
`chatom:slowmode:{панель}:{канал}:{актор}` с `maxAttempts: 1`. Вхождений `X-RateLimit` в
`packages/**` и `clients/**` — `0`. Лимита на ЧТЕНИЕ нет ни на одном из 46 эндпоинтов;
лимита на загрузку вложений нет; лимита на heartbeat нет.

### 6.2. `REST-RULE-13`. Обязательные лимиты

| Ось | Обязательство контракта | Число |
|---|---|---|
| Размер страницы | `limit` в `[1, max_limit]`, вне диапазона — `422` | `CFG-08.2` (`100`) |
| Частота отправки | slow-mode на пару «канал × актор», превышение — `429` + `Retry-After` | тип канала либо панель |
| Размер тела запроса | потолок на длину содержимого сообщения; превышение — `422` | `messages.max_length` панели |
| Размер вложения | потолок на тип и общий; превышение — `413` | `attachments.max_size` (`CFG-14.3`) |
| Профиль актора | лимиты ключуются меткой `origin` (`human` либо `machine`, `WIRE-06`) | ось `chatom.rate_limits` (P2.4) |

**Расхождение, которое контракт обязан развести.** `chatom.attachments.max_size` читается
panel-aware в пайпе и ГЛОБАЛЬНО на HTTP-границе (`UploadAttachmentRequest`), поэтому панельный
потолок на самой загрузке не применяется — `CFG-RULE-6` назвал это дефектом и адресовал форму
разведения сюда. **Форма:** HTTP-граница обязана читать потолок ТЕМ ЖЕ panel-aware путём, что
пайп; панель на границе уже известна (параметр `panel` разобран до валидации). Ось остаётся
одна, читателей — два, значение — одно. Адресат правки — **P7**, тест — **P5.1**.

**`REST-RULE-14`. Fail-closed при недоступности хранилища лимитов.** Если счётчик лимита
недоступен (кэш-store не отвечает), запрос ОТКЛОНЯЕТСЯ кодом `ERR-08` со статусом `429` и
`Retry-After`, а не пропускается. Вариант «пропускать» легален только с записанной ценой; цена
названа и вариант отвергнут: недоступный кэш — ровно тот момент, когда открытая дверь
дороже всего (спам-волна приходит одновременно с деградацией). Сегодня поведение не определено
вовсе — исключение store'а поднимется в вызывающего и даст `500`, то есть отказ БЕЗ
`Retry-After` и без машинного кода. `RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §11 п. 16`

### 6.3. Вердикт: отдаём ли мы остаток бюджета заголовками

**Варианты.**
(а) Только `429` + `Retry-After` постфактум — клиент узнаёт о лимите, упершись в него.
(б) Полное семейство Discord: `X-RateLimit-Limit`, `-Remaining`, `-Reset`, `-Reset-After`,
`-Bucket` на каждом ответе плюс `X-RateLimit-Scope` на `429`.
(в) Минимальный бюджет: `X-RateLimit-Remaining` и `X-RateLimit-Reset` только на эндпоинтах,
у которых лимит ОБЪЯВЛЕН, плюс `Retry-After` на `429`.

**Выбор: (в).**

**Обоснование.** Для SDK разница между (а) и остальными — это разница между «притормозить
заранее» и «упереться и ждать»: клиент чата отправляет сообщения в темпе печати, и знание
остатка позволяет ему отключить кнопку, а не показать ошибку после нажатия. Значит вопрос
принадлежит wire-контракту, а не реализации, и молчание здесь — не нейтральный выбор.
Полное семейство (б) отвергнуто: `-Bucket` и `-Scope` описывают ВНУТРЕННЮЮ модель бакетов
Discord (глобальные, маршрутные и общие лимиты с идентификатором бакета в ответе), а chatom
имеет один лимит одного вида — заморозить пять заголовков значит заморозить обещание модели
бакетов, которой нет. Заголовки (в) — подмножество (б), поэтому переход к полной схеме
позже аддитивен, а обратный переход был бы ломающим: набор выбран расширяемым в одну сторону.
Вариант (а) отвергнут как решение по умолчанию: он экономит два заголовка и перекладывает
на клиента цикл «попробовать — получить 429 — подождать» на КАЖДОМ сообщении в slow-mode
канале.
`RAG:✅ 2026-07-26 — findings/P0-P3-rag-sweep-2026-07-26.md F9b;
https://docs.discord.com/developers/topics/rate-limits`

**Цена альтернативы.** Отказавшись сейчас от бюджета в заголовках, мы получаем SDK, который
не может отличить «лимит близко» от «лимита нет», и добавление заголовков позже безопасно
только потому, что заголовок аддитивен; обратная ошибка — объявить пять заголовков Discord и
не суметь их наполнить — потребовала бы MAJOR. Честная сторона выбора (в): `X-RateLimit-*`
не является стандартом IETF, это де-факто конвенция; заголовок с тем же именем у другого
сервиса может нести другую семантику, поэтому его значения документируются на нашей стороне
явно, а `Retry-After` (стандартный) остаётся ЕДИНСТВЕННЫМ обязательным признаком отказа.

**Burst документируется честно.** Реализация лимита — окно с decay (`RateLimiter::hit` с
`decaySeconds`), а не token bucket, поэтому всплеск на границе окна возможен: два сообщения
подряд на стыке двух окон проходят при `slow_mode`, запрещающем два сообщения подряд.
Контракт объявляет это ЯВНО, а не обещает недостижимую строгость; клиент не вправе строить
на границе окна, сервер не вправе называть окно точным лимитом.

### 6.4. `REST-RULE-15`. Пара «интервал клиента ↔ TTL сервера» — часть контракта

Долг, оставленный P2.4: конфигурация фиксирует ПРАВИЛО «TTL = 3 × интервал heartbeat»
(`CFG-NEW-1`), но сам интервал — свойство клиента, и в контракте его до сих пор не было. На
`45e14d5` упоминаний heartbeat в `clients/**` — `7`, и все они описывают ВЫЗОВ либо
перекладывают таймер на консьюмера; объявленного интервала нет ни одного. Разъезд SDK и
сервера здесь наблюдается как мигание статуса, а не как ошибка.

| Ось | Обязательство клиента | Обязательство сервера |
|---|---|---|
| Присутствие | `POST presence/heartbeat` не реже одного раза в `30` секунд, не чаще одного раза в `10` секунд | TTL ключа присутствия — `3 ×` объявленного интервала клиента (`CFG-07.1`) |
| Набор текста | `POST typing/start` не чаще одного раза в `3` секунды, повтор — продление, а не новое событие; `typing/stop` при отправке либо очистке поля | TTL метки набора — `3 ×` интервала клиента (`CFG-07.2`) |
| Backstop | полный опрос присутствия канала не чаще одного раза в `60` секунд поверх живых событий | `GET channels/{channel}/online` отвечает пакетно, без перечисления keyspace (`CON-20`) |

Backstop-опрос обязателен не как оптимизация, а как единственный способ увидеть крешнувшегося
клиента: живых событий об исчезновении он не пришлёт, а TTL истечёт молча.
`RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §9 факты 4, 7, 8 и «Вердикт для chatom»`

---

## 7. Медиа: proxy против presigned и «storage is not authoritative»

### 7.1. Факт

`StorageDriver::store()` возвращает значение, названное в контракте `url`; `AttachmentResource`
отдаёт его полем `url` и НЕ отдаёт идентификатора вложения вовсе; тело отправки принимает
`attachments[]` из клиентских `type`, `url`, `size_bytes`. Иными словами, право на файл
сегодня выводится из ЗНАНИЯ url, а его метаданные — из слов клиента. Вхождений `temporaryUrl`
в `packages/**` — `8`, то есть механизм временных ссылок объявлен, но ссылка, попавшая в
сообщение, временной не является.

### 7.2. Варианты

(а) **Proxy.** Файл всегда отдаётся через эндпоинт пакета, который проверяет право по БД и
стримит содержимое из хранилища.
(б) **Presigned.** Клиент получает временную подписанную ссылку прямо в объектное хранилище;
проверка права происходит один раз, при выдаче ссылки.
(в) **Гибрид:** право и метаданные — всегда из БД; способ ДОСТАВКИ байтов — сменная деталь
драйвера, по умолчанию proxy, presigned — опция для хранилищ, которые это умеют.

### 7.3. Выбор: (в)

**Обоснование.** Развилка «proxy против presigned» ложно выглядит как одна развилка, а на
деле их две, и решать их надо порознь. Первая — **что является источником права**: здесь
ответа два только формально, потому что вариант «право = знание url» означает, что ссылка,
однажды утёкшая в лог, пересланная в другой канал или сохранённая в кэше браузера, навсегда
даёт доступ к файлу — а отозвать её нельзя, не сломав старые сообщения. Вторая — **как
доставляются байты**: и вот это как раз деталь хранилища, а не контракта: локальный диск
presigned не умеет, S3 умеет и делает это дешевле проксирования.
Гибрид фиксирует первую (жёстко) и оставляет вторую драйверу (сменно), что совпадает и с
устройством оси `chatom.drivers.storage`, и с целевой сигнатурой `CON-12`
(`store()` возвращает ЛОКАТОР, `temporaryUrl(locator, ttl)` — отдельная операция).
Отвергнутый чистый proxy (а) обязал бы каждую установку гнать медиатрафик через PHP-процесс,
включая те, у кого перед хранилищем стоит CDN. Отвергнутый чистый presigned (б) непредставим
на локальном диске, то есть сломал бы профиль `L0` «только БД и файловая система».

### 7.4. Что это означает для wire-контракта

**`REST-RULE-16`. Storage is not authoritative.** Право на файл выводится ИЗ БД (строка
вложения, её канал, членство актора), а не из знания URL. Проверяемое следствие: URL,
попавший к постороннему, не даёт доступа; отзыв доступа не требует перемещения файла.
`RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §11 п. 11`

**`REST-RULE-17`. Ссылка на медиа в теле отправки — идентификатор, а не URL.**
`RTE-16` возвращает `attachment_id` (непрозрачная строка); `attachments[]` в `RTE-12`
принимает ТОЛЬКО `attachment_id`. Клиентские `url`, `type` и `size_bytes` из входа
снимаются: сервер уже знает их из своей же строки. Это закрывает три дыры одним движением —
подделку размера (заявить `size_bytes: 0` для файла в сто мегабайт), подделку типа (объявить
исполняемый файл картинкой) и присвоение чужого вложения (сослаться на `url` файла из
другого канала).

**`REST-RULE-18`. Тип и размер выводятся сервером, а не принимаются.** Размер берётся из
фактически записанного объекта, тип — из содержимого (магические байты), а не из заголовка
`Content-Type` и не из расширения имени. Дедупликация по sha256 содержимого — допустимая
оптимизация, но не обязательство контракта: она меняет физическое хранение, а не поверхность.
Форма колонок — **P4.1**. `RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §11 п. 10`

**`REST-RULE-19`. Форма выдачи байтов — свойство драйвера, объявленное в ответе.** Ресурс
вложения несёт поле `url`, значение которого драйвер вправе делать как постоянным
proxy-адресом, так и presigned-ссылкой с TTL. Клиент обязан относиться к `url` как к
СКОРОПОРТЯЩЕМУСЯ значению: не кэшировать его дольше ответа, не пересылать, при `403`
перезапрашивать ресурс. Именно поэтому `attachment_id`, а не `url`, является ссылкой в
контракте (`REST-RULE-17`).

**D-запись** по этой развилке — `D85` в `plan.md` §5.

---

## 8. Сверка с фактическим потреблением `clients/*`

Раздел обязателен, а не иллюстративен: заморозка wire-контракта без живого консьюмера —
риск `R5` пре-мортема, и mitigation назначен ИМЕННО сюда. Трек `clients/*` по D1 вне скоупа
и НЕ правится: каждое расхождение фиксируется строкой с адресатом.

### 8.1. Команда и её вывод

```
grep -rhoE '`(GET|POST|PATCH|PUT|DELETE) [a-zA-Z0-9/{}_.-]+`' clients/client/src clients/forum/src | sort -u | wc -l
```

→ `47` уникальных литералов на `45e14d5` при `46` роутах.

### 8.2. Сопоставление литералов с таблицей роутов

Все `46` строк таблицы раздела 1 имеют литерал в SDK; литералов без строки таблицы — `0`.
Расхождение счёта `47` против `46` объясняется ровно одной строкой:

| Литерал SDK | Строка таблицы | Расхождение |
|---|---|---|
| `POST channels/{channelId}/messages` | RTE-12 | тот же роут задокументирован ВТОРОЙ формой имени параметра (`{channelId}` против `{id}` в остальных `12` литералах того же семейства) |

Само по себе имя параметра пути на провод не выходит, но расхождение показывает, что реестр
эндпоинтов в SDK ведётся вручную и уже разъехался внутри себя. Адресат — трек `clients/*`.

**Нулевого расхождения здесь быть не могло по построению** — и это ровно то, что делает
раздел проверкой, а не декларацией: ниже перечислены ещё восемь расхождений, ни одно из
которых счётом литералов не ловится.

### 8.3. Расхождения по СОДЕРЖАНИЮ ответа

| # | Расхождение | Доказательство на `45e14d5` | Кто прав | Адресат |
|---|---|---|---|---|
| 1 | **Конверт одиночного ресурса.** Сервер оборачивает ресурс в `{data}`; core-SDK типизирует ответ как ГОЛЫЙ ресурс (`Promise<Channel>`, `Promise<Message>`) и возвращает распарсенное тело как есть | тест ядра `HttpAccessLayerTest` требует `assertJsonPath('data.type', 'messaging')` на `POST channels`; тест SDK `client.test.ts` подсовывает `{ id, type, name }` БЕЗ обёртки и ждёт `expect(channel).toEqual(created)` | сервер (после `REST-RULE-1` — оба конверта совпадают) | трек `clients/*` |
| 2 | **Два SDK одного проекта ведут себя по-разному.** `clients/forum/src` распаковывает `{data}` и `{vote}` явно (`return result.data`), `clients/client/src` не распаковывает нигде | `grep -n 'return result.data' clients/forum/src/client.ts` даёт совпадения; в `clients/client/src/client.ts` таких нет | оба следствия ОДНОГО дефекта — необъявленного конверта | закрывается `REST-RULE-1` |
| 3 | **`PUT` вне объединения методов транспорта.** SDK делает `"PUT" as HttpMethod` с комментарием «Core's HttpMethod union predates PUT» | `clients/forum/src/client.ts:411` | контракт: роут-синоним снимается (`RTE-F-17` `drop`) | закрывается разделом 1 |
| 4 | **Набор кодов ошибок разошёлся.** SDK объявляет `12` кодов, сервер испускает `18` кодов конкретных исключений плюс `unauthenticated` | `awk '/export type ChatomErrorCode/,/;/' clients/client/src/types.ts \| grep -cE '^\s*\|\s*"'` → `12`; `find packages/core/src/Exceptions -name '*.php' ! -name 'ChatomException.php' \| wc -l` → `18` | сервер; реестр `ERR-*` становится SSOT | трек `clients/*`, снимок — **P2.8** |
| 5 | **`validation_failed` — код, которого сервер не испускает.** SDK синтезирует его сам, распознав тело `{message, errors}` | `clients/client/src/http.ts`, ветка `isValidationBody` | SDK «прав» вынужденно — сервер обязан начать испускать код (`ERR-20`) | правка кода — **P7** |
| 6 | **Кейсы enum'а статуса разошлись.** SDK объявляет `4` значения `MessageStatus`, PHP-enum несёт `6`; отсутствующие в SDK `pending` и `hidden` — как раз те два, что реально присваиваются модерацией | `grep -n 'case ' packages/core/src/Enums/Messages/MessageStatus.php` → `6`; тип в `clients/client/src/types.ts` — `4` | ни один: набор сокращается вердиктом раздела 5 до `sent`, `hidden`, отложенно `pending` | трек `clients/*` после `P2.7` |
| 7 | **Поле `viewer_state` есть на проводе и отсутствует в типах SDK.** `MessageResource` отдаёт его всегда (при отсутствии — `null`) | `grep -n "'viewer_state'" packages/core/src/Http/Resources/MessageResource.php` → одна строка; в `clients/client/src/types.ts` интерфейс `Message` его не объявляет | сервер | трек `clients/*` |
| 8 | **Поля `title` и `locked_at` канала есть на проводе и отсутствуют в типах SDK.** | `ChannelResource::toArray()` содержит оба ключа; интерфейс `Channel` в `types.ts` — ни одного | сервер; оба поля обязаны получить вердикт по D17 при ревизии колонок | **P4.1** (колонки), трек `clients/*` |
| 9 | **Поиск: SDK ждёт плоский массив.** `search()` типизирован `Promise<Message[]>`, сервер отдаёт `{data: […]}` без курсора | `clients/client/src/client.ts` метод `search`; `SearchController::index` возвращает `MessageResource::collection` | контракт: `RTE-15` получает курсорный конверт | трек `clients/*` |

### 8.4. Что эта сверка доказывает

Ни одно из девяти расхождений не является ошибкой SDK в смысле «плохо написан»: восемь из
девяти — прямое следствие того, что конверт, набор кодов и набор enum-значений никогда не
были объявлены контрактом, и каждый клиент вывел их из наблюдения за реализацией. Это и есть
предмет заморозки: после неё разъехаться таким способом станет невозможно, потому что
источником станет реестр, а не поведение.

Обратная сторона тоже названа честно: **все девять расхождений означают, что после приведения
кода к этому контракту SDK потребует правок** — и трек `clients/*`, по D1 вне скоупа, обязан
получить их до `1.0.0`. Гейт — **P8.3**.

---

## 9. Что не решается здесь

| Вопрос | Адресат |
|---|---|
| Колонка ключа курсора, форма tombstone, колонки вложения (sha256, тип по содержимому), стабильность slug'а темы, вердикты по колонкам `title` и `locked_at` | P4.1, P4.2 |
| Реализация контроллеров, `FormRequest`'ов и ресурсов под этот контракт; снятие вывода кода ошибки из имени класса; приведение `reply_to_id` и `parent_id` к строке; panel-aware чтение потолка вложения на HTTP-границе | P7 планирует, отдельный план работ по коду исполняет |
| Классификация по SemVer: снятие эндпоинта, снятие кейса enum'а, смена статуса ошибки, добавление заголовка, переименование кода | P2.7 |
| Включение реестров `RTE-*` и `ERR-*` в снимок и машинная проверка паритета «класс исключения ↔ код», «маршрут ↔ имя» | P2.8 |
| Числовые пороги нагрузки и профили лимитов в числах | P6 |
| Правка `clients/*` под девять расхождений раздела 8 | трек `clients/*`, гейт P8.3 |
| Реестр точек расширения и позиции пайпов, через которые feature-пакет добавляет эндпоинт | P2.6 |
| Страница REST-справочника и UPGRADING-раздел про депрекацию | P8.1, P8.4 |

---

## Числа и как они получены

Все команды выполняются из корня репозитория; дерево `packages/**` и `clients/**` совпадает
с якорем `45e14d5` (`git diff --stat 45e14d5 HEAD -- packages clients docs planning` →
пустой вывод).

| Число | Что это | Команда |
|---|---|---|
| `28` | REST-роутов ядра | `grep -cE '^\s*Route::(get\|post\|patch\|put\|delete)' packages/core/routes/api.php` |
| `18` | REST-роутов forum | `grep -cE '^\s*Route::(get\|post\|patch\|put\|delete)' packages/forum/routes/api.php` |
| `47` | уникальных литералов эндпоинтов в SDK при `46` роутах | `grep -rhoE '\`(GET\|POST\|PATCH\|PUT\|DELETE) [a-zA-Z0-9/{}_.-]+\`' clients/client/src clients/forum/src \| sort -u \| wc -l` |
| `19` | файлов исключений ядра (`18` конкретных + базовый) | `find packages/core/src/Exceptions -name '*.php' \| wc -l` |
| `13` | конкретных исключений, покрытых сегодняшним status-map | `awk '/match \(true\)/,/default =>/' packages/core/src/ChatomServiceProvider.php \| grep -c 'instanceof'` |
| `12` | кодов ошибок, объявленных в SDK | `awk '/export type ChatomErrorCode/,/;/' clients/client/src/types.ts \| grep -cE '^\s*\|\s*"'` |
| `8` | core-эндпоинтов, отвечающих `204` | `grep -c 'noContent()' packages/core/src/Http/Controllers/*.php \| awk -F: '{s+=$2} END {print s}'` |
| `3` | core-эндпоинтов с «голым» телом без обёртки | `grep -c 'new JsonResponse(\[' packages/core/src/Http/Controllers/*.php \| awk -F: '{s+=$2} END {print s}'` |
| `4` | курсорных лент ядра | `grep -rn 'cursorPaginate' packages/core/src --include=*.php \| wc -l` |
| `7` | курсорных лент forum | `grep -rn 'cursorPaginate' packages/forum/src --include=*.php \| wc -l` |
| `0` | вхождений `X-RateLimit` в пакетах и клиентах | `grep -rn 'X-RateLimit' packages clients --include=*.php --include=*.ts \| grep -v node_modules \| grep -v dist \| wc -l` |
| `0` | вхождений `deprecat*` в маршрутах и HTTP-слое обоих пакетов | `grep -rniE 'deprecat' packages/core/routes packages/forum/routes packages/core/src/Http packages/forum/src/Http \| wc -l` |
| `0` | объявлений `id` в ресурсе вложения | `grep -c "'id'" packages/core/src/Http/Resources/AttachmentResource.php` |
| `8` | вхождений `temporaryUrl` в пакетах | `grep -rn 'temporaryUrl' packages --include=*.php \| wc -l` |
| `6` | кейсов `MessageStatus`, из них присваиваются `2` | `grep -c 'case ' packages/core/src/Enums/Messages/MessageStatus.php`; присвоения — `grep -rn 'MessageStatus::Sent\b' packages/*/src --include=*.php \| wc -l` → `4`, то же для `Hidden` → `6`, для `Sending`/`Delivered`/`Read`/`Pending` → `0` |
| `5` | кейсов `MessageType`, из них присваивается `1` | `grep -rn 'MessageType::Regular\b' packages/*/src --include=*.php \| wc -l` → `3`; то же для `System`/`Ephemeral`/`Error`/`Deleted` → `0` |
| `7` | упоминаний heartbeat в `clients/**` без объявленного интервала | `grep -rniE 'heartbeat' clients --include=*.ts --include=*.vue \| grep -v dist \| wc -l` |
