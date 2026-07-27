# Config-контракт chatom v2 — замораживаемое дерево ключей

> Экспортируемый контракт плана `2026.07.26-CHATOM-API-FREEZE` (§7 Contracts). Артефакт целиком
> производит item **P2.4**; он же единственный производитель, поэтому флип строки §7 в `frozen`
> принадлежит ему (D56).
>
> Все факты кода — на дереве `45e14d5`; неизменность `packages/**` и `clients/**` относительно
> якоря подтверждена пустым выводом `git diff --stat 45e14d5 HEAD -- packages clients`. Команды
> всех чисел — в разделе «Числа и как они получены».
>
> **Режим ревизии — D2 «код = черновик».** Вердикт выносится против письменного критерия
> (правило живой поверхности D17, ограничения формы раздела 3, граница D11), а не против текущего
> содержимого config-файла. Обоснования «уже реализовано», «ключ зарезервирован под будущее»,
> «тесты зелёные» запрещены прямым решением владельца.
>
> **Что этот контракт связывает.** Config — единственный класс поверхности, который консьюмер
> правит РУКАМИ в опубликованном файле, поэтому его форма ограничена самим Laravel: `mergeConfigFrom`
> «мёрджит только первый уровень массива», а closure и объект ломают `config:cache`. Ошибка формы
> здесь — не эстетика, а сломанная установка у консьюмера.
> `RAG:✅ 2026-07-26 — findings/ref-laravel-pkg-and-highload.md A2, дословно: «If your users partially
> define a multi-dimensional configuration array, the missing options will not be merged» и «You should
> not define closures in your configuration files. They cannot be serialized correctly when users
> execute the config:cache Artisan command»; https://laravel.com/docs/12.x/packages#default-package-configuration ·
> https://laravel.com/docs/12.x/packages#configuration · https://laravel.com/docs/12.x/configuration`
>
> `RAG:— (repo-grounded: packages/core/config/chatom.php — 20 корневых ключей; packages/forum/config/forum.php — 6;
> packages/voice/config/voice.php — 1; packages/core/src/Support/Config.php; packages/core/src/Panels/Panel.php;
> packages/core/src/ChatomServiceProvider.php; root/baseline-surface.md CFG-*; root/core-boundary.md §2–§3;
> root/contracts/public-surface.md разделы 1–3; root/contracts/events-wire.md WIRE-06; research/04-gap-list.md GAP-03;
> plan.md §5 D2/D11/D17/D18; на 45e14d5)`

## 1. Дерево ключей: вердикт на каждый

**Что проверялось по КАЖДОМУ из 51 лист-ключа** (одинаковая процедура, не выборочная):

1. **Точка чтения в коде** — файл и строка, где ключ РЕАЛЬНО читается; найдена командой (свип
   раздела 2), а не по памяти. Отсутствие названо дословно `нет`.
2. **Тест** — имя файла теста, который ключ читает либо задаёт; отсутствие названо дословно `нет`
   с адресатом P5.1.
3. **Уровень** — `плоский` (ключ первого уровня, `mergeConfigFrom` его домёрдживает) либо
   `вложенный (mergeConfigFrom не домёрдживает)` со следствием раздела 3.
4. **Переопределяемость per-panel** — не свойство ключа, а свойство ЧИТАТЕЛЯ (раздел 4): `да`
   только там, где чтение идёт через panel-aware путь, с указанием механизма.
5. **Адрес по границе D11** — уезжает ли ключ с модулем (`root/core-boundary.md` §2–§3); выражен
   вердиктом `move` и назван в колонке вердикта.
6. **Вердикт** из закрытого enum'а `keep` / `rename` / `move` / `redesign` / `drop` / `defer`.

**Распределение вердиктов:** `keep` — `36`, `move` — `8`, `redesign` — `5`, `defer` — `1`,
`drop` — `1`, `rename` — `0`. Итого `51`. Команда пересчёта — раздел «Числа».

**Гранулярность строк.** Строка = лист-ключ, кроме шести карт с однородным содержимым
(`table_names`, `models`, `panels`, `default_panel`, `channel_types`, `extensions`), где точка
чтения, тест и вердикт одинаковы для всех записей и строка описывает карту целиком; число
записей указано в колонке «Ключ». Это та же группировка, что в `root/baseline-surface.md`.

**Тип** записан без символа вертикальной черты (он разделяет колонки): `class-string либо null`
читается как `?class-string`.

