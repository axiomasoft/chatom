# Reference: block/buzz — глубокий добор

Дополняет `findings/ref-block-buzz.md` (не заменяет его). Первый разбор шёл по README /
ARCHITECTURE.md / NIP-RS.md / 0001_initial_schema.sql и оставил 6 пометок `[UNVERIFIED]` и
9 непокрытых осей. Здесь они закрыты чтением исходников.

## Метод и провенанс

| Параметр | Значение |
|:--|:--|
| Источник | `git clone --depth 1 https://github.com/block/buzz` |
| Коммит | `dd222a509b156ba52ed3219e895d7bf1cf322c92` («Refine mobile settings and themes (#2844)») |
| Дата коммита / обращения | **2026-07-26** |
| База URL цитат | `https://github.com/block/buzz/blob/dd222a5/<путь>#L<строка>` |
| Способ | чтение файлов клона (7 параллельных искателей по осям), не веб-поиск и не пересказ по памяти |

**Датировка цитат.** Все ссылки в этом документе указывают на пиннутый коммит `dd222a5`
(2026-07-26) — дата у каждого факта одна и та же и повторно у строк не дублируется. Ссылка
на строку валидна только для этого коммита; `main` уходит вперёд.

**Легенда вердиктов** (столбец «Вердикт для chatom»):

| Знак | Смысл |
|:--|:--|
| ✅ | заимствовать как есть (механизм переносим на Laravel/Postgres) |
| 🔁 | заимствовать идею, механизм у нас иной |
| ✔️ | **у chatom уже есть** — находка подтверждает наш выбор внешним прецедентом |
| ⚠️ | грабли/антипаттерн: учесть, чтобы НЕ повторить (в т.ч. там, где chatom уже наступил) |
| ⛔ | не наш кейс |

Адресат-фаза указывается по мастер-плану (`phases/P0.md`…`P8.md`).

---

## 0. Поправки и закрытие `[UNVERIFIED]` из `ref-block-buzz.md`

Существующий файл не переписывается; ниже — дельта к нему.

| № | Утверждение в `ref-block-buzz.md` | Что показал код | Действие |
|:--|:--|:--|:--|
| 1 | §3: «Лимиты: Max frame size: 65,536 bytes» (цитата ARCHITECTURE.md) | Дока устарела относительно кода: [`ARCHITECTURE.md:161`](https://github.com/block/buzz/blob/dd222a5/ARCHITECTURE.md#L161) действительно говорит 65 536, но [`config.rs:14`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/config.rs#L14) — `pub const DEFAULT_MAX_FRAME_BYTES: usize = 512 * 1024;`, env `BUZZ_MAX_FRAME_BYTES`, и именно это значение отдаётся в NIP-11 как `max_message_length` ([`nip11.rs:103`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/nip11.rs#L103)). 65 536 в коде встречается в другом контексте — лимит контента push-lease конверта ([`push_lease.rs:477`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/push_lease.rs#L477)) | **Поправка**: цифра 64 KiB — из устаревшей доки, фактический дефолт 512 KiB |
| 2 | §3: «Max historical results per filter: 500» | Той же строкой доки; NIP-11 при этом рекламирует `max_limit: Some(10_000)` ([`nip11.rs:106`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/nip11.rs#L106)). Единая точка клампа REQ-`limit` в коде за отведённое время **не найдена** (в `req.rs` есть только `COUNT_FALLBACK_CANDIDATE_LIMIT = 5_000`, [`req.rs:749`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/req.rs#L749)) | **Понижаю уверенность**: расхождение docs↔NIP-11, значение 500 не подтверждено |
| 3 | §1: «`participant_hash` — по всей видимости дедупликация DM-канала … [UNVERIFIED]» | Подтверждено и уточнено — см. §1 ниже | `[UNVERIFIED]` снят |
| 4 | §1: «Удаления: `deleted_at` = tombstone; детали (NIP-09?) [UNVERIFIED]» | NIP-09 реализован, но это **один из двух** путей удаления — см. §2 | `[UNVERIFIED]` снят |
| 5 | §1: «Отдельной таблицы вложений нет … [UNVERIFIED деталь]» | Подтверждено: таблиц медиа нет вовсе, метаданные — JSON-сайдкар в S3 — см. §3 | `[UNVERIFIED]` снят |
| 6 | §4: «Используются ли gift-wrap DM в основном UX — [UNVERIFIED]» | **Нет.** Основной DM-UX — обычный канал `channel_type='dm'` с обычными `h`-тегированными событиями (kind 9/40002 и др.): подписка DM «matches every `h`-tagged event in the channel» ([`isDmNotifiableKind.ts:13-15`](https://github.com/block/buzz/blob/dd222a5/desktop/src/features/channels/isDmNotifiableKind.ts#L13-L15)), открытие DM — команда kind 41010 ([`kind.rs:447`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/kind.rs#L447)). Gift wrap 1059 поддержан как p-gated kind (принимается, пушится, исключён из FTS), но это **соседний транспорт**, не путь основного DM | `[UNVERIFIED]` снят: контент DM на сервере в открытом виде |
| 7 | §4: «отдельного device-key-management нет [UNVERIFIED по коду]» | Частично неверно: есть эфемерный kind 24134 `KIND_PAIRING` — «NIP-AB device pairing» ([`kind.rs:405`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/kind.rs#L405)); при этом **документа `docs/nips/NIP-AB.md` в репозитории нет** (каталог содержит 14 файлов, AB среди них отсутствует) | Уточнение: pairing-примитив есть, спеки нет |
| 8 | §3: «Offline-очередь исходящих — клиентская … [UNVERIFIED]» | Её **нет ни в одном клиенте** — см. §9 | `[UNVERIFIED]` снят (негативный факт) |

**Мораль поправок 1–2 для нас:** у buzz `ARCHITECTURE.md` местами отстаёт от кода. Любой
факт, который мы фиксируем в `root/` как reference, должен цитировать **код или миграцию**,
а не только повествовательную доку. Адресат: **P8.2** (фиксация reference-источников),
**P0.3** (правило доказательности gap-листа).

---

## 1. Семантика `channels.participant_hash`

### Факты

1. Хэш = **SHA-256 от лексикографически отсортированных и дедуплицированных 32-байтных
   pubkey, без разделителя**: [`dm.rs:47-58`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/dm.rs#L47-L58) —
   «Pubkeys are sorted lexicographically before hashing so that the same set of participants
   always produces the same hash regardless of input order. No separator is used because all
   pubkeys are fixed-width 32-byte values.» Инвариантность к порядку и дедуп покрыты юнит-тестами
   ([`dm.rs:524-538`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/dm.rs#L524-L538)).
2. `community_id` **в сам хэш не входит** — арендатор добавляется составным частичным
   уникальным индексом: [`0001_initial_schema.sql:104`](https://github.com/block/buzz/blob/dd222a5/migrations/0001_initial_schema.sql#L104) —
   `CREATE UNIQUE INDEX idx_channels_dm_hash ON channels (community_id, participant_hash) WHERE participant_hash IS NOT NULL;`
3. Колонка **nullable** и заполняется только у DM ([`0001_initial_schema.sql:95`](https://github.com/block/buzz/blob/dd222a5/migrations/0001_initial_schema.sql#L95)) —
   то есть это **не** первичный ключ канала: id канала остаётся обычным UUID.
4. **Состав участников DM неизменяем**: [`dm.rs:3-4`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/dm.rs#L3-L4) —
   «Participant sets are immutable -- adding a member creates a NEW DM»; исполнитель команды
   добавления участника явно создаёт новый канал ([`command_executor.rs:521`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/command_executor.rs#L521)).
5. Размер набора — **от 2 до 9** участников ([`dm.rs:107-116`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/dm.rs#L107-L116)), то есть
   «direct» покрывает и групповой личный чат, а не только пару.
6. «Удаление участника» из DM отсутствует как операция; вместо него **per-viewer скрытие** —
   `hide_dm`/`unhide_dm` пишут `channel_members.hidden_at`, канал и хэш не трогаются
   ([`dm.rs:397-449`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/dm.rs#L397-L449)). Отдельный NIP описывает это как
   presentation-state, а не membership: [`NIP-DV.md`](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-DV.md) («DM Visibility»,
   relay-scoped per-viewer снапшот kind 30622).
7. Идемпотентность входа: `open_dm` сначала ищет без транзакции, при находке снимает своё
   `hidden_at` и возвращает существующий канал ([`dm.rs:377-387`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/dm.rs#L377-L387)); `create_dm`
   повторяет поиск **внутри** транзакции ([`dm.rs:130-155`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/dm.rs#L130-L155)).
   Свойство зафиксировано в комментарии другого модуля: «`open_dm` is participant-hash idempotent»
   ([`moderation_notices.rs:98`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/moderation_notices.rs#L98)).
8. Гонка «двое создают один DM одновременно» **не закрыта в приложении** — нет `FOR UPDATE`,
   нет `SERIALIZABLE`, INSERT идёт без `ON CONFLICT` ([`dm.rs:128-178`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/dm.rs#L128-L178)); проигравший
   получает нарушение уникального индекса, ошибка всплывает наверх, внешняя транзакция не
   коммитится, повтор — на клиенте `[вывод]`. Целевого retry на `23505` для этого индекса в коде нет.

### Вердикт для chatom

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| Хэш отсортированного набора участников как ключ дедупликации direct-канала | ✔️ **уже есть**: `ChannelService::directChannelId()` = `Uuid::uuid5(DIRECT_NAMESPACE, implode(':', sort([a,b])))` (`packages/core/src/Services/Channels/ChannelService.php:408-415`) — та же идея, другой хэш | P4 (зафиксировать как инвариант схемы) |
| **Хэш в ОТДЕЛЬНОЙ колонке с partial unique index, а не в роли PK** | ✅ **заимствовать** — это прямое лечение нашей известной боли: chatom кладёт хэш В id канала, из-за чего direct-каналы недоступны на не-uuid id-стратегиях и бросается `DirectChannelsUnsupportedException`. Колонка `participant_hash` + `unique(participant_hash) where participant_hash is not null` развязывает «ключ канала» и «дедупликацию набора»: id остаётся нативным для ULID/bigint-панелей | **P4** (схема; ломающая правка — значит и **P2.7** SemVer) |
| Набор участников direct-канала **иммутабелен**; «добавить участника» = новый канал | 🔁 **решить явно**: у chatom `direct` создаётся `frozen: true`, но правило «состав неизменяем» нигде не записано как доменный инвариант | **P1** (доменная модель), **P2.1** |
| Групповой direct 2..9 участников на том же механизме | 🔁 идея переносима (хэш от N id), но нужен явный лимит N и решение, отдельный ли это тип канала | **P1**, **P4** |
| `hidden_at` (скрыть у себя) ≠ `removed_at`/`left_at` (выйти) | ✅ у chatom есть `left_at`, но нет per-viewer «скрыть чат» — а это разная семантика: скрытый DM всплывает обратно при новом сообщении | **P4**, **P2.5** (REST) |
| Гонка создания закрыта только уникальным индексом, ошибка наружу | ⚠️ chatom делает лучше (двойная проверка внутри транзакции), но **тоже без `ON CONFLICT`/retry** — под гонкой отдаст 500 вместо существующего канала | **P4** (правило: find-or-create через upsert), **P5** (тест на гонку) |

---

## 2. Семантика удалений: tombstone vs NIP-09

### Факты

1. NIP-09 реализован: `KIND_DELETION = 5` ([`kind.rs:55-56`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/kind.rs#L55-L56)); удаление адресуется
   либо `e`-тегом (по id), либо `a`-тегом (по координате `kind:pubkey:d` для parameterized
   replaceable, [`event.rs:771-790`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/event.rs#L771-L790)); на входе валидируется **ровно одна**
   цель: [`ingest.rs:1972-1980`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/ingest.rs#L1972-L1980).
2. Эффект удаления — **только `deleted_at`**: [`event.rs:806-812`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/event.rs#L806-L812) —
   `UPDATE events SET deleted_at = NOW() WHERE community_id = $1 AND id = $2 AND deleted_at IS NULL`.
   Условие `AND deleted_at IS NULL` делает повторное удаление no-op.
3. **`content` не зануляется** ни на одном из трёх путей удаления (`soft_delete_event`,
   `soft_delete_event_and_update_thread`, `soft_delete_by_coordinate`) — `SET content` в
   delete-путях отсутствует `[вывод]`. Более того, есть отдельный публичный метод
   `get_event_by_id_including_deleted` с назначением «audit trails, compliance queries»
   ([`event.rs:960-965`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/event.rs#L960-L965)).
4. **Два разных пути с разной авторизацией.** NIP-09 (kind 5) — только автор (или владеющий
   человек агента): [`side_effects.rs:219-228`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L219-L228) —
   «must be event author». Модерационное удаление — **отдельный kind 9005**, автор ИЛИ
   owner/admin канала: [`side_effects.rs:548-549`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L548-L549) —
   «DELETE_EVENT: event author OR channel owner/admin». Дока прямо разделяет их:
   [`side_effects.rs:178`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L178) — «Channel admin deletions continue to use kind 9005.»
5. Модерационное удаление порождает **публичный tombstone-объект** — системное сообщение
   kind 40099 с `action_id`, `reason_code`, `public_reason`; приватная причина остаётся в
   аудите: [`schema.sql:90-92`](https://github.com/block/buzz/blob/dd222a5/schema/schema.sql#L90-L92) — «Full detail (… private reasons …)
   stays mod/audit-only; the public tombstone carries only action_id + reason_code + sanitized
   public_reason.»
6. Побочки удаления **в одной транзакции**: декремент `reply_count`/`descendant_count` c
   `GREATEST(...,0)` ([`event.rs:816-838`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/event.rs#L816-L838)); реакции целевого события
   удаляются физически ([`side_effects.rs:2211-2225`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L2211-L2225)).
7. Сводка треда после удаления **пересчитывается из БД, а не патчится инкрементально**, и
   рассылается relay-подписанным событием kind 39005 ([`side_effects.rs:710-720`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L710-L720) —
   «re-read from thread_metadata post-commit rather than incremented»).
8. Доставка подписчикам: само kind-5 событие уходит обычным fan-out'ом по топику канала
   ([`event.rs:408-421`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/event.rs#L408-L421)) — отдельного «deletion notice» нет; у kind 9005
   поверх этого летит ещё и системное сообщение 40099.
9. Hard-delete в общем случае **нет**: retention-миграция явно оговаривает
   [`0007_nip_rs_retention.sql:116-117`](https://github.com/block/buzz/blob/dd222a5/migrations/0007_nip_rs_retention.sql#L116-L117) — «Rows deleted explicitly
   through NIP-09 have no live head and remain untouched». Единственный физический DELETE — для
   kind 30078 (read-state) через триггер ([`0009_nip_rs_database_guards.sql:77-106`](https://github.com/block/buzz/blob/dd222a5/migrations/0009_nip_rs_database_guards.sql#L77-L106)).
10. **GDPR/erasure отсутствует как понятие** — слов `GDPR`/`erasure` нет ни в коде, ни в
    миграциях, ни в доках (негативная находка).

### Вердикт для chatom

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| Разделение «удаление автором» и «удаление модератором» на **два разных контракта** с разной авторизацией и разным видимым следом | ✅ у chatom один `MessageService::delete($message, $actor, DeleteScope)` — scope описывает видимость (`self`/`everyone`), но **не источник полномочия**; модерационное удаление неотличимо от авторского в событии `MessageDeleted` | **P2.1/P2.3** (публичная поверхность + событийный контракт) |
| Публичный tombstone с `reason_code` + санированной публичной причиной, приватная причина только в аудите | ✅ дёшево и сильно повышает объяснимость модерации | **P2.3**, **P4** (таблица модерационных действий) |
| Идемпотентность удаления через `AND deleted_at IS NULL` в самом UPDATE | ✅ ✔️ Laravel `SoftDeletes` даёт это не бесплатно (повторный `delete()` перепишет `deleted_at`) — зафиксировать правило явно | **P4**, **P5** |
| Счётчики треда правятся **в той же транзакции**, а сводка — **пересчёт из БД после коммита**, не инкремент | ✅ прямая рекомендация для `messages.reply_count` / `channels.member_count` / `reaction_summary` chatom: инкрементальный патч в broadcast расходится с БД под конкурентными удалениями | **P4** (дисциплина денормализации), **P2.3** |
| `content` не зануляется; есть отдельный «read including deleted» для аудита | 🔁 решение chatom должно быть **явным**: soft-delete сохраняет тело (нужен аудит) или зачищает (нужен GDPR). Сейчас в chatom это не решено, а `SoftDeletes` по умолчанию хранит тело | **P4** + запись в `open-questions.md` |
| Отсутствие GDPR-erasure в зрелом продукте от Block | ⚠️ не оправдание: для chatom как **пакета** нужна хотя бы точка расширения «стереть контент пользователя», иначе консьюмер допиливает ядро | **P2.6** (extension points), **P8** (докам — раздел про удаление данных) |
| Удаление доставляется как обычное событие того же потока | ✔️ у chatom `MessageDeleted` broadcast — тот же паттерн | — |

---

## 3. Модель медиа и вложений (Blossom, `buzz-media`)

### Факты

1. HTTP-поверхность — **три точки**: `PUT /upload` (BUD-02), legacy-алиас `PUT /media/upload`,
   `GET|HEAD /media/{sha256_ext}` (BUD-01): [`media.rs:3-7`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/api/media.rs#L3-L7),
   роутинг [`router.rs:39-43`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/router.rs#L39-L43). `DELETE`, `/list`, `/mirror`
   из Blossom **не реализованы**.
2. Авторизация загрузки — **Blossom kind 24242 auth-событие (BUD-11)**, не NIP-98:
   [`auth.rs:1`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/auth.rs#L1). Проверяются подпись, kind, тег `t` (`upload`/`get`),
   `expiration` в будущем, `created_at` не из будущего (допуск 5 с), тег `server` против
   bound-host ([`auth.rs:31-141`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/auth.rs#L31-L141)). Верхняя граница возраста токена —
   600 с для буферизованных загрузок, 3600 с для видео и чтения.
3. Обязателен заголовок `X-SHA-256`, который должен совпасть с тегом `x` auth-события **до
   чтения тела** ([`media.rs:179-201`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/api/media.rs#L179-L201)); после приёма тела сервер
   **сам** считает `Sha256::digest` и повторно сверяет ([`upload.rs:81-89`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/upload.rs#L81-L89)) —
   заявленному хэшу не доверяют.
4. Ключ объекта = `{sha256}.{ext}` ([`upload.rs:91`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/upload.rs#L91)) —
   content-addressed; повторная загрузка того же sha256 короткозамыкается, если существуют
   и blob, и сайдкар ([`upload.rs:94-129`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/upload.rs#L94-L129)). Превью — отдельный ключ
   `{sha256}.thumb.jpg` ([`upload.rs:532`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/upload.rs#L532)).
5. **Таблиц медиа в БД нет вообще.** Метаданные — JSON-сайдкар в том же бакете:
   `_meta/{community}/{sha256}.json` ([`storage.rs:183-190`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/storage.rs#L183-L190)); опционально
   per-event запись загрузки `_uploads/{community}/{sha256}/{event_id}.json`
   ([`upload_record.rs:181-182`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/upload_record.rs#L181-L182)). Единственный след медиа в схеме —
   `reports.target_blob_sha256` ([`0006_moderation.sql:22-25`](https://github.com/block/buzz/blob/dd222a5/migrations/0006_moderation.sql#L22-L25)).
6. **Сайдкар — гейт доступа**: байты blob'а могут быть operator-global и общими между
   арендаторами, а видимость определяется наличием community-scoped сайдкара
   ([`multi-tenant-conformance.md:52`](https://github.com/block/buzz/blob/dd222a5/docs/multi-tenant-conformance.md#L52)); чтение сначала проверяет сайдкар:
   [`media.rs:628-635`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/api/media.rs#L628-L635) — «Sidecar gate FIRST — reject before any blob I/O.
   Storage is not authoritative.»
7. Вложение в сообщении — тег **`imeta`** с allowlist ключей
   `url, m, x, size, dim, blurhash, alt, thumb, fallback, duration, bitrate, image, filename`
   ([`imeta.rs:11-14`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/imeta.rs#L11-L14)). Сервер кросс-проверяет `url`↔`x`↔`m`
   ([`imeta.rs:177-195`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/imeta.rs#L177-L195)) и HEAD'ит реальный объект и сайдкар,
   сверяя заявленные `size`/`m`/`duration` с фактическими ([`imeta.rs:209-255`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/imeta.rs#L209-L255)).
8. Лимиты: image 50 MB, gif 10 MB, video 500 MB, file 100 MB
   ([`config.rs:630-645`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/config.rs#L630-L645)); загрузок 30/мин на (community, pubkey),
   глобальный семафор 8 одновременных и 2 на pubkey ([`config.rs:663-680`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/config.rs#L663-L680)).
9. Тип определяется **магическими байтами** (`infer`), не заголовком: whitelist для картинок —
   ровно 4 типа ([`validation.rs:15`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/validation.rs#L15)); для generic-файлов —
   deny-list активных типов (`text/html`, `image/svg+xml`, JS, исполняемые)
   ([`validation.rs:75-92`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/validation.rs#L75-L92)).
10. Картинки с метаданными (EXIF/XMP/PNG-text вне allowlist) **отклоняются целиком**
    (fail-closed), а не зачищаются: [`validation.rs:487-500`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/validation.rs#L487-L500). Есть cap
    25 мегапикселей против image-bomb ([`validation.rs:269-271`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/validation.rs#L269-L271)); видео
    валидируется структурно как ISO-BMFF ([`validation.rs:832-900`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/validation.rs#L832-L900)).
11. Отдача файла — **всегда прокси через релей** со стримингом и byte-range, presigned URL не
    выдаётся ([`media.rs:604-702`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/api/media.rs#L604-L702)). GET по умолчанию **публичен**;
    авторизация чтения включается флагом `require_media_get_auth` (default `false`,
    [`media.rs:496-498`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/api/media.rs#L496-L498)).
12. Известные дыры, признанные в коде: персистентных квот по объёму нет
    ([`media.rs:303-304`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/api/media.rs#L303-L304) — «TODO(v2): Add persistent per-pubkey storage
    quotas»); GC осиротевших блобов нет — часовой sweep только считает метрики
    ([`upload.rs:135-140`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-media/src/upload.rs#L135-L140), [`storage_sweep.rs:1-18`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/storage_sweep.rs#L1-L18));
    антивируса нет.
13. Иконка воркспейса идёт **другим путём**: команда kind 9033, значение — URL или инлайн
    `data:image/*`, хранится в колонке `communities.icon`
    ([`0003_community_icon.sql:1-12`](https://github.com/block/buzz/blob/dd222a5/migrations/0003_community_icon.sql#L1-L12)).

### Вердикт для chatom

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| Content-addressed хранение (`sha256` как имя) + дедупликация одинаковых файлов | ✅ у chatom `chatom_attachments` хранит `url/size_bytes/meta`, но **нет колонки хэша** → нет дедупликации и нет способа доказать целостность | **P4** (колонка `checksum`/`sha256` + индекс), **P2.5** |
| Сервер **пересчитывает** хэш принятого тела и не доверяет клиентскому | ✅ дешёвая гарантия целостности | **P2.5**, **P4** |
| Тип по магическим байтам, а не по `Content-Type`; deny-list активных типов (`text/html`, `svg`) | ✅ у chatom `attachments.allowed_types` (по умолчанию `[]`) + `AttachmentProbe` — проверить, что валидация не опирается на присланный MIME; **`image/svg+xml` — известный XSS-вектор** | **P4**/**P2.6**, ось security для **P5** |
| Fail-closed отклонение картинок с EXIF/метаданными + cap мегапикселей | 🔁 сильная, но продуктовая политика; для пакета — точка расширения (`AttachmentProbe` уже есть), не жёсткое правило ядра | **P2.6** |
| Метаданные в сайдкаре объектного хранилища вместо БД | ⛔ не наш кейс: chatom — Laravel-пакет с Eloquent; таблица `chatom_attachments` правильнее (транзакционность, джойны, каскады) | — |
| **Сайдкар как гейт доступа: «storage is not authoritative»** | ✅ идея переносима буквально: право на файл проверяется по строке БД (принадлежность вложения сообщению, а сообщения — каналу, где состоит зритель), а не по знанию URL | **P2.5** (контракт скачивания), **P4** |
| Прокси-отдача vs presigned URL | 🔁 **развилка, которую chatom обязан решить явно**: прокси даёт авторизацию на каждом GET, но грузит PHP-воркеры; presigned дешевле, но URL утекает. Сейчас `AttachmentService` отдаёт `url` от драйвера — то есть де-факто выбран «публичный/подписанный URL» без записанного решения | **P2.5** + D-запись; **P6** (профиль нагрузки на медиа) |
| Отдельный лимит одновременных загрузок на пользователя (семафор) поверх лимита в минуту | ✅ chatom лимитирует размер и типы, но не конкурентность | **P4**/**P2.4** |
| Нет квот по объёму и нет GC-сборки осиротевших файлов (признано TODO) | ⚠️ **не повторять**: у chatom «загрузили вложение → сообщение не отправилось» даёт ровно тот же мусор. Нужна либо привязка вложения к сообщению в одной транзакции, либо джоб-чистильщик | **P4**, **P7** (работы), **P6** |
| Аватар/иконка — отдельный путь, не общий пайплайн вложений | 🔁 у chatom `channels.avatar_url` — строка; подтверждает, что смешивать аватары с вложениями не нужно | **P4** |

---

## 4. Содержимое миграций 0004–0024: индексы, партиционирование, guards, push-очереди

Разбор полного содержимого (0001 — только раздел индексов/партиций, остальное уже покрыто
первым документом).

### 4.1 Индексы — правила, а не список

1. **Все индексы ведут с ключа арендатора** `community_id` — кроме двух намеренных исключений:
   `idx_workflows_enabled (enabled, status) WHERE enabled` (планировщик обходит всех
   арендаторов сразу) и `idx_product_feedback_received` (внутренний межтенантный тул)
   ([`0001_initial_schema.sql:190-235`](https://github.com/block/buzz/blob/dd222a5/migrations/0001_initial_schema.sql#L190-L235),
   [`0017_product_feedback.sql`](https://github.com/block/buzz/blob/dd222a5/migrations/0017_product_feedback.sql)).
2. Ключевой рабочий индекс окна канала — `(community_id, channel_id, created_at DESC, id)`:
   ровно keyset-форма «tenant → контейнер → курсор → тай-брейкер».
3. Частичные индексы под конкретный сценарий, а не «на всякий случай»:
   `idx_events_parameterized … WHERE d_tag IS NOT NULL AND deleted_at IS NULL`,
   `idx_events_not_before … WHERE not_before IS NOT NULL AND deleted_at IS NULL AND delivered_at IS NULL`,
   `idx_channels_ttl_expiry … WHERE ttl_seconds IS NOT NULL AND archived_at IS NULL AND deleted_at IS NULL`.
4. GIN по тегам добавлен **отдельной миграцией** с `jsonb_path_ops` (компактнее, поддерживает
   только `@>` — единственный используемый оператор): [`0004_events_tags_gin.sql`](https://github.com/block/buzz/blob/dd222a5/migrations/0004_events_tags_gin.sql).
   В комментарии зафиксирована мотивация: до индекса ~900 мс на hop.
5. FTS — **позитивный allowlist по типу события**, причём только для свежих установок:
   [`0008_fresh_install_search_allowlist.sql:15-20`](https://github.com/block/buzz/blob/dd222a5/migrations/0008_fresh_install_search_allowlist.sql#L15-L20) —
   `CASE WHEN kind IN (0, 9, 40002, 45001, 45003) THEN to_tsvector('simple', content) ELSE NULL`.
   Существующие БД мигрируют отдельным офлайн-скриптом. Ещё две миграции (0005, 0014)
   вычёркивают из индексации новые «зашифрованные» типы, причём 0014 делает это, **читая
   текущее выражение колонки** через `pg_get_expr(...)` и оборачивая его, чтобы не потерять
   brownfield-вариант ([`0014_push_lease_fts.sql:14-32`](https://github.com/block/buzz/blob/dd222a5/migrations/0014_push_lease_fts.sql#L14-L32)).

**Вердикт для chatom.** ✅ Правило «индекс ведёт с ключа изоляции, дальше контейнер, дальше
курсор» переносится буквально: у chatom изоляция сделана панельными таблицами, поэтому ведущий
ключ — `channel_id`, и текущий `idx(channel_id, created_at)` **неполон** — нет `id` как
тай-брейкера, а он нужен для устойчивого keyset при равных `created_at`. ✅ Частичные индексы под
`deleted_at IS NULL` — прямая экономия для `chatom_messages` c SoftDeletes. 🔁 Allowlist для
поискового индекса (индексировать не все типы сообщений) — вход в `search` драйвер. ⚠️ Приём
«индексируем `content` генерируемой колонкой» упирается в то, что у chatom `content` — JSON-документ,
а не текст (есть отдельная колонка `body`) — то есть индексировать надо `body`.
Адресат: **P4** (индексы), **P2.5** (форма курсора), **P6** (проверка планов).

### 4.2 Партиционирование

1. `events` и `delivery_log` — `PARTITION BY RANGE` помесячно; партиции на старте заведены
   вручную плюс catch-all `_p_past`/`_p_future`
   ([`0001_initial_schema.sql:237-252`](https://github.com/block/buzz/blob/dd222a5/migrations/0001_initial_schema.sql#L237-L252)).
2. Будущие партиции создаёт **код приложения** (`ensure_future_partitions()` в
   `crates/buzz-db/src/partition.rs`), не `pg_partman`: allowlist таблиц + валидация суффикса
   регуляркой против DDL-инъекции, идемпотентность через проверку `pg_class` и отлов кода
   ошибки `42P17` («would overlap partition») `[вывод]`.
3. **Механизма удаления старых партиций нет** — ни `DROP`, ни `DETACH`. Retention сделан
   точечными `DELETE`/триггерами по конкретным типам событий (0007, 0019) `[вывод]`.
4. Следствия, зафиксированные в самой схеме: ключ партиционирования обязан входить в PK
   (`PRIMARY KEY (community_id, created_at, id)`), и **FK на партиционированную таблицу не
   ставятся** — зависимые таблицы денормализуют нужные поля (комментарий в
   [`0007_nip_rs_retention.sql`](https://github.com/block/buzz/blob/dd222a5/migrations/0007_nip_rs_retention.sql): «Mentions are denormalized and do not have a
   foreign key to the partitioned events table»).

**Вердикт для chatom.** Это самый ценный блок для **P4**, потому что P4 обязан доказать
upgrade-path без ломающей миграции. Что переносится:

- ✅ **PK обязан включать ключ партиционирования.** У chatom PK = `id` (uuid7/ulid/bigint).
  Значит партиционирование `chatom_messages` по `created_at` **потребует смены PK** — то есть
  ломающей миграции, что противоречит обязательству D4. Выход, который демонстрирует buzz:
  либо составной PK `(created_at, id)` сразу, либо партиционирование по хэшу/диапазону **самого
  id** (uuid7/ulid монотонны по времени — партиционирование по диапазону id даёт временную
  локальность бесплатно и сохраняет PK). Это конкретное проектное решение, которое надо принять
  **до** заморозки схемы. **Блокирующий вход для P4.**
- ✅ **FK на партиционированную таблицу — нет.** `chatom_attachments.message_id`,
  `chatom_reactions.message_id`, `chatom_mentions.message_id` сейчас имеют FK с каскадом на
  `chatom_messages`. При переходе к партиционированию их придётся снять → это ломающая правка.
  Значит либо решаем «партиционирования не будет никогда», либо форма зависимых таблиц
  проектируется уже сейчас под жизнь без FK (мягкая ссылка + приложенческий каскад/джоб).
- 🔁 Партиции создаёт приложение (у нас — консольная команда/шедулер пакета), а не расширение
  БД: для пакета, который ставят в чужой Postgres, `pg_partman` — недопустимая зависимость.
- ⚠️ **Retention ≠ DROP PARTITION.** Даже партиционировав, buzz удаляет данные точечно. Для
  chatom это означает: обещание «партиционирование даст дешёвое удаление старого» — не
  автоматическое, его надо проектировать отдельно.

### 4.3 Guards: семь инвариантов, вбитых в БД

| Миграция | Инвариант | Механизм |
|:--|:--|:--|
| [0007](https://github.com/block/buzz/blob/dd222a5/migrations/0007_nip_rs_retention.sql) | история read-state сжимается в watermark-таблицу | `LOCK TABLE … SHARE ROW EXCLUSIVE` на время миграции + **fail-closed** `DO`-блок: при аномалии `RAISE EXCEPTION 'NIP-RS retention blocked: deleted event outranks live head'` и миграция не идёт |
| [0009](https://github.com/block/buzz/blob/dd222a5/migrations/0009_nip_rs_database_guards.sql) | watermark не может уменьшиться; mention не ссылается на мёртвую строку | `BEFORE INSERT` триггер с условным UPSERT; `AFTER UPDATE OF deleted_at` — физическая чистка; `BEFORE INSERT ON event_mentions` берёт `FOR KEY SHARE` на живую строку и тихо пропускает вставку, если её уже нет (гонка «индексация после коммита ↔ hard delete») |
| [0010](https://github.com/block/buzz/blob/dd222a5/migrations/0010_nip_rs_exact_replay_guard.sql) | точный replay идемпотентен независимо от того, жив ли payload | `CREATE OR REPLACE` той же функции — **починка предыдущей миграции без её редактирования** |
| [0011](https://github.com/block/buzz/blob/dd222a5/migrations/0011_nip_rs_exact_tag_cardinality.sql) | guard срабатывает только на события с **ровно одним** нужным тегом | `count(*)` вместо `EXISTS`; плюс `BEFORE DELETE` триггер, который валит любой прямой DELETE, если сессия не выставила GUC `buzz.nip_rs_hard_delete` — то есть **старый бинарник физически не может удалить строку** |
| [0019](https://github.com/block/buzz/blob/dd222a5/migrations/0019_mesh_status_retention.sql) | хранится только живая «голова» heartbeat | разовый DELETE + триггер на soft-delete |
| [0021](https://github.com/block/buzz/blob/dd222a5/migrations/0021_created_at_fence_floor.sql) | нельзя закоммитить строку с `created_at` старше `commit_time − floor` | `DEFERRABLE INITIALLY DEFERRED` constraint-триггер на `clock_timestamp()` (проверка **на момент коммита**, не на старте транзакции), включается per-session через GUC `buzz.created_at_floor`; без GUC — no-op, чтобы бэкапы/фикстуры не ломались |
| [0022](https://github.com/block/buzz/blob/dd222a5/migrations/0022_event_ttl_refresh.sql)→[0024](https://github.com/block/buzz/blob/dd222a5/migrations/0024_event_ttl_refresh_shared_lock.sql) | TTL эфемерного канала продлевается атомарно со вставкой события | 0022: deferred-триггер + `SELECT … FOR UPDATE` на канал; **0024: репэйр** — `pg_advisory_xact_lock_shared` по ключу `buzz_channel_ttl:{community}:{channel}` + ранний выход при `ttl_seconds IS NULL` |

**Главная production-история этого блока — 0022 → 0024.** Комментарий миграции фиксирует
измеренное: при 200 QPS `FOR UPDATE` на строке канала сериализовал **все** коммиты в один
«горячий» постоянный канал, латентность коммита выросла с 0.07 мс до ~15 мс; лечение — shared
advisory-lock и отказ от tuple-lock на быстром пути, платят только эфемерные каналы. Заодно
задокументированы **домены локов** (`buzz_push_gate:` vs `buzz_channel_ttl:` vs `buzz_audit:`) и
**порядок захвата**, чтобы ни один путь не держал два домена в EXCLUSIVE.

**Вердикт для chatom.**

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| **Любой per-channel UPDATE на каждое сообщение сериализует горячий канал** (0022→0024, с числами) | ⚠️✅ **Прямое попадание в chatom**: `channels.last_message_id`/`last_message_at`/`member_count`, `members.unread_count`, `messages.reply_count` — всё это апдейты строки-агрегата на каждое сообщение. В большом канале это ровно тот же горячий ряд. Нужно решение: счётчики-агрегаты вне горячего пути (джоб/периодический пересчёт/`GREATEST`-мерж), либо доказательство под нагрузкой | **P4** (дисциплина денормализации) — **блокирующий** вход, **P6** (обязательный профиль «один горячий канал», а не равномерная нагрузка) |
| Инварианты вбиты **в БД** (CHECK/триггер/частичный unique), а не только в код | 🔁 для пакета — с оговоркой: триггеры в чужой БД и SQLite-совместимость плохо дружат. Реалистичный перенос: `CHECK`/частичные unique-индексы (переносимы), не PL/pgSQL | **P4** |
| **Миграции forward-only, checksum-frozen; починка — следующей миграцией через `CREATE OR REPLACE`, не редактированием** | ✅ ✔️ для Laravel-пакета это не «стиль», а закон: миграция, попавшая в тег, у консьюмера уже применена | **P3**/**P4** (миграционный контракт), **P8** (релизный процесс) |
| Fail-closed предпроверка **до** старта транзакции миграций (`reject_legacy_…`) и пост-верификация результата (клонирован ли триггер на все партиции) | ✅ идея «миграция сама себя верифицирует» переносима: команда пакета `chatom:doctor`/пост-миграционная проверка | **P4**, **P5** |
| GUC как «opt-in для скорректированного писателя» вместо настоящего лока | ⚠️ хрупкий приём (session-локальный self-authorization); упоминаю как то, что **не** стоит копировать | — |
| Явная фиксация доменов advisory-локов и порядка захвата | ✅ если chatom вводит advisory-локи (напр. для find-or-create direct-канала или счётчиков), домен и порядок надо задокументировать сразу | **P4** |

### 4.4 Push-очередь: lease → gate → match → wake

Механизм из 6 миграций (0012, 0013, 0015, 0018, 0023 + 0014):

1. **Лиза** `push_leases` ([0012](https://github.com/block/buzz/blob/dd222a5/migrations/0012_push_leases.sql)): PK `(community_id, author, installation_id)`,
   `UNIQUE (community_id, source_event_id)` — идемпотентность приёма подписки;
   `generation BIGINT CHECK (generation > 0)` — монотонная версия; «всё-или-ничего» CHECK: активная
   лиза обязана нести полный набор транспортных полей, неактивная — обязана их обнулить;
   `UNIQUE (community_id, author, app_profile, endpoint_hash) WHERE active` — одна активная лиза
   на endpoint. [0013](https://github.com/block/buzz/blob/dd222a5/migrations/0013_push_endpoint_state.sql) отделяет «подписка жива» от «транспорт включён».
2. **Гейт** ([0023](https://github.com/block/buzz/blob/dd222a5/migrations/0023_push_match_gate.sql)): триггер `AFTER INSERT ON events` ставит задачу в очередь
   **только если** в этом community есть хоть одна активная непросроченная лиза; иначе работа не
   создаётся вовсе. Гонка «лиза появилась ровно в момент вставки» закрыта per-community
   advisory-локом: вставка события берёт SHARED, активация лизы — EXCLUSIVE.
3. **Очередь матчинга** `push_match_queue` ([0018](https://github.com/block/buzz/blob/dd222a5/migrations/0018_push_match_queue.sql)): строка на
   `(community_id, event_id)`, `state pending|matching`, `lease_until` + `claim_id`; два частичных
   индекса — `… WHERE state='pending'` для выборки готовых и `… WHERE state='matching'` для
   подбора протухших claim'ов после падения воркера. Постановка идёт **в той же транзакции**, что
   и вставка события (триггер) — откат события снимает и задачу.
4. **Очередь доставки** `push_wake_outbox` ([0012](https://github.com/block/buzz/blob/dd222a5/migrations/0012_push_leases.sql)): `state
   pending|sending|delivered|failed`, `attempts`, `next_attempt_at` (backoff),
   `UNIQUE (community_id, endpoint_hash, event_id)` — **дедупликация «не будить один endpoint дважды
   за одно событие»**.
5. **Отдельный домен доверия** ([0015](https://github.com/block/buzz/blob/dd222a5/migrations/0015_push_gateway_authority.sql)): App-Attest установки,
   делегации «installation → relay», квоты и антиреплей живут в **другой БД/бинарнике**.

**Вердикт для chatom.**

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| Постановка задачи в очередь **триггером в той же транзакции**, что и вставка сущности | 🔁 chatom делает это иначе — таблица `chatom_outbox` + `OutboxRelay`, запись в рамках пайплайна. Эквивалентная гарантия достигается, если запись в outbox идёт **в той же транзакции**, что и сообщение (проверить), а рассылка — after-commit | **P4**, **P5** (тест «откат сообщения снимает outbox-запись») |
| **Claim-lease с `lease_until` + recovery-индекс по протухшим claim'ам** | ✅ у `chatom_outbox` есть `status`, `attempts`, `available_at`, но **нет аренды**: упавший воркер оставляет запись в `processing` навсегда либо, наоборот, допускает двойную выдачу. Это дыра в надёжности, которую надо закрыть до заморозки схемы | **P4** |
| `UNIQUE (endpoint, event)` как защита «не доставить дважды» | ✅ у chatom `event_id unique` в outbox защищает от дублей на входе, но не от дублей «одному получателю по нескольким каналам доставки» | **P4** |
| **Gate: не создавать работу, если подписчиков нет** | ✅ прямой аналог: не класть в outbox/не ставить пуш-джобы, если у панели нет webhook-эндпоинтов и нет офлайн-получателей. Экономит основную массу записей на типичном инстансе | **P4**, **P6** |
| Частичные индексы под состояния очереди (`WHERE state='pending'`) | ✅ у chatom `idx(status, available_at)` — полный индекс; частичный дешевле и не растёт от истории | **P4** |
| Инвариант «всё-или-ничего» на набор колонок через CHECK | ✅ переносимо (CHECK работает и в SQLite), даёт дешёвую защиту от полузаполненных строк | **P4** |
| Отдельный доверительный домен для публичного push-гейтвея | ⛔ инфраструктура standalone-продукта; для chatom пуши — драйвер (`chatom.drivers.push`) | — |

---

## 5. `docs/nips/` целиком + форум (45001–45003) + реестр kind'ов

### 5.1 Инвентарь 14 NIP-документов

Все 14 — в статусе `draft` (ни одного `final`).

| Файл | Название | Суть | Kind'ы |
|:--|:--|:--|:--|
| [NIP-AA](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-AA.md) | Agent Authentication | ключ агента пускают, если его владелец — активный член | использует 22242, 13534 |
| [NIP-AE](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-AE.md) | Agent Engrams | зашифрованная персистентная память агента | 30174 |
| [NIP-AM](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-AM.md) | Agent Turn Metrics | учёт токенов/стоимости за ход агента (зашифрован) | 44200 |
| [NIP-AO](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-AO.md) | Agent Observability | эфемерный стрим телеметрии агент↔владелец | 24200 |
| [NIP-AP](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-AP.md) | Agent Personas | адресуемый «чертёж» агента | 30175 (в коде ещё 30176/30177 — в доке не описаны) |
| [NIP-CW](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-CW.md) | Channel Window | **серверная курсорная пагинация окна канала** + overlay-события | 39005 (thread summary), 39006 (window bounds) |
| [NIP-DV](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-DV.md) | DM Visibility | per-viewer снапшот скрытых DM как presentation-state | 30622 |
| [NIP-ER](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-ER.md) | Event Reminders | зашифрованные напоминания с открытым `not_before` | 30300 |
| [NIP-GS](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-GS.md) | Git Object Signing | подпись git-объектов nostr-ключом | — |
| [NIP-IA](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-IA.md) | Identity Archival | **скрыть идентичность из списков, не удаляя историю** | 9035/9036, 8002/8003, 13535 |
| [NIP-OA](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-OA.md) | Owner Attestation | тег `auth`: владелец authorизует ключ агента | — (тег) |
| [NIP-PL](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-PL.md) | Push Leases | истекающая авторизация будить приложение | 30350 |
| [NIP-RS](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-RS.md) | Read State Sync | (разобран в первом документе) | 30078 |
| [NIP-WP](https://github.com/block/buzz/blob/dd222a5/docs/nips/NIP-WP.md) | Workspace Profile | иконка воркспейса командой admin/owner | 9033 |

**Что из этого — идеи, а не Nostr-специфика:**

| Идея | Вердикт | Адресат |
|:--|:--|:--|
| **NIP-CW: пагинация окна канала считается сервером**, а поверх неё летят overlay-объекты «сводка треда» и «границы окна», причём сводка **пересчитывается из БД**, а не патчится | ✅ у chatom есть курсорная пагинация и `reply_count`; overlay-событие «сводка треда» как отдельный элемент wire-контракта решает дрейф счётчиков на клиенте | **P2.3**, **P2.5** |
| **NIP-IA: архивация идентичности** — пользователь исчезает из списков/автокомплита, история остаётся | ✅ у chatom нет ответа на «сотрудник уволился»: `left_at` только про канал | **P4**, **P2.5** |
| **NIP-DV: скрытие DM — presentation-state, отдельно от membership** | ✅ см. §1 (`hidden_at`) | **P4** |
| NIP-ER: шифрованное тело + открытые routing-метаданные | 🔁 паттерн полезен для «отложенных/напоминаний», если появятся | P4 (не сейчас) |
| NIP-AA/OA: агент действует своим ключом, но полномочие выводится из владельца | 🔁 прямая параллель D10 chatom (бот = Chatable, ответственность на владельце). Ценно как внешний прецедент «у бота своя идентичность, но своя же и подотчётность» | **P1** |
| NIP-AM: учёт стоимости хода агента отдельным durable-событием | 🔁 если chatom пойдёт в агентов — учёт стоимости отдельной сущностью, не полем сообщения | P1 (за скоупом) |

### 5.2 Форум: 45001 / 45002 / 45003

1. Смысл: `KIND_FORUM_POST = 45001` (корень темы), `KIND_FORUM_VOTE = 45002`,
   `KIND_FORUM_COMMENT = 45003` ([`kind.rs:487-494`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/kind.rs#L487-L494)). Там же признание
   прошлой ошибки: «V1 used addressable range (30001–30003) — wrong» — форум переехал из
   replaceable-диапазона в обычный.
2. Структура: пост — обязательный тег `h` (канал), опциональные `p`/`imeta`, лимит контента
   64 KiB ([`builders.rs:277-289`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-sdk/src/builders.rs#L277-L289)); комментарий — теги
   `e` с маркерами `root`/`reply` (NIP-10-подобные, [`builders.rs:173-185`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-sdk/src/builders.rs#L173-L185));
   голос — `h` + `e`, содержимое строго `"+"`/`"-"`
   ([`builders.rs:445-460`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-sdk/src/builders.rs#L445-L460)).
3. Сервер валидирует **цель голоса**: она обязана быть постом или комментарием и лежать в том
   же канале ([`ingest.rs:843-893`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/ingest.rs#L843-L893)).
4. **Негативные находки, важнее позитивных**:
   - **агрегата голосов нет** — ни таблицы, ни материализованного представления; счёт считает
     клиент по всем событиям 45002 `[вывод]`;
   - **дедупликации голоса на автора нет** — 45002 не replaceable, один автор может отправить
     сколько угодно голосов на одну цель, релей это не блокирует;
   - **«принятого ответа» нет вообще** — ни kind'а, ни тега, ни команды;
   - **форумной модерации нет** (закрыть/закрепить/перенести тему) — только общая модерация;
   - **отдельного NIP-документа для форума нет** — спека живёт только в константах Rust;
   - в общей ленте участвуют только посты (45001), комментарии и голоса — нет
     ([`feed.rs:217-231`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/feed.rs#L217-L231)).

**Вердикт для chatom: ⛔ форум buzz — НЕ reference для нашего форума.** Пакет `chatom/forum`
уже содержит `ForumMessageVote` + `ForumMessageVoteStat` (агрегат), `is_accepted`, trust-levels,
таксономию, `ForumTopicUserState` — то есть покрывает ровно те четыре дыры, которые у buzz
открыты. Единственное, что стоит взять:

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| Голос валидируется по **типу и каналу цели** на сервере | ✅ проверить, что chatom не позволит проголосовать за сообщение из чужого канала/не-форумного типа | **P5** (тест), **P2.5** |
| Уникальность «один автор — один голос» обязана быть **ключом БД**, а не соглашением | ✅ ✔️ (у chatom есть `ForumMessageVote`; убедиться, что unique-констрейнт есть) | **P4** |
| Признание «V1 положил форум в неверный диапазон» | ⚠️ иллюстрация цены неверной классификации сущности при заморозке — ровно то, чего избегает этот план | **P2** (аргумент в философию заморозки) |
| Отсутствие спеки при наличии реализации | ⚠️ у chatom обратная ситуация (доки форума есть) — держать так же | **P8** |

### 5.3 Реестр kind'ов

Единственный источник истины — [`crates/buzz-core/src/kind.rs`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/kind.rs) («This module is the
authoritative source for Buzz kind numbers»). Полная карта диапазонов:

| Диапазон | Назначение |
|:--|:--|
| 0–1063 | стандартные Nostr (профиль, заметка, удаление 5, реакция 7, gift wrap 1059) |
| 1617–1633 | git (NIP-34: patch, PR, issue, статусы) |
| 8000–9044 | членство relay (NIP-43), NIP-29 админ-команды, архивация идентичности, модерация 9040–9044 |
| 10000–13535 | replaceable-списки (mute/pin/bookmark/relay list) и снапшоты членства |
| 20001–24810 | эфемерные: presence 20001, typing 20002, pairing 24134, телеметрия агента 24200, Blossom-auth 24242 |
| 30000–30622 | parameterized replaceable: read-state 30078, персоны 30175–30177, напоминания 30300, push-лиза 30350, **workflow-определение 30620**, DM-visibility 30622 |
| 39000–39006 | relay-подписанные проекции: NIP-29 group state, thread summary 39005, window bounds 39006 |
| 40002–40100 | сообщения потока: v2 40002, правка 40003, пин 40004, закладка 40005, отложенное 40006, напоминание 40007, diff 40008, **системное 40099**, канвас 40100 |
| 40901–41012 | relay-sidecar (сводка канала 40901, bulk presence 40902) и DM-команды 41010–41012 |
| 43001–43006 | протокол агентских задач (request/accepted/progress/result/cancel/error) |
| 44100–44200 | relay-подписанные уведомления о членстве, метрика хода агента |
| 45001–45003 | форум |
| 46001–46012 | workflow-исполнение (см. §6) + 46020/46030/46031 команды |
| 48001–48106 | аудит-запись, huddle-жизненный цикл |

**Вердикт для chatom.** 🔁 Ценность не в числах, а в **дисциплине**: один файл — источник истины
всех типов событий; диапазоны разделены по семантике жизненного цикла (обычные / заменяемые /
эфемерные / relay-подписанные проекции). Прямая проекция на chatom: `MessageType`,
`ChannelAction`, имена broadcast-событий и типы extension'ов должны иметь **один
машиночитаемый реестр**, а не быть рассыпаны по enum'ам и строкам в пайпах — иначе api-snapshot
не сможет их охранить. Ещё один переносимый водораздел: **relay-подписанные проекции** (40901,
40902, 39005) — события, которые генерирует сервер, а не пользователь; у chatom это системные
сообщения и сводки, и их стоит выделить в контракте отдельным классом. Адресат: **P2.3**
(события), **P2.8** (api-snapshot).

---

## 6. Workflow: kinds 46001–46012 и подсистема

### Факты

1. Константы 46001…46012 объявлены ([`kind.rs:496-522`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/kind.rs#L496-L522)):
   triggered / step_started / step_completed / step_failed / completed / failed / cancelled,
   пробел на 46008–46009, approval requested/granted/denied (46010–46012).
2. **Ни одно из них не публикуется.** CLI прямо документирует:
   [`workflows.rs:60-63`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-cli/src/commands/workflows.rs#L60-L63) — «The relay does not currently emit workflow
   execution events (46001-46003). Run history is stored in the workflow_runs DB table, not as
   Nostr events.» Фактическая роль диапазона — **барьер против петель**
   ([`kind.rs:715-719`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/kind.rs#L715-L719): «These must not trigger workflows»).
3. Определение workflow — YAML в `content` события kind 30620, парсится и хранится в таблице
   `workflows` как JSONB + `definition_hash`
   ([`command_executor.rs:684-685`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/command_executor.rs#L684-L685),
   [`0001_initial_schema.sql:362-377`](https://github.com/block/buzz/blob/dd222a5/migrations/0001_initial_schema.sql#L362-L377)).
4. Триггеры: `message_posted`, `reaction_added`, `diff_posted`, `schedule` (cron/interval),
   `webhook` ([`schema.rs:38-68`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-workflow/src/schema.rs#L38-L68)); `diff_posted` есть в коде, но
   отсутствует в списке доки — ещё одно расхождение docs↔код.
5. Исполнитель — сам процесс релея (`tokio::spawn` после сохранения события), не отдельный
   воркер; шедулер тикает раз в 60 с ([`lib.rs:428-432`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-workflow/src/lib.rs#L428-L432)).
6. **Никаких retry/backoff/DLQ на шагах**: первая ошибка валит run
   ([`executor.rs:1083-1237`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-workflow/src/executor.rs#L1083-L1237)); есть только таймаут шага.
   Модель — at-most-once, fail-fast `[вывод]`.
7. **Двойной запуск по расписанию закрыт уникальным ключом**, а не локом:
   `scheduled_workflow_fires PRIMARY KEY (community_id, workflow_id, scheduled_for)` +
   `INSERT … ON CONFLICT DO NOTHING RETURNING` — «only the pod that wins the claim insert creates
   the run» ([`0001_initial_schema.sql:438-462`](https://github.com/block/buzz/blob/dd222a5/migrations/0001_initial_schema.sql#L438-L462)). Для событийных
   триггеров дедупликации **нет** — только глобальный семафор на 100 параллельных run.
8. **Approvals не дошиты**: `RequestApproval` возвращает `Suspended`, но запись approval не
   создаётся и 46010 не эмитится ([`executor.rs:663`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-workflow/src/executor.rs#L663) — «TODO
   (WF-08)»), а движок помечает такой run как `Failed`
   ([`lib.rs:191-215`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-workflow/src/lib.rs#L191-L215)). Признано в
   [`ARCHITECTURE.md:826`](https://github.com/block/buzz/blob/dd222a5/ARCHITECTURE.md#L826) как известное ограничение. Действия `send_dm` и
   `set_channel_topic` возвращают `NotImplemented`.
9. **Анти-петля — двухслойная**: (а) диапазон 46001–46012 исключён из триггеринга; (б) сообщения,
   отправленные workflow, подписаны ключом релея и несут тег `buzz:workflow=true`, и вход
   проверяет `!is_relay_workflow_msg` ([`event.rs:520-531`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/event.rs#L520-L531),
   [`workflow_sink.rs:254-265`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/workflow_sink.rs#L254-L265)).
10. Вызвать агента шагом нельзя — нет такого действия; workflow «зовёт» агента только тем, что
    публикует сообщение с `@mention`, а агент просыпается по `p`-тегу
    ([`workflow_sink.rs:22-24`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/workflow_sink.rs#L22-L24)).

### Вердикт для chatom

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| **Анти-петля через «сообщение помечено как машинное + тип-барьер»** | ✅ ✔️ chatom (D10) ловит цикл по «только сообщения людей» + id сообщения; тег «машинное сообщение» в payload — более явная и проверяемая форма того же | **P1** (правило), **P2.3** |
| Дедупликация запусков по расписанию **уникальным ключом `(subject, scheduled_for)`**, а не локом | ✅ дёшево, работает в кластере, переносимо в Laravel один-в-один | **P4** (если у ядра появятся периодические джобы) |
| Состояние прогресса — **строка в БД**, а не поток событий | ✔️ подтверждает выбор chatom (реляционные таблицы вместо event-log) | — |
| Объявленные, но **не эмитируемые** типы событий 46001–46012 | ⚠️ **самый острый урок для freeze**: публичный реестр типов, половина которого не работает, — это ложный контракт. Правило для P2: **элемент публичной поверхности попадает в снапшот, только если у него есть точка испускания/вызова и тест** | **P2.1/P2.8**, **P5** |
| Действия, возвращающие `NotImplemented`, и approval-гейт, который валит run | ⚠️ то же правило: не «зарезервировано на будущее» в публичном API, а отсутствует | **P2.1** |
| Отсутствие retry/backoff/DLQ у шагов | ⚠️ chatom с `OutboxRelay` уже сильнее; при этом важно, чтобы **владелец ретраев был один** (см. `production-readiness-checklist`) | **P4** |
| Workflow как таковой | ⛔ не скоуп ядра chatom | — |

---

## 7. Роли и права; 8. Rate limiting / anti-abuse / slow-mode

### 7. Модель ролей

1. **Два уровня ролей.** Канальный: `CREATE TYPE member_role AS ENUM ('owner','admin','member','guest','bot')`
   ([`0001_initial_schema.sql:30`](https://github.com/block/buzz/blob/dd222a5/migrations/0001_initial_schema.sql#L30)), PK членства
   `(community_id, channel_id, pubkey)`. Уровень сообщества: таблица `relay_members` с
   `role CHECK (role IN ('owner','admin','member'))`
   ([`0001_initial_schema.sql:574-584`](https://github.com/block/buzz/blob/dd222a5/migrations/0001_initial_schema.sql#L574-L584)). Отдельной
   `community_members` нет.
2. **Роль `bot` намеренно вне иерархии**: `permission_level()` = Owner 4, Admin 3, Member 2,
   Guest 1, **Bot 0** ([`channel.rs:138-149`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/channel.rs#L138-L149)) — боту нужны явные
   гранты, наследованием он ничего не получает `[вывод]`.
3. Явное решение об отсутствии промежуточного тира: [`moderation_authz.rs:1-16`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/moderation_authz.rs#L1-L16) —
   «There is no Moderator tier in v1».
4. **Правило защиты равных**: [`moderation_authz.rs:163-170`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/moderation_authz.rs#L163-L170) —
   «an admin cannot ban or time out a community owner or fellow admin». Права зависят не только
   от роли актёра, но и **от роли цели**.
5. **Защита последнего владельца**: `"cannot remove the last owner"`
   ([`side_effects.rs:366-408`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L366-L408)) — и при удалении, и при выходе.
6. **Передача владения намеренно невозможна командой** — только через конфиг
   ([`relay_admin.rs:285-304`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/relay_admin.rs#L285-L304)); нельзя менять свою роль;
   admin может выдать только роль `member`, роль `admin` — прерогатива owner
   ([`relay_admin.rs:176-191`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/relay_admin.rs#L176-L191)).
7. **Гранулярность по полю, а не по операции**: правка канала (kind 9002) разделена — `name`,
   `about`, `archived`, `visibility`, `ttl` требуют owner/admin, а `topic`/`purpose` доступны
   любому члену ([`side_effects.rs:506-546`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L506-L546)).
8. Архивный канал блокирует мутации, кроме разархивации
   ([`side_effects.rs:288-291`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L288-L291)).
9. Видимость: `channel_visibility ENUM ('open','private')`; в списке
   `AND (c.visibility = 'open' OR cm.channel_id IS NOT NULL)`
   ([`channel.rs:839-843`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-db/src/channel.rs#L839-L843)); в open вступает любой аутентифицированный,
   в private приглашает только существующий член.
10. **Персональная политика цели поверх роли актёра**: `channel_add_policy`
    (`owner_only` / `nobody` / `anyone`) — агента нельзя добавить в канал, даже будучи админом,
    если его политика это запрещает ([`side_effects.rs:336-362`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L336-L362)).
11. Модерация: `community_bans` (бан = блок соединения на auth-стыке; таймаут = блок записи,
    [`0006_moderation.sql:70-84`](https://github.com/block/buzz/blob/dd222a5/migrations/0006_moderation.sql#L70-L84)); бан **не ретроактивен** — старые
    сообщения не скрываются, только рвутся живые сессии
    ([`moderation_commands.rs:190-200`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/moderation_commands.rs#L190-L200)); репорты —
    «signals, never triggers: nothing auto-actions on them»
    ([`0006_moderation.sql:10-13`](https://github.com/block/buzz/blob/dd222a5/migrations/0006_moderation.sql#L10-L13)).
12. Политика вступления версионируется по контенту: `join_policy_acceptances` с
    `policy_version CHECK (length(policy_version) = 64)` (sha256-hex) и каскадом на членство
    ([`0020_join_policy_acceptances.sql`](https://github.com/block/buzz/blob/dd222a5/migrations/0020_join_policy_acceptances.sql)).
13. NIP-29 реализован **частично**: команды 9000/9001/9002/9005/9007/9008/9021/9022 — да;
    kind 9009 (invite) — «deferred to future phase»
    ([`side_effects.rs:143-166`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L143-L166)); 39003 (Roles) — константа есть,
    обработчика нет. Состояния группы 39000–39002 **синтезирует и подписывает сам релей**.
    `channels.nip29_group_id` — nullable-алиас; фактический скоуп канала передаётся `h`-тегом
    как UUID ([`ingest.rs:307`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/ingest.rs#L307)).

### 8. Rate limiting / anti-abuse / slow-mode

1. Лимитер **самописный**: fixed-window счётчик на Redis Lua (`INCR` + `EXPIRE` при первом
   попадании), с честным предупреждением в доке: «⚠️ Fixed windows allow up to 2× burst at
   boundaries» ([`rate_limit.rs:1-8`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-auth/src/rate_limit.rs#L1-L8),
   [`rate_limiter.rs:24-31`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/rate_limiter.rs#L24-L31)). `tower-governor` не используется.
2. Ключ — `buzz:{community}:ratelimit:{pubkey}:{type}`, то есть **квота изолирована по
   арендатору** ([`rate_limit.rs:201-208`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-auth/src/rate_limit.rs#L201-L208)); IP-ключ, наоборот,
   глобальный. Четыре независимых типа: `Messages`, `ApiCalls`, `WsEvents`, `IpConnections`.
3. **Лимиты различаются для людей и агентов**: human 60 сообщений/мин и 300 API/мин, agent
   standard — 120 и 600 ([`rate_limit.rs:110-144`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-auth/src/rate_limit.rs#L110-L144)).
4. Burst сглаживается окном: WS-бюджет = `per_second_limit * 5` за 5 секунд
   ([`admission.rs:5-45`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/admission.rs#L5-L45)).
5. Реакция на превышение — **не разрыв**: `CLOSED`/`NOTICE` с текстом «rate-limited: quota
   exceeded; retry in {n}s» ([`connection.rs:655-679`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/connection.rs#L655-L679)) либо HTTP
   429 ([`bridge.rs:24-56`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/api/bridge.rs#L24-L56)). При недоступности Redis — 503 / «shared
   admission unavailable», то есть **fail-closed**.
6. Backpressure: медленный клиент получает 15 «прощений», затем отключается с метрикой
   ([`connection.rs:89-102`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/connection.rs#L89-L102)).
7. Прочие лимиты: подписок на соединение 1024 ([`req.rs:26`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/req.rs#L26)),
   фильтров в запросе 10 ([`protocol.rs:12`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/protocol.rs#L12)), контент события 256 KiB
   ([`ingest.rs:1515-1520`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/ingest.rs#L1515-L1520)), соединений 10 000,
   одновременных обработчиков 1024 ([`config.rs:449-455`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/config.rs#L449-L455)).
8. **Slow-mode в каналах отсутствует полностью** (проверено грепом `slow_mode|slowmode|cooldown`
   по `*.rs|*.sql|*.toml` — совпадения только в голосовом STT и в circuit-breaker'е агента).
   CAPTCHA нет. PoW (NIP-13) — поле в NIP-11 захардкожено `None`, проверки нет
   ([`nip11.rs:73-74`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/nip11.rs#L73-L74)).
9. **Мёртвые сущности** (важно для нас): три поля конфигурации тиров агентов
   (`agent_elevated_*`, `agent_platform_*`, `agent_standard_api_calls_per_min`) парсятся из env,
   но нигде не читаются в проверке — enforcement выбирает бинарно human/agent
   ([`connection.rs:632-645`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/connection.rs#L632-L645)) `[вывод]`; `check_ip_connection`
   реализован, но не вызывается нигде вне тестов; таблица `rate_limit_violations` создана, но ни
   одного `INSERT` в неё нет.

### Вердикт для chatom (обе оси)

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| **Роль `bot` как отдельное значение вне иерархии уровней** | ✅ у chatom `MemberRole: Owner\|Moderator\|Member\|Guest` — **бота нет**, хотя D10 вводит ботов как участников. Либо роль `bot` с явными грантами, либо доказанное решение «бот = Member». Молча — нельзя: это часть замораживаемого enum'а | **P1** (D10), **P2.1** — **блокирующий** для заморозки `MemberRole` |
| **Права зависят от роли ЦЕЛИ, а не только актёра** («admin не банит admin», «нельзя снять последнего owner») | ✅ у chatom матрица `grants[role][] = action` — **одномерная**; «модератор удаляет модератора» сейчас разрешён | **P2.1** (форма матрицы прав) — правка публичного контракта |
| Два уровня ролей: сообщество/инстанс и канал | 🔁 у chatom ролей уровня «панель/инстанс» нет — это сознательно (авторизация хоста), но должно быть **записано** как граница, иначе консьюмеры будут ждать этого от ядра | **P1**, **P2.6** |
| Гранулярность по полю (topic/purpose — членам, name/visibility — админам) | 🔁 у chatom `ChannelAction` — операция целиком (`update`); поле-гранулярность решать явно (иначе консьюмер обходит ядро) | **P2.1** |
| Персональная политика цели поверх роли актёра (`channel_add_policy`) | 🔁 для chatom это «пользователь запретил добавлять себя в каналы» — точка расширения, не ядро | **P2.6** |
| Бан = блок соединения, таймаут = блок записи; репорты не автодействуют; бан **не ретроактивен** | ✅ ясная и правильная семантика; у chatom есть `muted_until` на члене, но нет уровня «панель/инстанс» и нет разделения «бан ↔ мьют» с явной ретроактивностью | **P4**, **P2.5** |
| Версионирование политики вступления по sha256 контента | ✅ красивый и дешёвый приём (согласие привязано к точной версии текста) | P4 (за скоупом ядра — как пример для консьюмеров), **P8** |
| **Slow-mode: у buzz его нет, у chatom есть** — с exemption для идемпотентного ретрая | ✔️ chatom впереди; `EnforceRateLimit` пропускает повтор уже сохранённого `client_message_id`, чтобы безопасный retry не ловил кулдаун — тонкость, которой у buzz нет вовсе | — (зафиксировать как преимущество в **P8**) |
| Разные лимиты для людей и для агентов/ботов | ✅ у chatom один slow-mode на отправителя; бот с той же квотой, что человек, — либо спам, либо помеха | **P2.4**, **P4** |
| Fail-closed при недоступности хранилища лимитов (503, а не «пропустить») | ✅ у chatom `RateLimiter` Laravel на cache-драйвере: при недоступности кэша поведение не определено | **P2.5**, **P5** |
| Понятная ошибка «retry in {n}s» + `Retry-After` | ✔️ у chatom `RateLimitExceededException` уже несёт `retryAfter` и рендерится с заголовком | — |
| **Мёртвые конфиг-ключи, мёртвый метод, пустая таблица** | ⚠️ **зеркало известной проблемы chatom**: `forum.moderation.new_member_trust_level` помечен RESERVED и не читается. Правило для заморозки: **каждый ключ конфига обязан иметь точку чтения и тест; RESERVED-ключи в замороженный контракт не входят** | **P2.4** (config-schema), **P5** (тест «все ключи читаются»), **P2.8** |
| Fixed-window с честно задокументированным 2× burst | 🔁 честность в доке важнее алгоритма; если chatom оставляет Laravel `RateLimiter`, ограничение должно быть **записано** в контракте | **P2.5**, **P8** |

---

## 9. Presence/typing через Redis pub/sub

### Факты

1. Redis — механизм fan-out между инстансами: выделенное pub/sub-соединение, динамические
   `SUBSCRIBE` на топики `buzz:{community}:channel:{id}` и `buzz:{community}:global`, локальный
   `broadcast::channel(4096)` на N WS-получателей
   ([`lib.rs:12-14`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/lib.rs#L12-L14), [`topic.rs:46-48`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/topic.rs#L46-L48)).
2. **Топик — граница маршрутизации, не авторизации**: [`topic.rs:1-5`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/topic.rs#L1-L5) —
   «Pub/sub topics are a routing/performance boundary, not an authorization boundary»; доступ
   перепроверяется на приёме.
3. Подписка на топик держится по локальному refcount с **debounce на отписку** 500 мс
   ([`lib.rs:188-208`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/lib.rs#L188-L208)) — sticky-сессии не нужны.
4. **Presence — ключ Redis с TTL 90 с при heartbeat 30 с**, и это осознанное правило 3×:
   [`presence.rs:1-16`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/presence.rs#L1-L16) — «TTL is 3x the 30s heartbeat interval so a single
   missed heartbeat doesn't cause presence flap. Clean disconnect deletes immediately.»
5. «Кто онлайн» — **bulk `MGET`** по списку ключей ([`presence.rs:74-94`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/presence.rs#L74-L94)),
   не сканирование по паттерну.
6. Typing — эфемерное событие kind 20002, никогда не хранится
   ([`kind.rs:396-407`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-core/src/kind.rs#L396-L407), [`event.rs:761`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/event.rs#L761)),
   доставляется только участникам (членство проверяется до публикации,
   [`event.rs:830-844`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/event.rs#L830-L844)).
7. **Пара таймингов typing задана явно**: клиент шлёт не чаще чем раз в 3 с
   ([`useTypingBroadcast.ts:5`](https://github.com/block/buzz/blob/dd222a5/desktop/src/features/messages/useTypingBroadcast.ts#L5)), индикатор живёт 8 с от
   `created_at`, чистка раз в секунду
   ([`useChannelTyping.ts:29-31`](https://github.com/block/buzz/blob/dd222a5/desktop/src/features/messages/useChannelTyping.ts#L29-L31)); плюс подавление на 2 с после
   отправки сообщения.
8. Клиент не полагается только на живые события: **backstop-опрос раз в 60 с**
   ([`hooks.ts:92-95`](https://github.com/block/buzz/blob/dd222a5/desktop/src/features/presence/hooks.ts#L92-L95)) — «catches REST-only writers (ACP agents) and
   TTL expiry (crashed clients)».
9. **Деградация при падении Redis: сообщения не теряются.** Публикация идёт после коммита в
   spawned-таске, ошибка только логируется
   ([`event.rs:849-886`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/event.rs#L849-L886),
   [`side_effects.rs:699-705`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-relay/src/handlers/side_effects.rs#L699-L705)); деградирует только межнодовый fan-out
   и presence `[вывод]`. Реконнект к Redis — экспоненциальный backoff 1→30 с
   ([`subscriber.rs:14-18`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/subscriber.rs#L14-L18)).
10. Расхождение внутри самого кода: doc-comment обёртки говорит «60s TTL»
    ([`lib.rs:331`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-pubsub/src/lib.rs#L331)), константа — 90 с. Отдельного Redis-ключа для typing,
    описанного в `docs/multi-tenant-relay.md`, **в коде нет** — ещё одно docs↔код расхождение.

### Вердикт для chatom

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| **TTL presence = 3 × интервал heartbeat** (иначе один пропущенный удар = мигание статуса) | ✅ **у chatom дефолты `presence.heartbeat_ttl = 30`**, и если клиент бьётся раз в 30 с, то TTL равен интервалу — гарантированный flap. Правило 3× — конкретная правка дефолта и обязательное указание в доке «на каком интервале рассчитан TTL» | **P2.4** (config-schema, дефолт), **P8** |
| **Пара «интервал клиента ↔ TTL сервера» — часть контракта**, а не деталь клиента | ✅ у chatom `typing_ttl = 5`, но нигде не сказано, с какой частотой клиент обязан слать `typing/start` — SDK и сервер могут разъехаться | **P2.5** (REST-контракт typing/presence) |
| **«Кто онлайн» через bulk-запрос, а не по одному ключу** | ⚠️ у chatom `PresenceService::onlineInChannel()` делает `exists()` **на каждого участника** (`Services/Presence/PresenceService.php:84-93`) — N round-trip'ов на канал; в канале на 500 человек это 500 обращений к Redis на один REST-вызов | **P2.1** (контракт `PresenceStore` — нужен bulk-метод), **P4**/**P6** |
| **`PresenceStore::keys(string $pattern)` в публичном контракте** | ⚠️ **самая опасная находка для заморозки**: реализация честно документирует, что использует `KEYS` — «O(N) over the keyspace and blocks the server» (`Presence/RedisPresenceStore.php:30-34`). Замораживая `keys(pattern)` в публичном интерфейсе, мы **навсегда** обязываем любую реализацию поддерживать сканирование по паттерну. Заменить на явный bulk-запрос по списку ключей до freeze | **P2.1** — **блокирующий** |
| Топик вещания = маршрутизация, авторизация перепроверяется отдельно | ✅ ✔️ у chatom broadcast-канал авторизуется членством; правило «топик не есть право» стоит записать явно | **P2.3** |
| Typing/presence — только эфемерный транспорт, никогда не в БД | ✔️ ✅ подтверждает выбор chatom | — |
| Backstop-опрос клиента поверх живых событий | 🔁 для SDK-трека: presence по событиям + редкий полный опрос — иначе крешнувшийся клиент «висит онлайн» | **P2.5**, трек `clients/*` |
| Падение Redis не валит отправку сообщений | ✅ ✔️ у chatom broadcast идёт `DB::afterCommit` — тот же контракт; надо зафиксировать его как **гарантию**, а не как деталь реализации | **P2.3**, **P5** (тест «broadcast-драйвер падает → сообщение сохранено») |
| Debounce на отписку от топика (500 мс) при быстрых переключениях канала | 🔁 частность, но полезная для драйвера вещания | P4/P6 |

---

## 10. Offline-очередь исходящих на клиенте

### Факты (все — негативные или ослабляющие)

1. **Персистентной offline-очереди нет ни в одном из трёх клиентов** (Tauri+React, Flutter, CLI):
   грепы `outbox`, `IndexedDB`, `sqlite|drift|isar|hive` по `desktop/src` и `mobile/lib` не дают
   совпадений; неотправленное живёт только в памяти рантайма `[вывод]`.
2. Оптимистичный UI есть: сообщение вставляется с `pending: true` и локальным ключом
   ([`hooks.ts:82-91`](https://github.com/block/buzz/blob/dd222a5/desktop/src/features/messages/hooks.ts#L82-L91)).
3. **Сопоставление подтверждения — по содержимому, а не по id**:
   [`messageMerge.ts:13-32`](https://github.com/block/buzz/blob/dd222a5/desktop/src/features/messages/lib/messageMerge.ts#L13-L32) — матч по `content` + kind + pubkey +
   канал + thread-ref.
4. При ошибке отправки оптимистичное сообщение **откатывается**, а не помечается «failed» с
   возможностью повтора ([`hooks.ts:589-605`](https://github.com/block/buzz/blob/dd222a5/desktop/src/features/messages/hooks.ts#L589-L605)); ретраев на уровне
   мутации нет.
5. Mobile: карта ожидающих подтверждения ключуется по event id, таймаут 8 с, **при разрыве
   соединения карта очищается** ([`relay_session.dart:249-273`](https://github.com/block/buzz/blob/dd222a5/mobile/lib/shared/relay/relay_session.dart#L249-L273),
   [`:627-633`](https://github.com/block/buzz/blob/dd222a5/mobile/lib/shared/relay/relay_session.dart#L627-L633)).
6. CLI: bounded retry (3 попытки, экспоненциальный backoff, уважение `retry-in` сервера), но для
   неидемпотентных модерационных команд исход возвращается как `DeliveryUnknown` **вместо слепого
   повтора** ([`client.rs:852-863`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-cli/src/client.rs#L852-L863)) — ретраится только **тот же самый уже
   подписанный** запрос, что безопасно благодаря дедупу по id
   ([`client.rs:1030-1063`](https://github.com/block/buzz/blob/dd222a5/crates/buzz-cli/src/client.rs#L1030-L1063)).
7. Догон входящих после обрыва: реплей подписок с `since = last_seen − 5 с`, страницами по 500,
   батчами по 8 подписок с паузой 50 мс, **видимый канал первым**
   ([`relayReconnectReplay.ts:12-30`](https://github.com/block/buzz/blob/dd222a5/desktop/src/shared/api/relayReconnectReplay.ts#L12-L30),
   [`:169-199`](https://github.com/block/buzz/blob/dd222a5/desktop/src/shared/api/relayReconnectReplay.ts#L169-L199)).
8. Реакции отправляются **без** оптимистичного патча и без очереди
   ([`hooks.ts:640-663`](https://github.com/block/buzz/blob/dd222a5/desktop/src/features/messages/hooks.ts#L640-L663)).

### Вердикт для chatom

| Находка | Вердикт | Адресат |
|:--|:--|:--|
| **Сопоставление эха по содержимому — костыль от отсутствия клиентского ключа идемпотентности** | ✔️ **chatom уже правильнее**: broadcast `message.created` несёт `client_message_id` + `sender_id`, и в коде записан сам reconcile-контракт (`Pipeline/Pipes/BroadcastMessage.php:58-60`). Это закрывает унаследованный открытый вопрос «`client_message_id` в broadcast» — **в коде он уже есть**, вопрос переходит в статус «зафиксировать в контракте», а не «реализовать» | **P0.3** (gap-лист: переклассифицировать), **P2.3** |
| Отсутствие persistent-outbox на клиенте у зрелого продукта | 🔁 для трека `clients/*`: не считать это нормой, но и не блокировать v1 — минимум, который нужен серверу, у chatom уже есть (уникальность `(channel_id, client_message_id)` + exemption слоу-мода на ретрае) | трек `clients/*`, **P2.5** |
| Реплей после обрыва: `since = last_seen − ε`, страницами, приоритет видимого контейнера, паузы против rate-limit | ✅ хорошая эталонная механика догона; для chatom — это требование к **курсору**: он обязан быть устойчив к «догнать с момента X» (keyset, а не offset) и к дублям на границе (ε-перекрытие → клиент обязан дедуплицировать по id) | **P2.5** (курсор), **P4** (индекс), **P2.3** |
| Rate-limit учитывается клиентом при массовом реплее | ✅ парная вещь к §8: если сервер лимитирует, контракт обязан описывать, как клиенту догонять, не попадая под лимит | **P2.5** |
| Откат вместо «failed + retry» и отсутствие оптимистичности у реакций | ⚠️ поведенческий антипаттерн (пользователь теряет текст) — для нашего SDK так не делать | трек `clients/*` |

---

## 11. Сводка новых заимствований (дельта к 10 из `ref-block-buzz.md`)

Отсортировано по силе воздействия на заморозку.

| # | Заимствование | Вердикт | Адресат-фаза |
|:--|:--|:--|:--|
| 1 | Партиционирование требует ключа партиции в PK и запрещает FK на партиционированную таблицу → форма PK и зависимых таблиц chatom должна быть выбрана **до** заморозки | ✅ | **P4** (блокирующий) |
| 2 | Per-channel UPDATE на каждое сообщение сериализует горячий канал (замеренный кейс 0022→0024) | ⚠️ | **P4** + **P6** (блокирующий) |
| 3 | `PresenceStore::keys(pattern)` замораживает `KEYS`-семантику; нужен bulk-контракт | ⚠️ | **P2.1** (блокирующий) |
| 4 | Роль `bot` вне иерархии ролей; матрица прав обязана учитывать **роль цели** | ✅ | **P2.1**, **P1** (блокирующий для enum'а) |
| 5 | `participant_hash` — отдельная колонка + partial unique, а не PK канала (снимает `DirectChannelsUnsupportedException`) | ✅ | **P4**, **P2.7** |
| 6 | Два контракта удаления: авторское vs модерационное, с публичным tombstone и приватной причиной в аудите | ✅ | **P2.1/P2.3**, **P4** |
| 7 | Очередь доставки: claim-lease с `lease_until` + recovery-индекс + gate «нет подписчиков — нет работы» + частичные индексы по состоянию | ✅ | **P4** |
| 8 | Правило заморозки: элемент публичной поверхности входит в снапшот, только если у него есть точка испускания и тест (иллюстрация — мёртвые kinds 46001–46012, мёртвые конфиг-ключи, пустая таблица) | ⚠️→✅ | **P2.1/P2.4/P2.8**, **P5** |
| 9 | TTL presence = 3 × heartbeat; пара «частота клиента ↔ TTL сервера» — часть контракта | ✅ | **P2.4**, **P2.5** |
| 10 | Sha256 контента вложения: дедупликация + серверная перепроверка + тип по магическим байтам | ✅ | **P4**, **P2.5** |
| 11 | «Storage is not authoritative»: право на файл — из БД, не из знания URL; развилка proxy vs presigned решается явно | ✅ | **P2.5** + D-запись |
| 12 | Счётчики/сводки — пересчёт из БД после коммита, а не инкрементальный патч в вещании | ✅ | **P2.3**, **P4** |
| 13 | Индекс окна = `(контейнер, created_at DESC, id)`; частичные индексы под `deleted_at IS NULL` и под состояния очередей | ✅ | **P4** |
| 14 | Миграции forward-only: починка следующей миграцией, а не редактированием выпущенной | ✅ | **P3/P4**, **P8** |
| 15 | Дедупликация периодических запусков уникальным ключом `(subject, scheduled_for)` | ✅ | **P4** |
| 16 | Fail-closed при недоступности хранилища лимитов; понятный `retry in {n}s` | ✅/✔️ | **P2.5**, **P5** |
| 17 | Разные квоты для людей и ботов/агентов | ✅ | **P2.4**, **P4** |
| 18 | Архивация идентичности (NIP-IA): исчез из списков, история цела | ✅ | **P4**, **P2.5** |
| 19 | `hidden_at` (скрыть у себя) ≠ `left_at` (выйти) | ✅ | **P4** |
| 20 | Единый машиночитаемый реестр типов событий + выделение класса «серверные проекции» | 🔁 | **P2.3**, **P2.8** |
| 21 | Реплей после обрыва с ε-перекрытием и приоритетом видимого канала → требование к курсору | ✅ | **P2.5** |
| 22 | Анти-петля агентов: явная метка «машинное сообщение» + барьер по типу | ✅/✔️ | **P1**, **P2.3** |
| 23 | Версионирование политики вступления по sha256 текста | ✅ | **P8** |
| 24 | Reference-факт цитируется по коду/миграции, а не по повествовательной доке | ✅ | **P8.2**, **P0.3** |

## 12. Сводка «не наш кейс» (дельта)

| Идея | Почему |
|:--|:--|
| Blossom как протокол медиа (kind 24242 auth, BUD-01/02/11), сайдкар-метаданные в объектном хранилище | Требует криптоидентичности и отсутствия БД; у chatom есть таблица вложений и auth хоста |
| Форумная подсистема buzz (45001–45003) | Слабее пакета `chatom/forum`: нет агрегата голосов, дедупликации голоса, принятого ответа, форумной модерации |
| Workflow-движок и диапазон 46001–46012 | Вне скоупа ядра; к тому же не дошит (approvals, `send_dm`, `set_channel_topic`) |
| Push-gateway как отдельный доверительный домен с App Attest и делегациями | Инфраструктура standalone-продукта; для chatom пуш — драйвер |
| Триггеры PL/pgSQL как носитель инвариантов | Пакет ставится в чужую БД и обязан жить на SQLite в тестах; переносимы `CHECK` и частичные unique-индексы |
| GUC как «разрешение на удаление» для скорректированного писателя | Хрупкий session-локальный self-authorization |
| Fail-closed отклонение картинок с EXIF, ISO-BMFF-валидация видео | Продуктовая политика, не ядро пакета; место — точка расширения `AttachmentProbe` |
| Per-device read-state, gift-wrap, Nostr wire | (подтверждено повторно, см. `ref-block-buzz.md`) |

## 13. Что этот разбор поднял для `open-questions.md`

Кандидаты в трекер (решение о заведении — за фазой-адресатом, не за этим документом):

1. **Форма PK и партиционируемость** `chatom_messages`: составной PK `(created_at, id)` сейчас,
   партиционирование по диапазону id, или отказ от партиционирования как обещания. Затрагивает
   FK зависимых таблиц → ломающая правка после freeze. → **P4**
2. **Роль `bot` в `MemberRole`** и двумерность матрицы прав (роль актёра × роль цели). → **P1/P2.1**
3. **`PresenceStore::keys(pattern)`** — оставить (и заморозить `KEYS`) или заменить bulk-контрактом
   до заморозки. → **P2.1**
4. **Судьба тела удалённого сообщения**: аудит (хранить) vs erasure (зачищать) и точка расширения
   для GDPR-запросов. → **P4/P2.6**
5. **Медиа: proxy vs presigned** и владелец жизненного цикла осиротевших файлов. → **P2.5/P4**
6. **Аренда в `chatom_outbox`** (claim + `lease_until`) — закрывать ли до freeze. → **P4**
7. **Правило заморозки для RESERVED-элементов**: конфиг-ключи и контракты без точки чтения/испускания
   в снапшот не входят. → **P2.4/P2.8**

## 14. Ограничения метода

- Разбор — статическое чтение исходников пиннутого коммита; поведение под нагрузкой проверено не
  нами, а взято из комментариев самих миграций (там, где авторы приводят замеры — это отмечено).
- Пометка `[вывод]` означает «следует из кода, но прямо в доках не утверждается».
- Клиентские оси (§10) покрыты грепом по `desktop/`, `mobile/`, `crates/buzz-cli`; отсутствие
  находки трактуется как отсутствие механизма — это сильное, но не абсолютное утверждение.
- Точка клампа REQ-`limit` (поправка №2 в §0) осталась неподтверждённой — единственный
  сознательно оставленный хвост.
