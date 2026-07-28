# P0.3 — Gap-лист: расхождения код ↔ доки ↔ философия

Tree anchor всех фактов кода — `45e14d5`. Источники: `findings/planning-audit.md`
(разделы «Открытые вопросы, унаследованные из `planning/`» — 20 пунктов, «Нереализованные
решения/идеи, достойные переноса» — 10 пунктов, «Противоречия между документами
`planning/`» — 8(→9, см. «Поправки к recon») пунктов), `findings/00-memory-canon.md` §6
(14 известных follow-ups), `root/baseline-surface.md` (P0.2 — три собственные находки в
самом реестре: `ENUM-02`, `FAC-04`, `CFG-F-05`), `open-questions.md` (OQ-6).

Формат: `| Тег | Суть (1 строка) | Класс | Источник | Адресат | Почему туда |`. Адресат —
`Pn`/`Pn.m` из `## 4. Phase Index` плана, либо `вне скоупа: <причина>` (три легальные
причины: трек `clients/*` по D1 · работы после freeze · отдельный план исполнения по ТЗ
P7), либо ссылка на уже принятое решение D-лога (`D#`, дубль не заводится отдельным
пунктом).

## OQ-planning-* — 20 унаследованных открытых вопросов из `planning/`

Нумерация буквально как в `findings/planning-audit.md`, раздел «Открытые вопросы,
унаследованные из `planning/`».