| ID | Ключ | Тип | Дефолт | Env | Уровень | Переопределяем per-panel | Точка чтения | Тест | Вердикт |
|---|---|---|---|---|---|---|---|---|---|
| CFG-01.1 | `chatom.route.prefix` | string | `api/v1/chatom` | `CHATOM_ROUTE_PREFIX` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:208 → packages/core/routes/api.php:30 | tests/Feature/SupportConfigTest.php «reads the API route prefix» | keep — маршрутный префикс есть публичное обещание установки; форма верна |
| CFG-01.2 | `chatom.route.middleware` | array<int, string> | `['api']` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:240 → packages/core/routes/api.php:31 | tests/Feature/SupportConfigTest.php «includes the api middleware in the route stack» | keep — стек middleware задаётся консьюмером, ядро аутентификацию не владеет |
| CFG-02.1 | `chatom.user.resolver` | class-string либо null | `null` | `CHATOM_USER_RESOLVER` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:219 → packages/core/src/Http/Middleware/ResolveChatomUser.php | tests/Feature/AttachmentUploadTest.php:84 | keep — единственный шов подмены резолвера актора, живой у семи тестов |
| CFG-02.2 | `chatom.user.model` | class-string либо null | `null`, фолбэк `auth.providers.users.model` | `CHATOM_USER_MODEL` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:230 → packages/core/src/Http/UserResolution/AuthUserResolver.php:35 — единственный читатель, и это тело метода `resolveById`, получившего вердикт `drop` в P2.1 (CON-05.1, `0` вызовов) | нет | defer — точка чтения умирает вместе с CON-05.1; реестр исключений раздела 2, срок и адресат — P2.5 |
| CFG-03 | `chatom.table_names.*` (10 записей) | карта строка→строка | `chatom_channels` … `chatom_webhook_deliveries` | — | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::tables()`) | packages/core/src/Support/Config.php:20; packages/core/src/Panels/Panel.php:265 | tests/Feature/DefaultPanelModelsTest.php:117 | redesign — форма ключа не меняется, дефолт сокращается с 10 записей до 6: `attachments`, `outbox`, `webhook_endpoints`, `webhook_deliveries` уезжают с M-06 и M-09 |
| CFG-04 | `chatom.models.*` (10 записей) | карта строка→class-string | FQCN моделей ядра | — | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::models()`) | packages/core/src/Support/Config.php:30; packages/core/src/Panels/Panel.php:276 | tests/Feature/DefaultPanelModelsTest.php:480 | redesign — то же: 10 записей → 6, ровно по составу таблиц ядра (`root/core-boundary.md` §2) |
| CFG-05.1 | `chatom.ids.default` | string | `uuid7` | `CHATOM_ID_STRATEGY` | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::idStrategy()`) | packages/core/src/Support/Config.php:38; packages/core/src/Schema/IdStrategyResolver.php:20; packages/core/src/Panels/Panel.php:324 | tests/Feature/BigintKeyStrategyModelsTest.php:24 | keep — определяет форму каждой таблицы, включая панельные; ось объявлена контрактом CON-04 |
| CFG-05.2 | `chatom.ids.strategies` | карта строка→class-string | 3 записи: uuid7, ulid, bigint | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Schema/IdStrategyResolver.php:22 | tests/Unit/IdStrategyTest.php «resolves a strategy by its config key» | keep — реестр стратегий, точка расширения EXT-06; FQCN-строки, config-cache safe |
| CFG-06.1 | `chatom.drivers.broadcast` | string | `null` | `CHATOM_BROADCAST` | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::drivers()`) | packages/core/src/ChatManager.php:149; packages/core/src/Pipeline/Pipes/BroadcastMessage.php:39 | tests/Feature/PanelDriverOverrideTest.php «routes the broadcast fan-out into the spy driver named by the panel override» | keep — одна из пяти осей, остающихся в ядре объявлением вместе с Null-реализацией |
| CFG-06.2 | `chatom.drivers.storage` | string | `flysystem` | `CHATOM_STORAGE` | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::drivers()`) | packages/core/src/ChatManager.php:149; packages/core/src/Services/Attachments/AttachmentService.php:62 | tests/Feature/FlysystemStorageDriverTest.php | keep — ось остаётся в ядре; реализация flysystem уезжает в chatom-attachments |
| CFG-06.3 | `chatom.drivers.push` | string | `null` | `CHATOM_PUSH` | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::drivers()`) | packages/core/src/ChatManager.php:149; packages/core/src/Pipeline/Pipes/NotifyOfflineMembers.php:50 | tests/Feature/PanelDriverOverrideTest.php «routes the offline push fan-out into the spy driver named by the panel override» | keep — ось остаётся объявлением, `NullPushDriver` единственная реализация в монорепо |
| CFG-06.4 | `chatom.drivers.search` | string | `database` | `CHATOM_SEARCH` | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::drivers()`) | packages/core/src/ChatManager.php:149; packages/core/src/Services/Messages/SearchService.php:46 | tests/Feature/PanelDriverOverrideTest.php | keep — ось остаётся; дефолт `database` меняется на `null` только вместе с выносом M-08, что решает P3.1 |
| CFG-06.5 | `chatom.drivers.presence` | string | `cache` | `CHATOM_PRESENCE` | вложенный (mergeConfigFrom не домёрдживает) | нет — единственная из пяти осей без panel-override (правило CFG-RULE-5) | packages/core/src/ChatManager.php:149 | tests/Feature/SupportConfigTest.php «reads the configured presence driver name» | keep — ключ верен; асимметрия чтения названа правилом CFG-RULE-5, адресат правки кода P7 |
| CFG-07.1 | `chatom.presence.heartbeat_ttl` | int (секунды) | `30` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:87 ← packages/core/src/Services/Presence/PresenceService.php | tests/Feature/PresenceServiceTest.php:198 | redesign — дефолт `90` по правилу раздела 6 (TTL = 3 × интервал heartbeat); адрес по D11 — пакет chatom-presence |
| CFG-07.2 | `chatom.presence.typing_ttl` | int (секунды) | `5` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:87 ← packages/core/src/Services/Presence/TypingService.php | tests/Feature/TypingServiceTest.php:136 | redesign — то же правило от интервала клиента, дефолт `9`; адрес по D11 — пакет chatom-presence |
| CFG-08.1 | `chatom.pagination.default_limit` | int | `50` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:192 ← packages/core/src/Services/Messages/MessageService.php | tests/Feature/SupportConfigTest.php «reads the default pagination page size» | keep — единственный источник дефолта страницы; литералы `50` в сигнатурах контрактов сняты решением REV-06 P2.1 |
| CFG-08.2 | `chatom.pagination.max_limit` | int | `100` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:200 ← packages/core/src/Repositories/Channels/EloquentChannelRepository.php | tests/Feature/MessageRepositoriesTest.php:136 | keep — верхняя граница страницы есть защита от неограниченного запроса, а не настройка удобства |
| CFG-09 | `chatom.panels` | array<int, class-string> | `[]` | — | плоский | нет | packages/core/src/ChatomServiceProvider.php:77; packages/core/src/Support/Config.php:261 | tests/Feature/SupportConfigTest.php «exposes only the forum companion panel on the panels list» | keep — список FQCN провайдеров, config-cache safe по построению (D2 памяти проекта) |
| CFG-10 | `chatom.default_panel` | class-string | `DefaultChatPanel::class` | — | плоский | нет | packages/core/src/ChatomServiceProvider.php:78; packages/core/src/Support/Config.php:271 | tests/Feature/SupportConfigTest.php «returns the default-panel provider FQCN» | keep — панель по умолчанию обязана существовать, иначе резолв `default` падает на каждом запросе |
| CFG-11 | `chatom.migrations.path` | string либо null | `null` (= `database/migrations` приложения) | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Panels/PanelMigrationGenerator.php:117; packages/core/src/Console/Commands/MakeExtensionCommand.php:442 | tests/Feature/PanelMigrationGeneratorTest.php:23 | keep — каталог вывода генератора панельных миграций; развилка «загружать или публиковать миграции» решается P3.3 и этот ключ не переопределяет |
| CFG-12 | `chatom.extra_data.enabled` | bool | `true` | — | вложенный (mergeConfigFrom не домёрдживает) | да (панельный флаг `extra_data`) | packages/core/src/Schema/ChatomSchema.php:57; packages/core/src/Schema/PanelTablesBuilder.php:373 | tests/Feature/PanelTablesBuilderTest.php «adds extra_data when the panel has the extra_data feature enabled» | keep — глобальный дефолт escape-hatch jsonb; форма колонки — P4 |
| CFG-13.1 | `chatom.messages.max_length` | int (символы) | `4000` | — | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::settings()`) | packages/core/src/Pipeline/Pipes/NormalizeContent.php:30 | tests/Feature/PanelSettingsPipelineTest.php:114 | keep — потолок производного plaintext; `0` отключает, семантика записана в config-файле |
| CFG-13.2 | `chatom.messages.max_nodes` | int | `5000` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:162 ← packages/core/src/Content/DocumentValidator.php | tests/Feature/SupportConfigTest.php «reads the default content document node ceiling» | keep — DoS-граница обхода документа, снимать нельзя |
| CFG-13.3 | `chatom.messages.max_content_bytes` | int (байты) | `65536` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:172 ← packages/core/src/Content/DocumentValidator.php | tests/Feature/SupportConfigTest.php «lets the byte ceiling be overridden and 0-disabled via config» | keep — та же DoS-граница на сериализованный размер, дублируется правилом `max` на HTTP-границе |
| CFG-13.4 | `chatom.messages.max_depth` | int | `64` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:184 ← packages/core/src/Content/DocumentValidator.php | tests/Unit/DocumentValidatorRegistryTest.php:216 | keep — зеркалит потолок фронта, иначе документ проходит сервер и ломает клиент |
| CFG-14.1 | `chatom.attachments.disk` | string либо null | `null` (= диск приложения) | `CHATOM_ATTACHMENTS_DISK` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:96 ← packages/core/src/Drivers/Storage/FlysystemStorageDriver.php | tests/Feature/FlysystemStorageDriverTest.php:24 | move — уезжает целиком в пакет chatom-attachments вместе с M-06 |
| CFG-14.2 | `chatom.attachments.allowed_types` | array<int, string> | `[]` (разрешено всё) | — | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::settings()`) | packages/core/src/Pipeline/Pipes/ValidateAttachments.php:42; packages/core/src/Services/Attachments/AttachmentService.php:97 | tests/Feature/AttachmentUploadTest.php:227 | move — уезжает в chatom-attachments |
| CFG-14.3 | `chatom.attachments.max_size` | карта строка→int (байты) | `default` = `26214400` | — | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::settings()`) в пайпе, НЕТ на HTTP-границе (правило CFG-RULE-6) | packages/core/src/Pipeline/Pipes/ValidateAttachments.php:62; packages/core/src/Http/Requests/UploadAttachmentRequest.php:47 | tests/Feature/PanelSettingsPipelineTest.php:236 | move — уезжает в chatom-attachments; расхождение двух читателей названо правилом CFG-RULE-6 |
| CFG-15 | `chatom.content_filters.blocklist` | array<int, string> | `[]` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Pipeline/Pipes/ApplyContentFilters.php:23 | нет — адресат P5.1 | keep — дешёвый синхронный блок-лист остаётся конфигом, тяжёлый automod есть драйвер; тест обязателен до заморозки снапшота P2.8 |
| CFG-16 | `chatom.pipeline.send_message` | array<int, class-string> | 14 пайпов по порядку | — | вложенный (mergeConfigFrom не домёрдживает) | да (`Panel::pipeline()` заменяет, `Panel::pipes()` дополняет) | packages/core/src/Support/Config.php:251 ← packages/core/src/Pipeline/SendMessagePipeline.php | tests/Feature/PanelPipelineOverrideTest.php | redesign — после D11 дефолт ядра есть 9 ядровых пайпов, пять внешних встраиваются пакетами в объявленные позиции (`root/core-boundary.md` §4, УСЛ-2); форму реестра позиций проектирует P2.6 |
| CFG-17.1 | `chatom.webhooks.timeout` | int (секунды) | `10` | `CHATOM_WEBHOOK_TIMEOUT` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:106 ← packages/core/src/Jobs/DeliverWebhook.php | нет — адресат P5.1 | move — уезжает целиком в пакет доставки chatom-webhooks вместе с M-09 |
| CFG-17.2 | `chatom.webhooks.max_attempts` | int | `5` | `CHATOM_WEBHOOK_MAX_ATTEMPTS` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:115 ← packages/core/src/Jobs/DeliverWebhook.php | tests/Feature/DeliverWebhookTest.php:160 | move — уезжает в chatom-webhooks |
| CFG-17.3 | `chatom.webhooks.backoff` | array<int, int> | `[10, 30, 60, 300]` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:126 ← packages/core/src/Jobs/DeliverWebhook.php | tests/Feature/DeliverWebhookTest.php:159 | move — уезжает в chatom-webhooks; единственный владелец ретрая объявлен инвариантом `SCHEMA-3` |
| CFG-17.4 | `chatom.webhooks.disable_after_failures` | int | `10` | `CHATOM_WEBHOOK_DISABLE_AFTER` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:143 ← packages/core/src/Jobs/DeliverWebhook.php | tests/Feature/DeliverWebhookTest.php:190 | move — уезжает в chatom-webhooks |
| CFG-17.5 | `chatom.webhooks.retention_days` | int (дни) | `30` | `CHATOM_WEBHOOK_RETENTION_DAYS` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Support/Config.php:152 ← packages/core/src/Console/Commands/PruneCommand.php | tests/Feature/OutboxRelayTest.php:293 | move — уезжает в chatom-webhooks вместе с командой `chatom:prune` |
| CFG-18 | `chatom.channel_types` | карта строка→массив | `[]` поверх трёх пресетов | — | плоский | частично: `Panel::channelTypes()` СУЖАЕТ набор разрешённых типов, определения не переопределяет | packages/core/src/ChatomServiceProvider.php:93; packages/core/src/Support/Config.php:57 | tests/Feature/PanelChannelTypesScopeTest.php «rejects creating a channel of a type outside the panel scope» | keep — override/extend-поверхность типов канала; пресеты остаются типизированным PHP, конфиг несёт только массивы |
| CFG-19 | `chatom.extensions` | карта строка→массив | `[]` поверх двух пресетов | — | плоский | нет | packages/core/src/ChatomServiceProvider.php:104; packages/core/src/Support/Config.php:70 | tests/Feature/Voice/VoiceDefinitionRegistrationTest.php:27 | keep — allowlist узлов документа и он же write-boundary; значения только скаляры и FQCN-строки |
| CFG-20.1 | `chatom.idempotency.store` | string либо null | `null` (= дефолтный store) | `CHATOM_IDEMPOTENCY_STORE` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Services/Extensions/ExtensionActionService.php:400 | tests/Feature/ExtensionActionReviewFixesTest.php:439 | keep — требование «shared driver» записано в config-файле и предупреждается в рантайме |
| CFG-20.2 | `chatom.idempotency.ttl` | int (секунды) | `600` | `CHATOM_IDEMPOTENCY_TTL` | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/core/src/Services/Extensions/ExtensionActionService.php:449 | нет — адресат P5.1 | keep — окно дедупликации повторного POST; согласовано с горизонтом оптимистичного UI |
| CFG-F-01 | `forum.panel` | string | `forum` | — | плоский | нет | packages/forum/src/Panels/ForumPanelProvider.php:45 | tests/Feature/Forum/ForumPanelRegistrationTest.php «exposes the forum panel name via config as the single source» | keep — единственный источник имени панели, читается 13 местами пакета |
| CFG-F-02 | `forum.channel_type` | string | `forum_topic` | — | плоский | нет | packages/forum/src/Panels/ForumPanelProvider.php:53 | tests/Feature/Forum/ForumPanelRegistrationTest.php «resolves the forum panel from the registry by its config name» | keep — имя типа канала, которое пакет регистрирует в ядровой override-поверхности CFG-18 |
| CFG-F-03 | `forum.creator_role` | string | `member` | — | плоский | нет | packages/forum/src/Services/Topics/ForumTopicAuthorization.php:120 | tests/Feature/Forum/ForumTopicCrudTest.php:439 | keep — посадочная роль автора темы, вход матрицы грантов |
| CFG-F-04.1 | `forum.forum_mode` | string | `flat` | — | плоский | нет | packages/forum/src/Http/Requests/Topics/CreateTopicRequest.php:125 | tests/Feature/Forum/ForumTopicCrudTest.php:206 | keep — дефолтный режим новой темы |
| CFG-F-04.2 | `forum.forum_modes` | array<int, string> | `['flat', 'flat_with_reply_refs']` | — | плоский | нет | packages/forum/src/Http/Requests/Topics/CreateTopicRequest.php:118 | tests/Feature/Forum/ForumTopicCrudTest.php:504 «422s a POST with an unknown forum_mode» | keep — закрытый набор допустимых режимов, охраняется отказом на неизвестном значении |
| CFG-F-05.1 | `forum.moderation.default_trust_level` | int | `100` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/forum/src/Services/Moderation/ForumTrust.php:60 | tests/Feature/Forum/ForumPublishGateTest.php | keep — базовый уровень доверия для несеянного участника, дефолт-разрешительный по конвенции config-honesty |
| CFG-F-05.2 | `forum.moderation.new_member_trust_level` | int либо null | `null` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | нет | нет | drop — `0` точек чтения и `0` тестов на `45e14d5`; доказанный случай правила D17, разбор в разделе 2 |
| CFG-F-06.1 | `forum.moderation.content_limits.below_trust_level` | int | `10` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/forum/src/Pipeline/Pipes/ContentLimitsPipe.php:72 | tests/Feature/Forum/ForumPublishGateTest.php | keep — порог, ниже которого включаются капы; выше порога гейт не срабатывает никогда |
| CFG-F-06.2 | `forum.moderation.content_limits.max_links` | int либо null | `null` (кап выключен) | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/forum/src/Pipeline/Pipes/ContentLimitsPipe.php:87 через интерполяцию :121 | tests/Feature/Forum/ForumPublishGateTest.php:356 | keep — читается динамически; свип раздела 2 обязан учитывать интерполяцию, иначе даёт ложное «мёртв» |
| CFG-F-06.3 | `forum.moderation.content_limits.max_mentions` | int либо null | `null` (кап выключен) | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/forum/src/Pipeline/Pipes/ContentLimitsPipe.php:93 через интерполяцию :121 | tests/Feature/Forum/ForumPublishGateTest.php:357 | keep — то же основание |
| CFG-V-01.1 | `voice.waveform.peaks` | int | `64` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/voice/src/Probes/FfprobeAttachmentProbe.php:238 | tests/Unit/Voice/FfprobeWaveformTest.php | keep — число бакетов огибающей, часть формы meta вложения |
| CFG-V-01.2 | `voice.waveform.max_seconds` | int (секунды) | `300` | — | вложенный (mergeConfigFrom не домёрдживает) | нет | packages/voice/src/Probes/FfprobeAttachmentProbe.php:191 | нет — адресат P5.1 | keep — граница декодирования, снимающая OOM на длинном клипе; отсутствие теста делает границу недоказанной |

