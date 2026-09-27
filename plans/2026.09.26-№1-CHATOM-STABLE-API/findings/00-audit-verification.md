# F00 — Верификация аудита 2026-09-25 против кода

Источник: `audits/2026-09-25-audit.md`. Вердикты: **CONFIRMED** (код подтверждает), **PARTIAL**
(частично устарело/неточно), **OUTDATED** (уже решено), **DISAGREE** (не согласен с рекомендацией),
**MISSED** (аудит не заметил). Колонка «Фаза» — владелец исправления в PLAN2.

## Критические риски аудита

| ID | Утверждение аудита | Вердикт | Факт / позиция PLAN2 | Фаза |
|:--|:--|:--|:--|:--|
| A-01 | Нет формальной границы public API | PARTIAL | Есть `docs/reference/public-surface.md`, `semver-policy.md`, API-snapshot, arch-gates. Но: фасад возвращает конкретные сервисы/Eloquent-модели; companion SPI — неявный allowlist ~60 core-типов (ADR-0004); `@internal` нигде; snapshot защищает всё публичное без классификации. Нужна явная классификация Application API / Extension SPI / Integration / Internal с машинной проверкой. | P04 |
| A-02 | `delivery` пишет в корневой `Chatom\` | CONFIRMED + шире | Так же делают attachments, presence, search (4 пакета). D24 (PLAN1) сохранил FQCN ради совместимости — совместимость не нужна (нет публикаций). | P02 |
| A-03 | Core владеет delivery-схемой и конфигом | CONFIRMED + шире | И attachments-схемой/моделью. См. F01 §Связность. | P02, P07 |
| A-04 | Нет schema lifecycle для сторонних extensions | CONFIRMED | `createAll/dropAll/expectedTables` знают только hardcoded таблицы; poll хардкодит default-панель. | P07, PLAN3.P08 |
| A-05 | Security pipes можно удалить override-ом | PARTIAL | Runtime-assert трёх стадий есть (D07). Остаётся: проверка на каждый send вместо compile; extra-пайпы без якорей после persist; outbox-запись (`TriggerWebhooks`) удаляема; нет pipeline у других команд. | P06 |
| A-06 | Генерируемые миграции зависят от mutable vendor-кода | CONFIRMED | Доказательство — пара миграций 000003/000015 (F01). | P07 |
| A-07 | `createAll()` не восстанавливается после partial failure | CONFIRMED | Base-таблицы без guard. | P07 |
| A-08 | Нет доказанного performance envelope | CONFIRMED | `tests/Performance` есть, SLO/профилей/регресс-гейта нет. `docs/reference/scale-contract.md` — проверить заявления. | PLAN3.P11 |
| A-09 | Несогласованное Composer-именование | CONFIRMED | 2 vendor-а + GitHub org третий. | P02 |
| A-10 | Терминология `Panel/Delivery/Extension` слишком широкая | CONFIRMED | Плюс `members`/`participants`, `panel`/`panel_id`, `user_id`/`sender_id`/`actor`. | P03 |

## Детальные рекомендации аудита

| ID | Рекомендация | Вердикт | Позиция PLAN2 | Фаза |
|:--|:--|:--|:--|:--|
| A-11 | Структура `Chatom\Internal\…` + `@api/@internal` | AGREE (уточнено) | PHPStan `@internal` проверяет только по top-level namespace (`Chatom\`) — для межпакетных границ бесполезен. Нужны атрибуты-маркеры + собственный arch-gate (FQCN→пакет→слой). См. research R-03. | P04 |
| A-12 | Узкие application services (`SendsMessages`…) | AGREE | Интерфейсы-команды + immutable result/view DTO; фасад — тонкий. Возврат Eloquent-моделей из Application API — решение Q-MODELS. | P04 |
| A-13 | `roave/backward-compatibility-check` в CI | AGREE, позже | Требует PHP ≥8.4 для запуска (8.22.0), `@internal` не исключает автоматически, в монорепо — per-package запуск с `--from`. До 1.0-RC сравнивать не с чем (API ломается намеренно). Вводится на RC; до этого — собственный классифицированный snapshot. | PLAN3.P12, PLAN3.P14 |
| A-14 | Deprecation aliases при переносах | DISAGREE | Нет потребителей → переносы без алиасов, одним изменением. Алиасы = вечный мусор в 1.0. | P02, P03 |
| A-15 | Split `delivery` → outbox + webhooks + broadcasting | PARTIAL | Transactional outbox — инвариант core (запись события в той же транзакции, что и сообщение; receipts ссылаются на delivery intent). Предложение: generic outbox + relay-контракт в core; `webhooks` и `broadcasting` — отдельные пакеты; мета-пакет `delivery` не нужен. Решение Q-TOPOLOGY. | P00, P02 |
| A-16 | Vendor `axiomasoft/*` | AGREE (решение владельца) | Все три vendor свободны на Packagist; GitHub org = `axiomasoft`. Q-VENDOR. | P00, P02 |
| A-17 | `ChatomPlugin` + `PluginRegistrar` + capability manifest | AGREE (расширено) | + компиляция в кэш (`chatom:optimize` через `ServiceProvider::optimizes()`), + frontend-часть плагина (renderer registry), + testkit. | PLAN3.P08 |
| A-18 | Pipeline stages DAG `before/after/requires` | AGREE | Компиляция при boot/optimize, детерминированный topo-sort с tie-break по id, invariants. | P06 |
| A-19 | `ExtensionPayloadCodec` с `upgrade()` | AGREE (уточнено) | Цепочка пошаговых upgraders v→v+1, lazy-upgrade при чтении, `chatom:extensions:upgrade` для eager. Unknown node → `UnknownExtensionNode`. | PLAN3.P08 |
| A-20 | `voice` → `voice-message` | AGREE (решение) | Q-NAMING. | P03 |
| A-21 | Детерминированные исторические миграции / versioned installer | AGREE (усилено) | Нет установок → **сквош всех миграций в замороженный baseline v1** перед 1.0; дальше только forward-шаги, неизменяемые после релиза. | P07 |
| A-22 | Journal `chatom_panel_schema_versions` | PARTIAL | Research R-05: не держать две «истины». Laravel `migrations` — единственный журнал исполнения; собственная таблица только если нужна checksum/plugin id — решение Q-SCHEMA. | P07 |
| A-23 | Two-panel system suite (10 сценариев) | AGREE | Обязательный release-gate. | P07, P05 |
| A-24 | Collision `(connection, schema, table)` | AGREE | В compile-шаге. | P07 |
| A-25 | Дубль индекса position | AGREE, без «сначала EXPLAIN» | UNIQUE создаёт индекс в PG/MySQL/SQLite; удаляется при сквоше baseline; EXPLAIN-регресс-тест добавляется в PLAN3.P11. | P07, PLAN3.P11 |
| A-26 | bigint для position/counters «если подтвердит нагрузка» | DISAGREE | Данных нет → bigint сейчас дешевле, потом — миграция огромных таблиц. Делаем bigint в baseline безусловно. | P07 |
| A-27 | Отказ от gapless position | DISAGREE | Research R-06: gapless per-channel через короткую транзакцию с row-lock — корректный дизайн; потолок = сериализация в одном канале. Сохраняем, документируем потолок, меряем в PLAN3.P11. | P07, PLAN3.P11 |
| A-28 | JSON-колонки: query-инварианты не в JSON | AGREE | Правило в data-model + arch/schema gate. | P07 |
| A-29 | Config split per package | AGREE | Каждый пакет — свой root key/файл. | P05 |
| A-30 | Typed immutable config objects | AGREE | Удалить `Support\Config` static-геттеры и raw `config()` в runtime. | P05 |
| A-31 | `allow_unsafe_unbounded_content` | AGREE | Unsafe только явным флагом, в production — отказ при boot. | P05 |
| A-32 | Webhook secrets: `WebhookSecretStore`, KMS | PARTIAL | Шифрование уже есть (`encrypted` cast). Контракт store + отсутствие секретов в логах/исключениях/очередях + тест ротации — да; KMS-реализация — вне 1.0 (контракт достаточен). | PLAN3.P09 |
| A-33 | Private network egress → privileged, CIDR allowlist | AGREE | + cloud-metadata ranges запрещены всегда. | PLAN3.P09 |
| A-34 | Voice probe hardening | AGREE | Проверить: argv-массив, timeout, лимиты вывода, размер до probe. | PLAN3.P09 |
| A-35 | Архитектурные тесты (список) | AGREE | Расширить существующий `ArchitectureGateScanner`, а не добавлять второй инструмент; `shipmonk/composer-dependency-analyser` — для composer-зависимостей per package. | P01, P04 |
| A-36 | Mutation thresholds по зонам | AGREE | Сейчас `minMsi: 0`. | PLAN3.P12 |
| A-37 | Plugin testkit пакет | AGREE | `chatom/testkit` (имя по Q-VENDOR). | PLAN3.P08 |
| A-38 | Нагрузочные профили/инструменты (k6, pg_stat_statements…) | AGREE | PLAN3.P11. | PLAN3.P11 |
| A-39 | Контрольный эксперимент `acme/chatom-poll` без правки core | AGREE (как acceptance) | Синтетический плагин `Acme\ChatomBadge` вне monorepo-namespace + все first-party companions только через SPI. | PLAN3.P08 |

## Что аудит пропустил (MISSED)

| ID | Находка | Фаза |
|:--|:--|:--|
| M-01 | Нет публикаций → окно бесплатных breaking changes; всё «переименовать/перенести» надо сделать ДО первой публикации. | P00 |
| M-02 | PHPStan level 6 и 5 из 9 пакетов не анализируются вообще. | P01, PLAN3.P12 |
| M-03 | Все тесты в корневом `tests/` — пакеты нельзя проверить изолированно (противоречит «максимально независимы»). | P01, P02 |
| M-04 | Миграции хардкодят `id('default')` — настроенная default-панель (connection/prefix) игнорируется. | P07 |
| M-05 | Документация расходится с кодом (namespaces `Chatom\Delivery\`, `^0.1`, «индексы явно именованы», «MySQL поддерживается»). | P01 (claim gate), PLAN3.P13 |
| M-06 | CI: Laravel 11 уже EOL (security до 2026-03-12); PHP 8.5 нет; MySQL нет. | P01 |
| M-07 | Две транзакционные обёртки в send-pipeline; pipeline только у send. | P06 |
| M-08 | Смешанная организация кода (слои + Reactions feature-first pilot с bridge-дублями). | P03 |
| M-09 | Комментарии в коде ссылаются на историю плана (Slice/D-номера/TODO(slice-6)) — шум для читателя пакета. | PLAN3.P12 |
| M-10 | Webhook-подпись в собственном формате; индустриальный стандарт Standard Webhooks 1.0 (OpenAI/Anthropic/Svix…). | PLAN3.P10 |
| M-11 | Event envelope собственный; CloudEvents 1.0 даёт стандартную семантику (`id/source/type/time/dataschema`). | PLAN3.P10 |
| M-12 | JS-клиенты в общей `clients/` → нарушает независимость пакетов; peer `"*"`; нет publint/attw/линтера. | P02, PLAN3.P10, PLAN3.P12 |
| M-13 | Уже существуют OpenAPI 3.1.1 + 22 JSON Schema событий — план должен их развивать, а не создавать заново. | PLAN3.P10 |
| M-14 | `EventFamilyRegistry` — static mutable кэш (Octane/queue-worker lifecycle). | P05 |
| M-15 | `receipts` на DB `enum`; `attachments` смешивает string и strategy-aware ключи. | P07 |
| M-16 | Модели/Policies не-final и являются точкой расширения через `Panel::models()/policies()` — это SPI, который нужно явно спроектировать или закрыть. | P04 |

## Досверка покрытия аудита (2026-09-26, после дизайна P01)

Проход по всем разделам `audits/2026-09-25-audit.md` (включая «Задания для агента» P0–P2) против
A-01…A-39 / M-01…M-16 и текстов фаз. Аудит `audits/2026-09-22-audit.md` закрыт PLAN1
(`plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/coverage.md` — трассировка CH-backlog;
68/68 items 🟢, Known Deviations пусты) — повторно не разбирается. Ниже — аспекты, не имевшие
явного владельца; внесены в Scope соответствующих фаз (строка «Аудит G#»).

| ID | Аспект аудита (раздел) | Позиция | Фаза |
|:--|:--|:--|:--|
| G-01 | Package combinations: install, migrate, upgrade, **rollback, uninstall** каждой комбинации (§Тестовая стратегия / Package combinations) | AGREE: uninstall/rollback компонента — шаг schema lifecycle; матрица комбинаций — release-gate | P07, PLAN3.P14 |
| G-02 | Integration: S3-compatible storage вложений, worker restarts / `queue:restart` (§Integration tests) | AGREE: MinIO в bench/integration окружении; restart-сценарий очереди в lifecycle-тестах | P05, PLAN3.P11 |
| G-03 | Документировать query contracts и owned indexes (§Задания P2) | AGREE: у каждого пакета — таблица «запрос → индекс-владелец» в docs data-model, сверяется с EXPLAIN-тестами | P07, PLAN3.P11, PLAN3.P13 |
| G-04 | Практики Spatie: предсказуемые publish tags, единый skeleton пакета, нет бизнес-логики в ServiceProvider, тест каждой регистрации (§Сравнение со Spatie) | AGREE без `laravel-package-tools` как зависимости (решает PLAN3.P08 при дизайне); правило publish tags `chatom-<pkg>-<kind>` | P05, PLAN3.P08 |
| G-05 | Кандидаты переименований (§Именование / Другие кандидаты): `PanelTablesBuilder→ChatSchemaInstaller`, `extensions→message_extensions`, `ExtensionPayload→MessageExtensionPayload`, `AttachExtensions→PersistExtensionState`, `OperationReceipt→IdempotencyReceipt`, `Chatable→ChatActor`, `DeliveryAttempt→WebhookDeliveryAttempt` | Каждый — явная строка glossary с вердиктом (принять/иное имя/оставить + причина) | P00.3, P03 |
| G-06 | Чеклист plugin testkit из 10 проверок (§Contract test kit) | AGREE: все 10 — обязательные reusable-тесты testkit | PLAN3.P08 |
| G-07 | Unit-уровень без Laravel container там, где не нужен (§Unit tests) | AGREE: правило для новых компилируемых компонентов (config compiler, pipeline graph, collision detector, codecs) | P05, P06, P07, PLAN3.P08 |