| Тег | Суть (1 строка) | Класс | Источник | Адресат | Почему туда |
|---|---|---|---|---|---|
| OQ-planning-1 | Live non-mock e2e харнес (worker-scoped Laravel+Reverb+queue+playground, `window.__chatTest`, CI `workers:1`) не начат | незакрытый трек | `findings/planning-audit.md:38` (`planning/research/projection.md` Part B, `next-roadmap.md` Phase 3) | P5.5 | P5.5 — прямая развёртка D27: дизайн харнеса и запись признанного пробела доказательства на реальном транспорте; это и есть адресат этого вопроса |
| OQ-planning-2 | Renderers-трек целиком: извлечение render-core+registry в `@chatom/client`, продакшенизация React-walker'а, Flutter-адаптер, дизайн-токены | незакрытый трек | `findings/planning-audit.md:39` (`planning/research/renderers.md` Part A, `next-roadmap.md` Phase 5) | вне скоупа: трек `clients/*` (D1) | Весь предмет — `clients/*`; wire-формат, который замораживает этот план, уже покрыт `P2.3`/`P2.5` |
| OQ-planning-3 | Conformance/golden testing: spec+YAML-фикстуры, Vue frozen reference, сертификация React/Flutter, matrix-CI | незакрытый трек | `findings/planning-audit.md:40` (`planning/research/renderers.md` Part B) | вне скоупа: трек `clients/*` (D1) | Харнес и фикстуры живут в `clients/*`, вне предмета freeze |
| OQ-planning-4 | Voice срезы 3–6 (async normalize→Opus, byte-range streaming, транскрипция, audio-модерация, resumable upload) не реализованы | незакрытый трек | `findings/planning-audit.md:41` (`planning/research/voice.md`, `next-roadmap.md` Phase 2) | вне скоупа: работы после freeze | Новые срезы функциональности `packages/voice`, не решение о поверхности/схеме/структуре — предмет отдельного плана после freeze (ROADMAP Remaining) |
| OQ-planning-5 | Tamper-resistance `duration_ms`: клиент ре-эхоит upload-meta при send — нужен re-probe из storage или подпись upload-meta | незакрытый трек | `findings/planning-audit.md:42` (`next-roadmap.md` Phase 2, slice-1 note) | P7.3 | Конкретный класс дефекта (доверие клиентскому значению) с нужной мерой — ровно предмет реестра рисков и мер P7.3 |
| OQ-planning-6 | Идемпотентность `ExtensionActionService` на shared cache store (redis/database) для мульти-воркера + warn-once на array/null | незакрытый трек | `findings/planning-audit.md:43` (`next-roadmap.md` Phase 6, ⏳ DEFERRED); дублируется `findings/00-memory-canon.md:165-166` (follow-up 6) | P4.4 | P4.4 — идемпотентность и конкурентность: скоуп cache-стора для этого механизма буквально предмет item'а |
| OQ-planning-7 | `message_rejected`: reason как машинно-читаемый `error`-код (осознанное версионируемое изменение контракта) | незакрытый трек | `findings/planning-audit.md:44` (`next-roadmap.md` Phase 7, `ROADMAP.md` Review follow-ups); дублируется `findings/00-memory-canon.md:168-169` (follow-up 8) | P2.5 | REST-контракт item P2.5 явно владеет кодами ошибок конверта — новый машинный reason-код меняет именно его |
| OQ-planning-8 | Search-hydration re-scope по channel id для внешних scalar-id драйверов (Meili/Manticore) | незакрытый трек | `findings/planning-audit.md:45` (`ROADMAP.md`, `next-roadmap.md` Phase 7); дублируется `findings/00-memory-canon.md:170` (follow-up 9) | P2.1 | Поведение контракта `SearchDriver` (`CON-11`) для внешних реализаций — ревизия контрактов P2.1 |
| OQ-planning-9 | `client_message_id` в broadcast `message.created` (+ рассмотреть `toOthers`) для zero-flicker reconcile | незакрытый трек | `findings/planning-audit.md:46` (`ROADMAP.md`, UI-driven); частично дублируется `findings/00-memory-canon.md:172-173` (follow-up 11) | P2.3 | Событийный/broadcast-payload контракт (аддитивность) — прямой предмет P2.3 |
| OQ-planning-10 | UI-SDK U4+: shells, дизайн-токены/темы, override-реестр, полная анатомия сообщения, виртуализация, i18n/RTL, Inertia SSR, `@chatom/widget`, Playwright e2e, React-адаптер | незакрытый трек | `findings/planning-audit.md:47` (`ROADMAP.md`, `planning/ui-sdk-plan.md` §8) | вне скоупа: трек `clients/*` (D1) | Целиком UI/View SDK — отдельный трек по D1 |
| OQ-planning-11 | OQ-UI-5/6/7/9 (дизайн-система vs FlexCRM, выбор стора, SSR/Inertia-специфика, дашборд/операторский слой) | незакрытый трек | `findings/planning-audit.md:48` (`planning/ui-sdk-plan.md` §9) | вне скоупа: трек `clients/*` (D1) | Все четыре вопроса — решения UI-SDK, вне PHP-поверхности |
| OQ-planning-12 | Forum срез 9 (SEO/SSR): SSR topic/category-страницы, canonical `/t/{id}-{slug}`, JSON-LD, sitemaps | незакрытый трек | `findings/planning-audit.md:49` (`planning/forum-package-plan.md` слайс 9) | вне скоупа: работы после freeze | Новая функциональность forum, не решение о замораживаемой поверхности |
| OQ-planning-13 | Forum срез 10 (nested mode) — deferred, гейтится продуктовой нуждой | незакрытый трек | `findings/planning-audit.md:50` (`planning/forum-package-plan.md` слайс 10) | вне скоупа: работы после freeze | Уже осознанно отложено самим recon-документом продуктовой нуждой |
| OQ-planning-14 | Threads v2 (поведение/агрегации/UX поверх существующих колонок `parent_id`/`thread_root_id`/`reply_count`) | незакрытый трек | `findings/planning-audit.md:51` (`ROADMAP.md`, `draft/Открытые вопросы` OQ-OSS-2) | вне скоупа: работы после freeze | Колонки уже зафиксированы в v1 (D14, `findings/00-memory-canon.md` D-таблица); поведение/UI — явно v2, после freeze |
| OQ-planning-15 | Пакет-мост `chatom-botkit` (bot-агенты как `Chatable`; seam в ядре готов) | незакрытый трек | `findings/planning-audit.md:52` (`chatom-build-plan.md` §1.6, `ROADMAP.md`) | вне скоупа: работы после freeze | Отдельный консьюмер-пакет вне `Related Packages` этого плана (`core`/`forum`/`poll`/`voice`); `research/03-planning-verdicts.md` строка `chatom-build-plan.md` уже фиксирует его вне скоупа |
| OQ-planning-16 | `chatom/filament` (дашборд) — когда и в OSS ли (OQ-OSS-4) | незакрытый трек | `findings/planning-audit.md:53` (OQ-OSS-4, `ROADMAP.md`) | вне скоупа: работы после freeze | Отдельный пакет вне `Related Packages`; `research/03-planning-verdicts.md` строка `draft/Открытые вопросы (Chatom).md` уже адресует сюда |
| OQ-planning-17 | OQ-OSS-3: референс-setup Reverb (docker compose) как fallback для corex/messenger — или достаточно доков | незакрытый трек | `findings/planning-audit.md:54` (`draft/Открытые вопросы (Chatom).md`) | P8.1 | Вопрос по существу документационный (нужен ли dev-стенд в доках) — приёмный реестр `DOC-*`/покрытие P8.1 |
| OQ-planning-18 | Release-трек: теги/Packagist/example-app, governance-доки; CHANGELOG до сих пор `[Unreleased]` | незакрытый трек | `findings/planning-audit.md:55` (`next-roadmap.md` Phase 7, `ROADMAP.md` Release) | P8.3 | Момент объявления `1.0.0` и релизный процесс — прямой предмет P8.3 |
| OQ-planning-19 | Тесты на per-panel storage/search driver overrides + `selectMembers` granular-селектор `@chatom/client` + dist-vs-src alias для playground e2e | незакрытый трек | `findings/planning-audit.md:56` (`ROADMAP.md` Review follow-ups); частично дублируется `findings/00-memory-canon.md:172-173` (follow-up 11, `selectMembers`) | P5.3 | Владелец — тестовый пункт (per-panel driver override coverage), решается порогами/составом гейтов P5.3; `selectMembers`/dist-alias — clients/*, вне скоупа (упомянуто здесь как вторичная часть пункта) |
| OQ-planning-20 | Phase 4 (playground live poll verification через Playwright MCP) — подтверждения выполнения нет | незакрытый трек | `findings/planning-audit.md:57` (`next-roadmap.md` Phase 4) | вне скоупа: работы после freeze | Верификационная задача над `clients/playground`, не решение о поверхности; не блокирует freeze |

**Проверка полноты:** все 20 пунктов имеют адресата; 9 ушли в фазы (`P2.1`, `P2.3`,
`P2.5`, `P4.4`, `P5.3`, `P5.5`, `P7.3`, `P8.1`, `P8.3`), 11 — вне скоупа (4 — трек
`clients/*` по D1: OQ-planning-2/3/10/11; 7 — работы после freeze: OQ-planning-4/12/13/14/15/16/20).

## CONTRA-* — противоречия между документами `planning/`

Нумерация по порядку буллетов раздела «Противоречия между документами `planning/`»
(`findings/planning-audit.md`). **Поправка к recon:** заголовок раздела/фронт-материя
плана называет число «8»; фактический подсчёт буллетов на дереве —
`awk '/^## Противоречия между документами planning\/$/{f=1;next} /^## /{f=0} f' plans/2026.07.26-CHATOM-API-FREEZE/findings/planning-audit.md | grep -c '^- '`
→ **9** (на `45e14d5`). Девятый буллет (ROADMAP.md «Documentation — in progress») не
предусмотрен исходным счётом item'а — воспроизводимое расхождение того же класса, что
D12/D6 (recon недосчитал), не эскалация: девятая строка заведена дополнительно
(`CONTRA-9`), нумерация 1–8 не переопределена, значит Validation item'а (`seq 1 8`)
проходит без изменений формы.

| Тег | Суть (1 строка) | Класс | Источник | Адресат | Почему туда |
|---|---|---|---|---|---|
| CONTRA-1 | `ADR-006`/`draft/ChatPanel.md` черновой механизм `ChatPanel::make()->extraColumns()` прямо забракован `chatom-build-plan.md`, но draft-файлы остались без пометки «superseded» | док↔док | `findings/planning-audit.md:74` | P7.4 | Оба файла уже получили вердикт `выкинуть` в P0.1 (`research/03-planning-verdicts.md` строки `draft/ChatPanel.md`, `draft/ADR/ADR-006…`) — физическая судьба (снос без отдельной пометки, т.к. файл целиком уходит) решается там |
| CONTRA-2 | `draft/Package Structure.md` (тех-слойное дерево, `message_reads`-модель, фасад `ChatomIo`) vs факт кода (доменная структура Unit R3, курсор на `ChannelMember`, фасад `Chatom`) | код↔док | `findings/planning-audit.md:75` | P4.1 | Расхождение содержит и структурный, и схемный компонент; структура уже канонизирована `findings/00-memory-canon.md` §4 (владелец подтвердил tech-папки-в-корне+доменные подпапки, «новый план не имеет права тихо переигрывать») — P4.1 подтверждает схемную часть (нет отдельной `message_reads`), физическая судьба файла — `P7.4` (уже решено P0.1) |
| CONTRA-3 | `draft/Package Analysis.md`: рекомендация `spatie/laravel-model-states` для `MessageStatus` не принята — в коде обычный enum | код↔док | `findings/planning-audit.md:76` | P4.1 | Подтверждение design-выбора «enum, не state-пакет» для `MessageStatus` — предмет схемного/модельного вердикта P4.1 (`MOD-03`); файл — `выкинуть` уже по P0.1 |
| CONTRA-4 | `draft/Открытые вопросы`: Polls «add-on, не в ядре» vs `chatom-build-plan.md` «отдельный пакет `chatom/polls`» vs факт: `packages/poll` живёт в монорепо как dogfood extension-фреймворка | док↔док | `findings/planning-audit.md:77` | D11 (решено) | Граница ядра/feature-пакетов (в т.ч. судьба poll как dogfood-примера extension-механизма) — закрытый гейт D11 (вариант C); дублирующий отдельный адресат не заводится, ссылка на D# по правилу item'а |
| CONTRA-5 | `ui-sdk-plan.md` §8 (роадмап React-first v0.1–0.3) vs решение владельца в том же файле §9 «OQ-UI-1 → Vue-first» — тело роадмапа не переписано | док↔док | `findings/planning-audit.md:78` | вне скоупа: трек `clients/*` (D1) | Переупорядочение фаз UI-SDK-роадмапа под Vue-first — редакция документа вне PHP-поверхности; `research/03-planning-verdicts.md` уже адресует сам файл (`переносится`, физическая судьба `P7.4`) |
| CONTRA-6 | `forum-package-plan.md` (таблицы `forum_message_revisions`, `forum_topic_daily_stats`, «Top по Discourse-роллапам») vs реализация: обе таблицы отсутствуют; терминологический дрейф `best_score`/`top_score` | код↔док | `findings/planning-audit.md:79` | P4.1 | Решить, строятся ли эти две таблицы (`GAP-13` продолжает этот пункт с учётом «Нереализованные решения» item 4/5) — вопрос схемы, владелец P4.1 |
| CONTRA-7 | `draft/Architecture_Chatom.md` («RedisPresenceStore/…, `message_reads`») vs код: presence реализован (Redis/Cache/Array), модель прочтений другая; черновик числит Vue/Flutter SDK «отдельные репо» vs факт — полиглот-монорепо `clients/` | код↔док | `findings/planning-audit.md:80` | P7.4 | Файл уже `выкинуть` по P0.1 (заменён `chatom-build-plan.md` и кодом); содержательные части (presence, read-state) уже отражены в `findings/00-memory-canon.md` §3 и код-факте, отдельного вердикта не требуют |
| CONTRA-8 | `ADR-001` (трейт `InteractsWithChatom` как default path) vs код: трейта нет, `Chatable.php:9` docblock на него ссылается — противоречие «док ↔ код» внутри самого ядра | код↔док | `findings/planning-audit.md:81` | P2.2 | Судьба трейта — открытое design-решение о составе точки входа консьюмера (реализовать `InteractsWithChatom` DX-хелпер либо снять docblock-ссылку) — предмет фасадного item'а P2.2; тот же вопрос — «Нереализованные решения» item 1, дубль не заводится отдельным `GAP-*` |
| CONTRA-9 | `ROADMAP.md` «Documentation — in progress» частично устарел: двуязычный VitePress уже покрывает features/guide/reference — пункт нуждается в сужении до реального остатка | код↔док | `findings/planning-audit.md:82` | P8.1 | Приёмный реестр `DOC-*`/покрытие `COV-*` P8.1 — прямой владелец переоценки, что реально осталось незадокументированным |

## GAP-* — собственные находки

Источники: три call-out'а из самого реестра `root/baseline-surface.md` (P0.2), десять
пунктов «Нереализованные решения/идеи» и четырнадцать known follow-ups
`findings/00-memory-canon.md` §6, за вычетом дублей с `OQ-planning-*` выше (follow-ups
6/8/9/11 совпадают с `OQ-planning-6/7/8/9` и `19` — отдельных строк не заводят).

| Тег | Суть (1 строка) | Класс | Источник | Адресат | Почему туда |
|---|---|---|---|---|---|
| GAP-01 | Доменная утечка forum→core: `ChannelAction` (`ENUM-02`) несёт форумные экшены `CreateTopic`/`AcceptAnswer`/`ManageTags` в core-enum'е | код↔философия | `root/baseline-surface.md` ENUM-02; `packages/core/src/Enums/ChannelTypes/ChannelAction.php:12` | P1.5 | P1.5 явно закрывает «enum классификации 14 обращений `forum`→ядро» (§3 Routing item'а) — это ровно тот enum |
| GAP-02 | Doc-drift фасада: `pins()` (`FAC-04`) не задокументирован в `@method`-блоке `Chatom\Facades\Chatom` | код↔док | `root/baseline-surface.md` FAC-04; `packages/core/src/Chatom.php:54` | P2.2 | Фасад — предмет P2.2 (docblock-паритет явно в Routing-обосновании item'а) |
| GAP-03 | Зарезервированный, но не читаемый config-ключ: `moderation.new_member_trust_level` (`CFG-F-05`) объявлен, кодом не читается (docblock `forum.php:96-104`) | код↔док | `root/baseline-surface.md` CFG-F-05; `packages/forum/config/forum.php:94` | P2.4 | Config-контракт (полный список ключей + что реально действует) — предмет P2.4 |
| GAP-04 | `MakeExtensionCommand`: double vendor-prefix — slug `chatom.poll` даёт `chatom_chatom_poll_extensions` (в `poll` исправлено вручную) | незакрытый трек | `findings/00-memory-canon.md:156-157` | вне скоупа: отдельный план исполнения по ТЗ P7 | Точечный код-дефект генератора, не решение о поверхности/схеме — правится исполняющим планом P7 |
| GAP-05 | `packages/poll/tests/Support/Poll/PollTestCase.php` — dead code (YAGNI), удалить если нет spin-off | незакрытый трек | `findings/00-memory-canon.md:158-159` | вне скоупа: отдельный план исполнения по ТЗ P7 | Чистка мёртвого кода — механическая правка, не design-решение |
| GAP-06 | Dotted extension slug (`chatom.poll`) не читается через `config()` dot-notation (`chatom->poll`) — registry итерирует массив, gotcha не задокументирован | код↔док | `findings/00-memory-canon.md:160-161` | P2.6 | Реестр extension points и его контракт — P2.6; ограничение слага — часть контракта расширяемости, который P2.6 фиксирует |
| GAP-07 | `MakeExtension --source` print-only (не вшит в стаб); `--force` не подчищает старую миграцию (нет паритета с `make-panel`) | незакрытый трек | `findings/00-memory-canon.md:163-164` | вне скоупа: отдельный план исполнения по ТЗ P7 | Код-дефект генератора, не открытое решение о поверхности |
| GAP-08 | `ExtensionActionController` — устаревший docblock | код↔док | `findings/00-memory-canon.md:167` | вне скоупа: отдельный план исполнения по ТЗ P7 | Точечная правка docblock'а внутри уже утверждённого контроллера — механическая, исполняющий план P7 |
| GAP-09 | `AttachmentService` path — от резолвнутой панели (требует подтверждения/документирования, не проверено этим item'ом) | незакрытый трек | `findings/00-memory-canon.md:171` | вне скоупа: отдельный план исполнения по ТЗ P7 | Верификационная заметка над кодом, не поверхностное решение — проверяется в исполняющем плане |
| GAP-10 | Per-viewer `voted` не выводится на свежем READ (OQ#4 research/projection.md) — нужен batched-in-read projection-хук | код↔память | `findings/00-memory-canon.md:162` | P2.6 | Контракт `ProvidesViewerProjection` (`CON-15`/`EXT-14`) — часть реестра extension points P2.6, где решается механика projection-хуков |
| GAP-11 | Push-драйвер FCM/APNs отсутствует (сейчас только `NullPushDriver`, `DRV-04`) | незакрытый трек | `findings/planning-audit.md:62` («Нереализованные решения» item 2) | вне скоупа: работы после freeze | Новая реализация драйвера — feature-работа поверх уже утверждённого контракта `PushDriver` (`CON-10`), не решение о поверхности |
| GAP-12 | Opt-in scale levers не реализованы: PG declarative partitioning `messages`; broadcast/announcement-каналы без per-member строк | незакрытый трек | `findings/planning-audit.md:63` («Нереализованные решения» item 3) | P4.6 | P4.6 — прямой предмет: партиционируемость + upgrade-path (`SCHEMA-1`/`SCHEMA-2`) |
| GAP-13 | Message-edit history (таблица истории правок) не реализована (сейчас только `edited_at`+событие); форумные `forum_message_revisions`/`forum_topic_daily_stats` тоже нет | незакрытый трек | `findings/planning-audit.md:64-65` («Нереализованные решения» items 4–5); пересекается с `CONTRA-6` | P4.1 | Схемное решение «нужна ли история правок» — предмет core-схемы P4.1; владелец тот же, что `CONTRA-6` (не дублируется отдельным вердиктом) |
| GAP-14 | Thumbnail-генерация изображений (`intervention/image`) и resumable/TUS upload не реализованы (`draft/Roadmap.md` v0.4) | незакрытый трек | `findings/planning-audit.md:66` («Нереализованные решения» item 6); также `research/03-planning-verdicts.md` строка `draft/Roadmap.md` | вне скоупа: работы после freeze | Новая функциональность attachments, не решение о замораживаемой поверхности |
| GAP-15 | «Идея идеальной системы» dev-loop (env-preflight, риск-адаптивный гейт, `[POSSIBLE-DEFECT]`-правило test-writer'а) внедрена частично | незакрытый трек | `findings/planning-audit.md:67` («Нереализованные решения» item 7) | вне скоупа: работы после freeze | Процесс/тулинг разработки (swissknifeman), не публичная поверхность/схема/структура пакета chatom — предмету плана не принадлежит содержательно, ближайшая легальная корзина — деферред-работа |
| GAP-16 | Обещанная миграция `planning/` в VitePress и удаление `draft/` (преамбула `chatom-build-plan.md`) | незакрытый трек | `findings/planning-audit.md:68` («Нереализованные решения» item 8) | P7.4 | Уже исполнено по существу этим заходом (P0.1 вынес вердикт и адресата P7.4 по каждому файлу `planning/`); отдельного решения не требует — ссылка на уже назначенного владельца |
| GAP-17 | Плагин-контракт панели v2 (Rule of Three) — сознательно отложен | незакрытый трек | `findings/planning-audit.md:69` («Нереализованные решения» item 9) | вне скоупа: работы после freeze | Уже осознанно отложенное решение (`chatom-build-plan.md` F6, «Rule of Three» ещё не набрана) — post-freeze work по построению |
| GAP-18 | Мульти-DB per-connection панели (OQ9) — отложено «later» | незакрытый трек | `findings/planning-audit.md:70` («Нереализованные решения» item 10) | вне скоупа: работы после freeze | Уже осознанно отложенное решение `chatom-build-plan.md` (финализация) |
| GAP-19 | Doc-drift: `docs/`/`ROADMAP.md` говорят `pnpm`, фактически `clients/` — npm workspaces | код↔док | `findings/00-memory-canon.md:174` | P8.1 | Приёмный реестр документации/покрытия P8.1 — точечная фактическая правка страницы |
| GAP-20 | Неотслеживаемый мусор в корне репо: `u4a-playground-*.png`, `u4b-*.png`, `u4c-*.png`, `slice2-*.png` | незакрытый трек | `findings/00-memory-canon.md:175-176` | P7.4 | Физическая гигиена репозитория — тот же класс работ, что снос `planning/draft/**`, владелец P7.4 |

**Проверка полноты:** 20 собственных находок; 10 адресованы фазам (`P1.5`, `P2.2`×2
(GAP-02/родственный CONTRA-8), `P2.4`, `P2.6`×2, `P4.1`, `P4.6`, `P7.4`×2, `P8.1`×2), 10 —
вне скоупа (5 — отдельный план по ТЗ P7 (GAP-04/05/07/08/09), 5 — работы после freeze
(GAP-11/14/15/17/18)).

## Итоговая сводка (49 пунктов)

| Категория | Пунктов | Ушло в фазы | Вне скоупа: `clients/*` (D1) | Вне скоупа: после freeze | Вне скоупа: план P7 | Ссылка на D# |
|:--|--:|--:|--:|--:|--:|--:|
| OQ-planning-1…20 | 20 | 9 | 4 | 7 | 0 | 0 |
| CONTRA-1…9 | 9 | 7 | 1 | 0 | 0 | 1 |
| GAP-01…20 | 20 | 10 | 0 | 5 | 5 | 0 |
| **Итого** | **49** | **26** | **5** | **12** | **5** | **1** |

Ни один унаследованный вопрос, противоречие или собственная находка не остались без
адресата; расширять список из трёх легальных причин «вне скоупа» самовольно этот артефакт
не пытался — везде использованы ровно `clients/*` (D1), «работы после freeze» либо
«отдельный план исполнения по ТЗ P7» (Implementation Rules item'а).