## 2. Правило живой поверхности (D17) для config

**Формулировка на уровне ключа.** Config-ключ входит в замораживаемый контракт и в api-снапшот
(P2.8), ТОЛЬКО если у него есть точка чтения в коде И тест. Ключ без точки чтения — не «keep по
умолчанию»: легальных исходов ровно два — `drop` (и тогда при появлении фичи ключ вводится ЗАНОВО
как аддитивное, то есть MINOR, изменение) либо явное `defer` с записью в реестр исключений ниже
(почему остаётся, срок, адресат). Молча оставить RESERVED-ключ в замороженном контракте запрещено:
это прямая причина R9 пре-мортема — заморозка придаёт мёртвому элементу статус обязательства, и
удаление после `1.0.0` становится формально ломающим.

**Команда проверки** (выполняется из корня репозитория; печатает КАЖДЫЙ лист-ключ без точки чтения):

```
for k in route.prefix route.middleware user.resolver user.model table_names models ids.default \
  ids.strategies drivers.broadcast drivers.storage drivers.push drivers.search drivers.presence \
  presence.heartbeat_ttl presence.typing_ttl pagination.default_limit pagination.max_limit panels \
  default_panel migrations.path extra_data.enabled messages.max_length messages.max_nodes \
  messages.max_content_bytes messages.max_depth attachments.disk attachments.allowed_types \
  attachments.max_size content_filters.blocklist pipeline.send_message webhooks.timeout \
  webhooks.max_attempts webhooks.backoff webhooks.disable_after_failures webhooks.retention_days \
  channel_types extensions idempotency.store idempotency.ttl \
  forum.panel forum.channel_type forum.creator_role forum.forum_mode forum.forum_modes \
  forum.moderation.default_trust_level forum.moderation.new_member_trust_level \
  forum.moderation.content_limits.below_trust_level forum.moderation.content_limits.max_links \
  forum.moderation.content_limits.max_mentions voice.waveform.peaks voice.waveform.max_seconds; do
  parent=${k%.*}; leaf=${k##*.}
  grep -rqE "$k|['\"]$leaf['\"]|$parent\.\{" packages/*/src --include=*.php || echo "DEAD $k"
done
```

Вывод на `45e14d5` — РОВНО одна строка: `DEAD forum.moderation.new_member_trust_level`.

**Признанный предел этой команды (записан, а не замолчан).** Три формы чтения ключ не пишут
литералом, а СОБИРАЮТ его в рантайме, поэтому наивный `grep` по полному пути даёт ложное «мёртв»:
`config("chatom.table_names.{$key}")`, `config("chatom.models.{$key}")`,
`config("chatom.drivers.{$type}")`, `config("chatom.presence.{$kind}_ttl")`,
`config("chatom.pipeline.{$action}")` (все — `packages/core/src/Support/Config.php`),
`config("chatom.{$key}", $default)` (`packages/core/src/Panels/Panel.php:388`) и
`config("forum.moderation.content_limits.{$key}")`
(`packages/forum/src/Pipeline/Pipes/ContentLimitsPipe.php:121`). Ветка `$parent\.\{` команды выше
закрывает ровно этот класс, а ветка `['\"]$leaf['\"]` — случай, когда читателю передаётся имя листа
(`Config::presenceTtl('heartbeat')`, `$this->cap('max_links')`). Осадок честный: **грепом это
проверяется приблизительно, гейтом обязан быть РАНТАЙМ-тест** «каждый замороженный ключ имеет
точку чтения», который резолвит ключи через тот же `Config`-фасад, а не через текстовый поиск.
Адресат теста — **P5.1**, гейт над снапшотом — **P2.8**. До появления этого теста таблица раздела 1
есть авторитетный реестр, а команда — вспомогательная проверка.

**Доказанный случай — `forum.moderation.new_member_trust_level`.** Ключ объявлен и снабжён
docblock'ом «RESERVED, NOT YET WIRED» (`packages/forum/config/forum.php:96-104`); вхождений в
`packages/forum/src` — `0`, в `tests` — `0` (на `45e14d5`). Механизм, ради которого ключ заведён
(автосев уровня доверия на первом посте), сам объявлен отложенным в том же файле и владельца в
этом плане не имеет. Вердикт — **`drop`**: ключ снимается из config-файла вместе со своим
docblock'ом. Альтернативы разобраны и отвергнуты: (а) `defer` — отвергнут, у отложенной работы нет
ни срока, ни item'а-адресата, а `defer` без обоих есть переименованное «оставим как есть»;
(б) оставить молча — отвергнут прямым запретом D17 и Code Guidance item'а. Цена `drop` нулевая:
ключ инертен (`null`), консьюмер его не читает, а при появлении автопромоушена он вводится заново
одной строкой — аддитивное изменение, MINOR по классификации P2.7. Правка config-файла — работа
**P7** (кода в этом плане не пишем), запись обязанности — здесь.

**Реестр исключений (`defer`).** Пустой реестр легален; этот — не пуст.

| Ключ | Почему остаётся | Срок | Адресат |
|---|---|---|---|
| `chatom.user.model` | Единственная точка чтения — тело `AuthUserResolver::resolveById()`, а сам метод получил вердикт `drop` в замороженном P2.1 (CON-05.1, `0` вызовов на `45e14d5`). Но та же строка CON-05 объявляет, что резолв «id → актор» вводится ЗАНОВО и сразу пакетным (`resolveMany`) с адресатом P2.5 — а пакетному резолву нужна ровно эта модель. Снять ключ сейчас значит удалить объявление за один item до того, как оно получит нового читателя | до закрытия P2.5 | **P2.5**: вводит `resolveMany` — ключ остаётся и получает точку чтения и тест; не вводит — ключ обязан получить `drop` |
| панельный флаг `reads` | Объявлен в `Panel::featureEnabled()` со значением по умолчанию `true`, читателей — `0`. При этом `root/core-boundary.md` M-02 прямо опирается на него: цена оставления read-state в ядре признана «налогом, снимаемым флагом `reads` панели». Флаг без читателя не снимает ничего, то есть обещание границы сегодня не обеспечено | до `1.0.0` | **P5.1** (доказательство «ядро в одиночестве» и тест флага), **P7** (читатель в коде); без читателя к тегу флаг обязан получить `drop`, а обоснование M-02 — переформулирование |
| панельный флаг `threads` | Объявлен с умолчанием `false`, читателей — `0`. Колонки тредов (`parent_id`, `thread_root_id`, `reply_count`) в схеме есть, поведение отложено в v2 (`GAP-planning`-трек `OQ-planning-14`), поэтому флаг есть объявленная, но не включённая ось | до `1.0.0` | **P4.1** (решает, остаётся ли ось в схеме v1), **P8.3** (гейт тега); без читателя к тегу — `drop` |
| панельный флаг `mixed_participants` | Объявлен с умолчанием `false`, читателей — `0`. Ось смешанных участников (моно-FK против morph) есть решение схемы, а не панели, и её носитель определяется в P4 | до `1.0.0` | **P4.1** (форма связи участника), **P8.3** (гейт тега); без читателя к тегу — `drop` |

**Ключи с точкой чтения, но БЕЗ теста — `4`** (`chatom.content_filters.blocklist`,
`chatom.webhooks.timeout`, `chatom.idempotency.ttl`, `voice.waveform.max_seconds`). Они остаются в
контракте со своим вердиктом — правило D17 в форме, операционализированной этим планом, требует
назвать пробел, а не выбрасывать живой ключ, — но каждый несёт адресата **P5.1**. Класс дефекта
одинаков: значение читается, поведение при другом значении не доказано ничем, поэтому дефолт
формально заморожен, а фактически не охраняем. Гейт снапшота P2.8 обязан считать такой ключ
покрытым ТОЛЬКО после появления теста.

## 3. Ограничения формы

Четыре ограничения ниже — не рекомендации, а рамка, внутри которой любой ключ обязан быть
объявлен. Нарушение каждого ломает установку у консьюмера, а не стиль.

**CFG-RULE-1. `mergeConfigFrom` мёрджит только первый уровень.** Слияние идёт по КОРНЕВЫМ ключам
`chatom.*`; вложенный ключ, отсутствующий в опубликованном файле консьюмера, НЕ добирается из
пакетного дефолта. Следствие, которое обязано быть записано: после обновления пакета, добавившего
вложенный ключ, у консьюмера со СТАРЫМ опубликованным файлом `config()` вернёт `null` — и спасает
только inline-дефолт у читателя.
`RAG:✅ 2026-07-26 — findings/ref-laravel-pkg-and-highload.md A2, https://laravel.com/docs/12.x/packages#default-package-configuration`

Замер на `45e14d5`: из `13` вызовов `config('chatom.…')` без inline-дефолта в
`packages/core/src/Support/Config.php` у `9` возвращаемый тип НЕ допускает `null`
(`table(): string`, `model(): class-string`, `idStrategy(): string`, `extraDataEnabled(): bool`,
`driver(): string`, `presenceTtl(): int`, `paginationDefault(): int`, `paginationMax(): int`,
`routePrefix(): string`) — на устаревшем опубликованном файле каждый из девяти даёт `TypeError`
в рантайме, а не деградацию к дефолту.

**Правило заморозки:** каждый читатель вложенного ключа обязан нести inline-дефолт, ТОЖДЕСТВЕННЫЙ
значению в поставляемом config-файле; два источника дефолта расходиться не имеют права, и это
проверяется тестом (адресат **P5.1**), а правка девяти читателей — **P7**. Альтернатива «требовать
от консьюмера переопубликовать файл при каждом обновлении» отвергнута: это обещание, которое
пакет не может ни проверить, ни принудить, и оно превращает MINOR-релиз в ломающий.

**CFG-RULE-2. Плоскими обязаны быть ключи, которые консьюмер переопределяет ЧАСТИЧНО.** Пять
корневых ключей, чей вложенный массив консьюмер правит по одной записи (`table_names`, `models`,
`drivers`, `presence`, `pagination`), CFG-RULE-1 не спасает: частичное переопределение теряет
недостающие записи. Три из них уже имеют panel-механизм переопределения (`Panel::tables()`,
`Panel::models()`, `Panel::drivers()`), который CFG-RULE-1 обходит по построению — переопределение
идёт кодом панели, а не слиянием массивов. Для двух оставшихся (`presence`, `pagination`) правило
формулируется прямо: **консьюмер, правящий одну запись, обязан скопировать весь массив** — цена
записана здесь и обязана быть повторена в докблоке ключа (адресат **P8.1**), потому что читатели
`presenceTtl()`, `paginationDefault()`, `paginationMax()` inline-дефолта не несут.

**CFG-RULE-3. Config-cache safety: только скаляры, массивы и FQCN-строки.** Closure и объект не
сериализуются `var_export`'ом и ломают `config:cache`.
`RAG:✅ 2026-07-26 — findings/ref-laravel-pkg-and-highload.md A2, https://laravel.com/docs/12.x/packages#configuration`
Проверено командой на `45e14d5` (пустой вывод):

```
grep -rnE '(function[[:space:]]*\(|fn[[:space:]]*\(|new [A-Z])' \
  packages/core/config/chatom.php packages/forum/config/forum.php packages/voice/config/voice.php \
  | grep -v '::class'
```

Следствие для механизмов расширения: панели (`CFG-09`), типы каналов (`CFG-18`), расширения
(`CFG-19`), стратегии ID (`CFG-05.2`) и пайпы (`CFG-16`) объявляются ТОЛЬКО FQCN-строками и
массивами — это и есть причина, по которой панель есть сгенерированный КЛАСС-провайдер, а не
fluent-объект в конфиге.

**CFG-RULE-4. `env()` вызывается только внутри config-файлов.** Вне их `config:cache` обнуляет
значение. Замер на `45e14d5`: вызовов `env(` в `packages/*/src` — `0`; env-переменных в трёх
config-файлах — `16`. Расширение набора env-переменных аддитивно; переименование существующей —
ломающее для развёртывания консьюмера и подчиняется политике P2.7.
`RAG:✅ 2026-07-26 — https://laravel.com/docs/12.x/configuration (findings/ref-laravel-pkg-and-highload.md A2)`

**CFG-RULE-5. Чтение идёт через типизированный `Config`-фасад, и это ОБЯЗАННОСТЬ, а не стиль.**
Единственный владелец имён ключей — `packages/core/src/Support/Config.php`; сырой `config('chatom.…')`
вне него есть дефект. Замер на `45e14d5`: сырых чтений вне фасада (без докблоков) — `20`, из них
`4` находятся в `packages/core/src/Panels/Panel.php` и реализуют объявленный фолбэк «панель, затем
глобальный конфиг», то есть являются panel-aware эквивалентом фасада, а не нарушением. Остаются
`16` фактических нарушений: `ChatomServiceProvider` `4`, `IdStrategyResolver` `2`,
`ExtensionActionService` `2` и по одному в восьми файлах (`InstallCommand`, `MakeExtensionCommand`,
`MakePanelCommand`, `UploadAttachmentRequest`, `PanelMigrationGenerator`, `ApplyContentFilters`,
`ChatomSchema`, `ForumPanelProvider`). Класс ущерба конкретен: опечатка в строке ключа не ловится
ничем, а снапшот config-поверхности (P2.8) не может перечислить ключи, если их имена рассыпаны по
коду. Правка — **P7**, тест паритета «каждый ключ контракта имеет аксессор фасада» — **P5.2**.

Сюда же — **асимметрия оси presence**: `Panel::driverOverride()` читается для `broadcast`, `search`,
`storage` и `push`, но НЕ для `presence` (`packages/core/src/Services/Presence/TypingService.php:85-87`
называет это прямо). Четыре оси из пяти панель-переопределяемы, одна нет; заморозив это молча, мы
объявим `chatom.drivers.*` однородной осью, которой она не является. Решение: ось объявляется
однородной, недостающее чтение — работа **P7**, доказательство — **P5.1**.

**CFG-RULE-6. Один ключ — один смысл на всех читателях.** `chatom.attachments.max_size` читается
дважды с разной семантикой: пайп `ValidateAttachments` берёт его panel-aware через
`Panel::settings()`, а `UploadAttachmentRequest` — глобально, минуя панель. На панели с собственным
лимитом HTTP-граница отклонит файл по ГЛОБАЛЬНОМУ порогу раньше, чем панельный порог будет
применён. Правило: если ключ объявлен per-panel переопределяемым, ВСЕ его читатели обязаны идти
panel-aware путём; читатель, которому панель недоступна (валидация формы до резолва панели), обязан
использовать отдельный, явно объявленный ключ-«потолок», а не тот же самый. Форма разведения —
**P2.5** (HTTP-граница), правка кода — **P7**.

**CFG-RULE-7. Ключ живёт в config-файле того пакета, чей код его читает.** Единственное исключение —
пять осей `chatom.drivers.*`: они объявляются ядром и читаются ядром (`ChatManager`), а реализации
приходят из пакетов. Следствие после D11: `CFG-07` (`presence.*`), `CFG-14` (`attachments.*`) и
`CFG-17` (`webhooks.*`) уезжают в свои пакеты целиком вместе с читателями — в ядре от них не
остаётся ни ключа, ни дефолта.

**Публикуемость (находка, решение — не здесь).** Publish-тегов в монорепо `2`, оба у ядра
(`chatom-config`, `chatom-migrations`); `ForumServiceProvider` и `VoiceServiceProvider` вызывают
`mergeConfigFrom`, но `publishes` — ни разу. Консьюмер не может получить аннотированный
`config/forum.php` командой `vendor:publish` и вынужден писать файл руками, без docblock'ов, которые
и несут половину контракта (config-honesty). Это дефект поверхности установки, а не config-схемы: имена
publish-тегов и их состав — предмет **P3.3**, куда находка и адресуется.

## 4. Per-panel override-поверхность

**Несущее решение: переопределяемость есть свойство ЧИТАТЕЛЯ, а не ключа.** `Panel` не накрывает
config-дерево целиком — он предоставляет типизированные переопределения по осям, и ключ становится
панель-зависимым ровно тогда, когда его читатель идёт через `Panel`. Формулировать иначе («любой
ключ можно переопределить панелью») значило бы заморозить обещание, которое код не выполняет.

| Ось | Механизм панели | Какие ключи затеняет | Разрешено |
|---|---|---|---|
| Таблицы | `Panel::tables(array $map)` | `chatom.table_names.*` (`CFG-03`) | да — это и есть механизм изоляции панели (D12) |
| Модели | `Panel::models(array $map)` | `chatom.models.*` (`CFG-04`) | да — подмена модели без форка пакета (D3) |
| Стратегия ключа | `Panel::idStrategy(string)` | `chatom.ids.default` (`CFG-05.1`) | да — форма PK панельных таблиц |
| Драйверы | `Panel::driver()` и `Panel::drivers()` | `chatom.drivers.*` (`CFG-06.*`) | да для broadcast, search, storage, push; для presence чтение отсутствует — CFG-RULE-5 |
| Типы каналов | `Panel::channelTypes(array $keys)` | СУЖАЕТ набор разрешённых типов, `chatom.channel_types` (`CFG-18`) не переопределяет | да, но только как сужение — определения типа панель не переписывает |
| Конвейер | `Panel::pipes()` дополняет, `Panel::pipeline()` заменяет | `chatom.pipeline.send_message` (`CFG-16`) | да с оговоркой безопасности ниже |
| Произвольная настройка | `Panel::setting()` и `Panel::settings()` | любой ключ, читаемый через `Panel::settingValue()` — сегодня `4` таких чтения | да, но перечень ограничен объявленным списком ниже |
| Политики | `Panel::policies(array $map)` | ключа в конфиге НЕТ — поверхность только панельная | да |
| Флаги | `Panel::features(array $flags)` и `Panel::feature()` | `chatom.extra_data.enabled` (`CFG-12`) и панельные флаги раздела 5 | да |
| Префикс таблиц, хост, участники, ресурс | `tablePrefix()`, `host()`, `participants()`, `resource()` | ключа в конфиге НЕТ | да |

**Что панель переопределять НЕ вправе — и почему.**

- **Маршрутизацию** (`CFG-01.*`): роуты регистрируются один раз на приложение, панель приходит
  параметром запроса. Панельный префикс означал бы N наборов роутов и уничтожил бы возможность
  адресовать панель динамически.
- **Резолв актора** (`CFG-02.*`): актор резолвится ДО того, как известна панель — это вход
  middleware, а не свойство панели.
- **Реестр стратегий ID** (`CFG-05.2`), **реестр расширений** (`CFG-19`), **список панелей**
  (`CFG-09`), **панель по умолчанию** (`CFG-10`): панель не вправе переопределять реестр, частью
  которого она сама является — это рекурсия резолва на boot.
- **Границы документа** (`CFG-13.2`…`CFG-13.4`) и **окно идемпотентности** (`CFG-20.*`): это
  защитные потолки против отказа в обслуживании, а не настройки поведения. Панель, поднявшая
  `max_nodes`, снимает защиту всему приложению, а не себе.
- **Пагинацию** (`CFG-08.*`) и **доставку вебхуков** (`CFG-17.*`): часть wire-контракта (P2.5) и
  контракта доставки соответственно; их панельная вариативность наблюдаема консьюмером как разное
  поведение одного API.

**Список ключей, читаемых через `Panel::settingValue()` — ЗАКРЫТ четырьмя** (на `45e14d5`):
`messages.max_length`, `attachments.allowed_types`, `attachments.max_size` и `slow_mode`.
Расширение списка есть аддитивное изменение (MINOR), сокращение — ломающее.

**Дефект механизма, вскрытый этим перечнем.** `Panel::settingValue($key, $default)` при отсутствии
панельной настройки читает `config("chatom.{$key}")` — то есть ЛЮБОЙ ключ, включая необъявленный.
`slow_mode` именно таков: `packages/core/src/Pipeline/Pipes/EnforceRateLimit.php:47` читает
`settingValue('slow_mode', null)`, а корневого ключа `chatom.slow_mode` в config-файле НЕТ
(`grep -c "'slow_mode'" packages/core/config/chatom.php` → `0` на `45e14d5`). Сегодня это работает
по счастливой случайности: `config()` возвращает `null`, и значение берётся из
`ChannelTypeDefinition::slowModeSeconds`. Но опечатка в имени панельной настройки (`slowmode`
вместо `slow_mode`) точно так же вернёт `null` и молча отключит ограничение — обратная сторона
правила D17: поверхность, которая ЧИТАЕТСЯ, но не ОБЪЯВЛЕНА.

**Решение (форма, не число).** `slow_mode` есть настройка ПАНЕЛИ и типа канала, а не глобальный
config-ключ; глобальный фолбэк через `settingValue` для него не объявляется. `settingValue`
обязана резолвить только ключи из закрытого списка выше и падать громко на неизвестном — тем же
правилом fail-loud, которым `ChatManager` падает на неизвестном имени драйвера. Правка кода —
**P7**, тест — **P5.1**, класс изменения по SemVer — **P2.7**.

## 5. Feature-флаги слоёв после D11

**Решение: отдельной оси `chatom.features.*` НЕ вводится.** После выноса шести модулей слой
выключается ровно двумя уже существующими способами, и третий создал бы второй источник истины —
флаг мог бы утверждать «слой включён» там, где пакета нет.

1. **Слой не установлен** — `composer` его не тянет. Config-файл пакета не смёржен, его ключи
   отсутствуют, читателей этих ключей в дереве тоже нет (они уехали с пакетом). Это и есть
   нормальное состояние уровня `L0`.
2. **Слой установлен, но выключен** — только для пяти осей `chatom.drivers.*`: значение `null`
   переводит ось на Null-реализацию, остающуюся в ядре. Это единственный поддерживаемый способ
   «поставил, но не использую», и он уже работает.

**Что происходит с ключами пакета, которого нет.** Ключ отсутствует, `config()` возвращает `null`,
но читателей нет — поэтому нулевого риска здесь ТОЛЬКО при соблюдении CFG-RULE-7 (ключ живёт там
же, где читатель). Единственное исключение — пять осей драйверов: их читает ядро
(`ChatManager::…:149`), поэтому их дефолт обязан остаться в config-файле ЯДРА даже после того, как
все реализации уедут. Это прямое условие теста «ядро в одиночестве» (УСЛ-3): без дефолта оси
резолв драйвера падает на пустом приложении.

**Панельные флаги — другая ось, и она объявлена не полностью.** `Panel::featureEnabled()` знает
`8` имён (`participants`, `reactions`, `attachments`, `pins`, `reads`, `extra_data`, `threads`,
`mixed_participants`), читателей в коде — `6`, покрывающих `5` имён; `reads`, `threads` и
`mixed_participants` не читает никто (замер — раздел «Числа»). Три безчитательских флага заведены
`defer`-записями в реестр исключений раздела 2. Замораживаемое правило: **панельный флаг есть
переключатель СХЕМЫ И ПОВЕДЕНИЯ панели, а не способ выключить установленный слой** — выключение
слоя выражается только двумя способами выше. Смешивать их запрещено: панельный флаг `attachments`
выключает колонку и роут для ОДНОЙ панели, тогда как отсутствие пакета chatom-attachments убирает
подсистему у всего приложения.

## 6. Новые ключи и правки дефолтов

Ниже — решения, вытекающие из внешнего разбора и из замороженных вердиктов соседних items.
Числовых порогов НАГРУЗКИ здесь нет (они — P6), схема не проектируется (P4): фиксируются форма,
дефолт и правило.

**CFG-NEW-1. Правило TTL присутствия.** Дефолт `presence.heartbeat_ttl = 30` при клиентском
heartbeat раз в 30 секунд даёт TTL, равный интервалу, то есть гарантированное мигание статуса на
одном пропущенном ударе. Замораживается ПРАВИЛО, а не число: **TTL = 3 × интервал heartbeat**;
при объявленном интервале `30` секунд дефолт становится `90`. То же правило применяется к
`typing_ttl`: при интервале клиента `3` секунды дефолт становится `9` вместо `5`.
`RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §9 факт 4 и «Вердикт для chatom», дословно:
«TTL is 3x the 30s heartbeat interval so a single missed heartbeat doesn't cause presence flap»`

**Пара «частота клиента ↔ TTL сервера» есть часть контракта, и сегодня её половины не существует.**
Замер на `45e14d5`: упоминаний heartbeat в `clients/**` — `7`, и все они описывают ВЫЗОВ
(`POST presence/heartbeat`) либо прямо перекладывают таймер на консьюмера
(`clients/vue/src/composables/usePresence.ts:4`: «the heartbeat timer that keeps the acting user
online is a connection concern»); ни одного объявленного интервала нет. Значит серверный TTL
рассчитан на частоту, которую никто не обещает. Требуемая частота клиента объявляется в
REST-контракте presence и typing — адресат **P2.5**; пока она не объявлена, любое число TTL
недоказуемо, поэтому в замораживаемый контракт входит ПРАВИЛО с явной ссылкой на объявляемый
интервал, а числа `90` и `9` действительны ровно при интервалах `30` и `3`.

**CFG-NEW-2. Раздельные квоты для людей и для машинных акторов.** Сегодня ограничение отправки одно
на всех: `EnforceRateLimit` читает `slow_mode` панели либо `slowModeSeconds` типа канала и бьёт по
ключу отправителя. Бот с человеческой квотой есть либо спам (квота велика), либо помеха (квота
мала) — это следствие `BLOCK-2`, адресованное сюда прямо решением P2.1.
`RAG:✅ 2026-07-26 — findings/ref-block-buzz-deep.md §7/§8 «Вердикт для chatom», строка «Разные лимиты
для людей и для агентов/ботов», и §11 п. 17`

**Форма (числа — P6).** Вводится вложенный ключ `chatom.rate_limits` с двумя профилями, ключуемыми
происхождением актора:

```
'rate_limits' => [
    'human'   => ['slow_mode_seconds' => null],  // null = берётся из ChannelTypeDefinition
    'machine' => ['slow_mode_seconds' => null],
],
```

Профиль выбирается меткой `origin` из замороженного контракта событий (`WIRE-06`: значение
`human` либо `machine` вычисляется ядром из актора — `sender instanceof ChatAgent` — и от клиента
не принимается). Это ключевое свойство: квота машинного актора не может быть повышена подделкой
поля запроса. `null` означает «профиль не задан, действует значение типа канала» — то есть дефолты
поставки не меняют сегодняшнего поведения ни для одного консьюмера (config-honesty). Уровень —
вложенный, следовательно на профиль распространяется CFG-RULE-1 и CFG-RULE-2. Точка чтения
(`EnforceRateLimit`) и тест — работа **P7** и **P5.1**; до их появления ключ в снапшот P2.8 не
входит по правилу D17, ровно как любой другой ключ без читателя.

**CFG-NEW-3. Ключи двумерной матрицы прав (следствие `BLOCK-3`).** P2.1 постановил: вводится ранг
роли, а не трёхмерная таблица грантов, плюс опциональное послабление на уровне типа канала. Форма
ключей конфигурации, которую этот контракт обязан объявить:

- **Ранг роли в конфиг НЕ выносится.** `MemberRole::level()` — детерминированная функция enum'а
  (Owner `3`, Moderator `2`, Member `1`, Guest `0`), а не настройка. Вынести её в конфиг значило бы
  позволить консьюмеру задать два владельца с равным рангом и тем самым отключить инвариант
  «последнего владельца нельзя исключить» переопределением одного массива. Альтернатива
  (`chatom.role_levels`) отвергнута именно поэтому.
- **`peer_moderation`** — булев ключ ВНУТРИ определения типа канала, то есть
  `chatom.channel_types.<тип>.peer_moderation`, дефолт `false`. Место выбрано так, потому что
  послабление есть свойство ТИПА канала (в support-канале операторы равного ранга модерируют друг
  друга, в messaging — нет), а не глобальная настройка и не свойство панели. Ключ наследует форму
  `CFG-18`: только скаляры, гидрация через `ChannelTypeDefinition::fromArray`, config-cache safe.
- **Направленные действия** перечисляются в типизированном PHP (`ChannelAction`), а не в конфиге —
  по той же причине, по которой пресеты типов живут в `ChannelTypePresets`: перечень направленных
  действий есть часть модели прав, и его переопределение консьюмером означало бы возможность
  объявить `RemoveMembers` ненаправленным и обойти ранговую проверку.

**CFG-NEW-4. Ключи оси действий (следствие `NEW-03` `GrantableAction`).** Гранты в
`chatom.channel_types.<тип>.grants` остаются картой «строка роли → список строк действий»: строковые
значения — единственная config-cache safe форма, а типизацию возвращает контракт `GrantableAction`
на стороне кода. Новых config-ключей ось не требует; feature-пакет, объявляющий собственные
действия, регистрирует их своим enum'ом и попадает в ту же карту грантов. Форму реестра и точку
расширения фиксирует **P2.6**.

## 7. Что не решается здесь

| Вопрос | Владелец |
|---|---|
| Числовые значения квот `human` и `machine`, пороги нагрузки | P6.4, P6.5 |
| Объявленная частота клиентского heartbeat и typing, лимиты и заголовки REST | P2.5 |
| Разведение панельного и HTTP-порога вложения (CFG-RULE-6) | P2.5 (форма), P7 (код) |
| Ключи под таблицы и колонки новой схемы; ось смешанных участников | P4.1, P4.7 |
| SemVer-класс config-ключа: что считается ломающим при смене дефолта, имени env, состава массива | P2.7 |
| Форма снапшота config-поверхности и гейт над ним | P2.8 |
| Реестр точек расширения, который config обслуживает; форма реестра позиций пайпов | P2.6 |
| Имена publish-тегов и публикуемость config-файлов forum и voice | P3.3 |
| Финальные имена пакетов, в которые уезжают `CFG-07`, `CFG-14`, `CFG-17` | P3.1 |
| Рантайм-тест «каждый замороженный ключ имеет точку чтения»; тесты четырёх непокрытых ключей | P5.1 |
| Тест паритета «ключ контракта ↔ аксессор фасада» | P5.2 |
| Правка кода: снятие RESERVED-ключа, inline-дефолты девяти читателей, panel-aware presence, fail-loud `settingValue` | P7 |

## Числа и как они получены

Все команды выполняются из корня репозитория; дерево — `45e14d5` (неизменность `packages/**` и
`clients/**` относительно якоря: `git diff --stat 45e14d5 HEAD -- packages clients` → пустой вывод).

| Число | Что это | Команда |
|---|---|---|
| `20` | корневых config-ключей ядра | `grep -cE "^    '[a-z_]+' =>" packages/core/config/chatom.php` |
| `6` | корневых ключей forum | `grep -cE "^    '[a-z_]+' =>" packages/forum/config/forum.php` |
| `1` | корневой ключ voice (у poll config-файла нет) | `grep -cE "^    '[a-z_]+' =>" packages/voice/config/voice.php` |
| `51` | строк-ключей в таблице раздела 1 | `grep -c '^| CFG-' plans/2026.07.26-CHATOM-API-FREEZE/root/contracts/config-schema.md` |
| `36` / `8` / `5` / `1` / `1` / `0` | распределение вердиктов `keep` / `move` / `redesign` / `defer` / `drop` / `rename` | `awk -F'\|' '/^\| CFG-/ {split($11,a," "); print a[1]}' plans/2026.07.26-CHATOM-API-FREEZE/root/contracts/config-schema.md \| sort \| uniq -c` |
| `10` / `10` / `5` | записей в картах `table_names`, `models`, `drivers` | `awk "/^    'table_names' =>/,/^    \],/" packages/core/config/chatom.php \| grep -cE "^        '"` (и то же для `models`, `drivers`) |
| `1` | лист-ключ без точки чтения (`forum.moderation.new_member_trust_level`) | свип раздела 2 целиком |
| `0` | вхождений `new_member_trust_level` в код форума | `grep -rn 'new_member_trust_level' packages/forum/src \| wc -l` |
| `0` | вхождений `new_member_trust_level` в тестах | `grep -rn 'new_member_trust_level' tests \| wc -l` |
| `16` | env-переменных в трёх config-файлах | `grep -ohE "env\('[A-Z_]+'" packages/core/config/chatom.php packages/forum/config/forum.php packages/voice/config/voice.php \| sort -u \| wc -l` |
| `0` | вызовов `env(` вне config-файлов | `grep -rn "env(" packages/*/src --include=*.php \| wc -l` |
| `0` | closure и объектов в трёх config-файлах | команда CFG-RULE-3 → пустой вывод |
| `3` | вызовов `mergeConfigFrom` | `grep -rn "mergeConfigFrom" packages/*/src --include=*.php \| wc -l` |
| `13` | вызовов `config('chatom.…')` без inline-дефолта в типизированном фасаде | `grep -cE "config\((\"\|')chatom\.[^,)]*(\"\|')\)" packages/core/src/Support/Config.php` |
| `9` | из них с не-nullable возвращаемым типом (перечень — CFG-RULE-1) | тот же вывод, сверенный с сигнатурами `packages/core/src/Support/Config.php` |
| `20` | сырых чтений `config('chatom.…')` вне типизированного фасада, без докблоков (из них `4` — panel-aware фолбэк в `Panel.php`, `16` — нарушения) | `grep -rn "config(['\"]chatom\." packages/*/src --include=*.php \| grep -v "src/Support/Config.php" \| grep -vE ":[[:space:]]*\*" \| wc -l` |
| `2` | publish-тега в монорепо, оба у ядра | `grep -c "publishes(" packages/core/src/ChatomServiceProvider.php` и `grep -c "publishes(" packages/forum/src/ForumServiceProvider.php packages/voice/src/VoiceServiceProvider.php` → `0` |
| `4` | чтения через `Panel::settingValue()` вне самого `Panel` (по именам ключей) | `grep -rhoE "settingValue\('[a-z_.]+'" packages/*/src --include=*.php \| sort -u \| wc -l` |
| `0` | объявлений корневого ключа `chatom.slow_mode` | `grep -c "'slow_mode'" packages/core/config/chatom.php` |
| `8` / `6` | имён панельных флагов в `Panel::featureEnabled()` и точек их чтения вне `Panel` | `grep -rn "featureEnabled(" packages/*/src --include=*.php \| grep -vc "Panels/Panel.php"` |
| `0` | точек чтения флагов `reads`, `threads`, `mixed_participants` | `for f in reads threads mixed_participants; do grep -rn "featureEnabled('$f')" packages/*/src --include=*.php \| wc -l; done` |
| `4` | оси драйверов с panel-override (`broadcast`, `search`, `storage`, `push`; `presence` — нет) | `grep -rhoE "driverOverride\('[a-z]+'\)" packages/*/src --include=*.php \| sort -u \| wc -l` |
| `7` | упоминаний heartbeat в `clients/**` без единого объявленного интервала | `grep -rniE "heartbeat" clients --include=*.ts --include=*.vue \| grep -v dist \| wc -l` |
| `14` | пайпов в дефолтном `pipeline.send_message` (после D11 в ядре остаются `9`) | `awk "/^    'pipeline' =>/,/^    \],/" packages/core/config/chatom.php \| grep -c "::class"` |
