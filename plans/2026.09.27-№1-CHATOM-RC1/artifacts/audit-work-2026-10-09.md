# Аудит всей выполненной работы PLAN3 — 2026-10-09

**Вердикт: ATTENTION.** Семь подтверждённых дефектов исправлены и проверены. Формальное независимое одобрение P12.19 остаётся открытым из-за отказа маршрутизатора Task. Этот отчёт не подтверждает готовность релиза, отменённую владельцем в D43.

Исходный HEAD: `621ea8af467d8440bfadc5a072e0b836f4ba7689`; исходный worktree чистый. Текущая кандидатура — worktree с hash `9d18e8c30b45e93555d8ccf33ac32b80df66824466c3ea98b75981a50a5c4177`; состав в `audit-2026-10-09/product-fingerprint.json`. Commit/push/publish не выполнялись.

Поручение владельца: «проделать и ИСПОЛНИТЬ аудит по всей проделанной работе по плану. Но не запускать длинные прогоны и мутаторы». Оно разрешает исправления в этой сессии; обычный read-only режим Task audit расширен этим прямым поручением. Одна сессия, без subagents, внешних reviewers и второго полного аудита.

## Находки и действия

| ID | Severity | Итог | Где / владелец | Сценарий и доказательство |
| --- | --- | --- | --- | --- |
| A01 | major | fixed | `packages/webhooks/src/Internal/Services/EndpointAudience.php:94` · P09.1 | Старый endpoint видел public-профиль после назначения corp и разрешал delivery_scope=storage. SQLite regression до исправления не бросал исключение; после отказ сохраняет текущий профиль, scope, revision и audit. Проверяется актуальная строка под lockForUpdate. |
| A02 | major | fixed | `packages/webhooks/src/Internal/Services/EndpointAudience.php:94` · P09.1 | Два снимка revision=1 обновляли разные поля и оставляли revision=2 вместо 3. Первая URL-правка сохранялась, но destination revision не различал обе операции. Regression доказывает сохранение нового URL, новых events и последовательный increment. |
| A03 | minor | fixed | `packages/webhooks/src/Internal/Services/EndpointAudience.php:94` · P09.1 | При отказе AuditRecorder endpoint уже был сохранён. Regression до исправления оставлял revision=2; теперь исключение откатывает endpoint до revision=1. Audit вызывается до commit. Это не распределённая атомарность: default recorder использует application/default-space connection. |
| A04 | major | fixed | `packages/core/js/core/hydration.ts:63` · P12.16 | GET, начатый до removeChannel/recovery clear, возвращал сообщение в очищенный канал. Regression воспроизводит восстановление строки до исправления. Отсутствующая после чтения исходная строка теперь завершает запрос без записи; disconnect/tombstones продолжают действовать. |
| A05 | minor | fixed | `packages/core/js/core/hydration.ts:79` · P12.16 | Реакция или extension.updated меняли проекцию без message revision; запоздавший GET той же revision затирал её. Реакция воспроизведена красным тестом; отдельный node regression проверяет тот же interleaving. Изменение nodes/reaction_summary во время запроса вызывает повторное чтение, максимум три попытки, затем recovery. |
| A06 | minor | fixed | `packages/core/src/Support/Internal/KeyShape.php:25` · P15.1 | Предварительная проверка PostgreSQL lookup принимала любое число из цифр, включая 9223372036854775808. Три out-of-range unit cases были красными; теперь сравнение десятичных строк учитывает signed bigint bound и ведущие нули. PostgreSQL SQL-error/HTTP500 не воспроизводился live; доказаны ошибочное допускающее условие, вызывающие repository paths и bigint grammar установленного Laravel. |
| A07 | major | fixed | `scripts/test-quality-sensitivity.sh:197` · P15.5 | Sensitivity script ссылался на отсутствующий tests/Unit/Support/TestDatabaseGuardTest.php и объявлял любой отказ skip. Ранее P15.5 действительно сохранил этот skip. Добавлен настоящий unit carrier в tests/Unit/Testkit, проверяются env/opt-in/driver/host/db и workers, отказ теперь завершает gate. 13 unit tests зелёные; live shell block принимает child0 и отвергает child7 (wrapper1). Полный sensitivity script не запускался. |
| A08 | minor | open, known | `plans/2026.09.27-№1-CHATOM-RC1/phases/P12/P12.19.json:5` · P12.19 | P12 закрыта с историческим summary только 14 items, хотя её текущий список содержит 19, включая открытый P12.19; plan.status=done и next предлагает archive. plan.py check выдаёт phase_closure_stale. Попытка start P12.19 отклонена ROUTE_UNDERSHOOT для переданного codex/gpt-6 (implementation), необходим frontier. Ни статус, ни model/session evidence не подменены. Самостоятельная проверка новых исправлений не выдана за независимое post-fix одобрение. |

Красные воспроизведения сохранены в `webhooks-red.log`, `hydration-red.log`, `key-shape-red.log`; итоговые результаты — в `checks.json` и перечисленных ниже логах. Webhook stale-policy finding не заявлен как воспроизведённый SSRF: delivery gates продолжают перепроверять policy. Исправление восстанавливает инвариант конфигурации.

## Объём и метод

Сверены все **74** пункта девяти фаз: **58** `done`/`done_with_deviations` (40 + 18), **15** `skipped`, **1** `todo`. Инвентарь содержит исходные scopes/files/validation/results. Для выполненных пунктов сопоставлены итоговые артефакты, зависимости пакетов, предыдущие аудиты и результаты P15; fresh checks сосредоточены на изменённых рисках и публичных границах. Исторические exit0 не переобъявлены новыми прогонами.

В `prior-evidence-delta.json`: из 112 anchor files прежнего аудита 90 byte-identical, 16 изменены, 6 перемещены. Для всех шести найден актуальный путь (`relocations.json`); внешний acme-badge проверен свежим owning suite. Это anchor inventory прежнего отчёта, а не доказательство неизменности всего репозитория.

| Фаза | Проверенный результат | Новые/переиспользованные доказательства |
| --- | --- | --- |
| P08 | Plugin SPI, graph/disable/cache, nodes/codecs/upgraders, 8 companions, registry Vue/React, testkit, external badge, Agent SPI. | Fresh plugins/nodes/agents tests, API/classification/ownership, package direction/registration, all core client contexts, acme-badge; прежние owning Contract suites и P08 completion artifacts для неизменных контрактов. |
| P09 | Egress/private policy, secret store/rotation/redaction, media guards, auth matrix and scanner gates. A01–A03 относятся к management integration. | Fresh 42 webhook egress/security cases и API boundaries; прежние SecretNoLeak, media/probe и auth matrix evidence; никакого реального outbound HTTP. |
| P10 | CE envelope/ActorRef/origin, Standard Webhooks, problem+json/OpenAPI, generated TS/AsyncAPI, clients/recovery/versioning. | Fresh contracts/AsyncAPI/docs generators, API snapshot, core/client tests and all owning typechecks. Подпись и прочие неизменные wire tests — прежний аудит/P15 evidence. |
| P11 | Stand/result schema, query-plan contracts, unread/reaction hotspots, attachment storage resolver, comparison policy/envelope and deferred qualification. | Fresh CompareGate/QualificationEvidence/SweepEvidence validators; code/diff и P11/P15 artifacts. Новых timed benchmarks, Docker stand, live query-plan runs нет; P14.6 отменён D43. |
| P12 | Max/strict/public types, hygiene, JS gates, BC/mutation infrastructure, signed cursors, hybrid hydration, public testkit; corrections P12.15–18. | Fresh affected PHPStan/Pint/Rector, 46 JS quality controls, API/ownership/residue, all client contexts and typechecks. P12.19 lifecycle mismatch записан A08; MSI не проверялся. |
| P13 | Diátaxis, package-owned sync, generated command/API/compatibility refs, claims, guides, README/changelog/policies, compile diagnostics/About/Boost. | Fresh docs:check (all declared generators, 419 fences/14 claims, negative controls), PackageDocs and compile error tests, чтение docs/examples/About/providers. Документация исправлений обновлена в sources и синхронизирована. |
| P15 | Recorded PHP/PG/MySQL/JS/consumer suites, fixes D38/D39, test acceleration and same-revision/HEAD^→HEAD BC preparation. | Read convergence/regression/timings and changed persistence/schema/TestCase/TestDatabaseGuard paths; fresh schema comparator and test identity checks. Root full suites/real PG/MySQL/BC installation не повторялись. Prepare evidence не является release BC verdict. |
| P16 | Все три mutation пункта skipped по D42. | Решение/статусы сверены; Infection, coverage collection и пороговые MSI runs не запускались. |
| P14 | Все шесть пунктов skipped по D43, без freeze/readiness/publish. | Решение/статусы сверены; phase P14 не восстановлена этим аудитом. |

## Проверки

Каждый вызов ограничен timeout 20–60 секунд; фактические тестовые группы — обычно менее 10 секунд. SQLite `:memory:` и fresh Testbench skeleton. Ни full PHP suite, ни PG/MySQL stand, ни mutation runner/production coverage, ни perf benchmark, ни install/update зависимостей не запускались.

| Scope | Итог | Лог |
| --- | --- | --- |
| API manifests/classification/ownership/package docs | exit 0; 27 passed | `audit-2026-10-09/api.log` |
| package boundaries/plugin registration/core residue | exit 0; 9 passed | `audit-2026-10-09/public-boundaries.log` |
| plugins/nodes/agents/bench validators/compile diagnostics/schema comparator | exit 0; 156 passed | `audit-2026-10-09/bounded-behaviors.log` |
| current endpoint/egress/delivery policy | exit 0; 42 passed | `audit-2026-10-09/webhooks-final.log` |
| configured test identities and worker isolation | exit 0; 13 passed | `audit-2026-10-09/db-guard.log` |
| bigint bounds | exit 0; 10 passed | `audit-2026-10-09/key-shape.log` |
| external plugin consumer example | exit 0; 11 passed | `audit-2026-10-09/acme-badge.log` |
| core/Vue/React/widget clients | exit 0; 157 + 113 + 30 + 15 passed | `audit-2026-10-09/core-clients.log` |
| JS quality gate controls | exit 0; 46 passed | `audit-2026-10-09/js-quality.log` |
| all owning client types | exit 0 | `audit-2026-10-09/typecheck.log` |
| affected JS lint | exit 0 | `audit-2026-10-09/js-lint.log` |
| affected webhook PHPStan max/strict | exit 0 | `audit-2026-10-09/phpstan.log` |
| affected core PHPStan max/strict | exit 0 | `audit-2026-10-09/key-shape-analysis.log` |
| affected Pint and Rector | exit 0 | `audit-2026-10-09/php-style-final.log` |
| docs generators/contracts/claims/negative controls | exit 0; 1 passed | `audit-2026-10-09/docs-final.log` |

`bash -n scripts/test-quality-sensitivity.sh` и `git diff --check` прошли. Локальные отрицательные shell controls DB gate — `db-guard-shell-controls.json`. Первоначальный Rector dry-run обнаружил AppToResolve/arrow/new-call style в затронутом тесте: применён Rector только к этому файлу, финальный scoped Pint/Rector зелёный. Ошибки запуска (неверный путь Composer и отсутствующий ClientSurfaceTest) исправлены и не классифицированы как дефекты продукта; клиентский export surface проверяется настоящим `clientSurface.test.ts`.

## Незакрытые границы

- **P12.19**: аудит первоначальной работы выполнен текущей сессией; собственные исправления имеют self-check + regressions, а не отдельное post-fix одобрение. Формальное start отклонено маршрутизатором, статус остаётся todo. Exact refusal — `review-start.log`; item требует frontier/high. Рекомендация для отдельной соответствующей сессии: `$ task:plan-run 2026.09.27-№1-CHATOM-RC1 P12.19`. Archive сейчас не рекомендуется, несмотря на semantic next из существующего закрытого carrier.
- **D39**: остальные MySQL identifier collations (client_message_id/instance_id/slug) оставлены как ранее согласованный follow-up; broader schema policy не выбиралась и новый live collision не заявлен.
- **P09 baseline agents**: trusted callback RunAgentHandler вызывается до downstream message membership check. Прежний review явно ограничивал доказательство запретом persistence reply, без обещания suppression всех внешних host effects. Здесь такая гарантия не добавлена.
- **D42/D43**: MSI/security/consistency mutation floors, release freeze/matrix/qualification/bench/readiness и publish не доказаны и не возобновлены.
- **Plan bookkeeping**: phase_closure_stale плюс 16 прочих предупреждений lint относятся к старым unit files/context binding; `plan.py check`: 0 errors, 17 warnings. Execution results и закрытия не переписаны вручную в обход lifecycle.

Применён установленный canonical `packages/task/commands/plan-audit.md` (новый JSON API), а не retired v2 route_evidence/plan-work facade из старого cached adapter. Cached adapter первоначально требовал `"Routing: frontier/xhigh -> gpt-6-astra/xhigh"`; текущий P12.19 непосредственно требует `frontier/high`. Реестр Task отклонил попытку `codex/gpt-6` как implementation. Модель/effort/session не подменялись, фиктивных native GREEN receipts нет.

## Матрица всех пунктов

Статусы — исходные canonical carriers, не оценка аудитора. `done_with_deviations` не приравнивается к полному acceptance. Для skipped сохраняется решение владельца/перенос; для todo сохраняется открытая работа. Evidence по каждому завершённому пункту находится также в исходном `result` из inventory.

| Пункт | Исходный статус | Результат | Аудиторский carrier |
| --- | --- | --- | --- |
| P08.1 | done | Plugin/Manifest/Registrar SPI + компилятор графа + кэш + disable | сверен result + P08 coverage |
| P08.2 | done | Nodes: NodeDefinition, codecs/upgraders, UnknownNode, eager upgrade команда | сверен result + P08 coverage |
| P08.3 | done | Перевод attachments + voice-message (включая финальные SPI вместо временных точек PLAN2.P02) | сверен result + P08 coverage |
| P08.4 | done | Перевод poll, forum | сверен result + P08 coverage |
| P08.5 | done | Перевод webhooks, broadcasting, presence, search; удаление LegacyRegistration | сверен result + P08 coverage |
| P08.6 | done | Frontend registry в `@axiomasoft/chatom` + плагинные фабрики в JS-пакетах | сверен result + P08 coverage |
| P08.7 | done | Testkit (PHP+JS) | сверен result + P08 coverage |
| P08.8 | done | `examples/acme-badge` + CI-доказательство + docs «Writing a plugin» | сверен result + P08 coverage |
| P08.9 | done | Agent SPI (боты-участники) + пример бота из отдельной таблицы | сверен result + P08 coverage |
| P09.1 | done | Egress profiles, metadata deny-list, privileged ability + audit | сверен result + P09 coverage |
| P09.2 | done | Secret store + no-leak сканеры + ротация | сверен result + P09 coverage |
| P09.3 | done | Voice-message probe + attachments lifecycle hardening | сверен result + P09 coverage |
| P09.4 | done | Негативная матрица авторизации (генерируемая) | сверен result + P09 coverage |
| P09.5 | done | Fuzz/property тесты + CI security гейты + SECURITY.md | сверен result + P09 coverage |
| P09.6 | done | Review P09 | сверен result + P09 coverage |
| P10.1 | done | CloudEvents envelope v1 + ActorRef/origin + схемы событий по пакетам | сверен result + P10 coverage |
| P10.2 | done | Standard Webhooks v1 подпись/заголовки + whsec + dual signature | сверен result + P10 coverage |
| P10.3 | done | problem+json + OpenAPI по пакетам + агрегатор + conformance маршрутов | сверен result + P10 coverage |
| P10.4 | done | Генерация TS-типов, удаление ручных wire-типов, AsyncAPI | сверен result + P10 coverage |
| P10.5 | done | Клиенты: CE-envelope, unknown-event, recovery, lint/publint/attw/size, поверхности | сверен result + P10 coverage |
| P10.6 | done | Wire versioning policy + docs + reconciliation | сверен result + P10 coverage |
| P10.7 | done | Review P10 | сверен result + P10 coverage |
| P11.1 | done_with_deviations | Окружение, датасеты, формат результатов | сверен result + P11 coverage |
| P11.2 | done_with_deviations | Профили + сбор метрик; baseline прогон | сверен result + P11 coverage |
| P11.3 | done_with_deviations | Query-plan регресс-тесты | сверен result + P11 coverage |
| P11.4 | done_with_deviations | Проверка гипотез hotspots + доказанные исправления | сверен result + P11 coverage |
| P11.5 | done_with_deviations | CI-гейт + публикация envelope | сверен result + P11 coverage |
| P11.6 | done_with_deviations | Аудит P11 F1: ключ хранения вложений и удаление S3 blobs | сверен result + P11 coverage |
| P11.7 | done | Аудит P11 F2, F5–F7: бюджет и advisory perf-smoke, docblocks, TS-пример, красный ApiManifestTest | сверен result + P11 coverage |
| P11.8 | done | Attachment own-URL suffix resolver | сверен result + P11 coverage |
| P11.9 | done | Bench policies, outcomes and deferred qualification gates | сверен result + P11 coverage |
| P11.10 | done_with_deviations | Query-plan and security fixture correction | сверен result + P11 coverage |
| P11.11 | done | Prepare local Xeon evidence before freeze | сверен result + P11 coverage |
| P11.12 | done | Final correction reconciliation | сверен result + P11 coverage |
| P11.13 | done | Fresh-checkout preflight without root Composer dependencies | сверен result + P11 coverage |
| P12.1 | done | PHPStan strict-инфраструктура и малые пакеты | сверен result + P12 coverage |
| P12.2 | done_with_deviations | 100% public type coverage и безопасный Rector для всех пакетов | сверен result + P12 coverage |
| P12.3 | done | Infection runner, per-package/zonal configs и CI selection | сверен result + P12 coverage |
| P12.4 | done | Гигиена source, final/readonly и доказуемое удаление dead code | сверен result + P12 coverage |
| P12.5 | done | JS: public types, Knip и coverage по owning package | сверен result + P12 coverage |
| P12.6 | done | PHPStan max+strict: attachments, webhooks и весь testkit | сверен result + P12 coverage |
| P12.7 | done | PHPStan max+strict: forum | сверен result + P12 coverage |
| P12.8 | done | PHPStan max+strict: компиляторы, конфигурация, документы и security core | сверен result + P12 coverage |
| P12.9 | done | PHPStan max+strict: messaging core, bench и включение общего max | сверен result + P12 coverage |
| P12.10 | skipped | Mutation: security и consistency зоны core | отмена/перенос сверены; не исполнялся |
| P12.11 | skipped | Mutation: security и consistency зоны feature-пакетов и testkit | отмена/перенос сверены; не исполнялся |
| P12.12 | skipped | Mutation: general зоны всех пакетов и полный отчёт порогов | отмена/перенос сверены; не исполнялся |
| P12.13 | done | Roave BC: изолированный инструмент, per-package сравнение и negative controls | сверен result + P12 coverage |
| P12.14 | done | Quality CI, проверка новых гейтов и передача в P13 | сверен result + P12 coverage |
| P12.15 | done_with_deviations | Аудит F2: удалить неподписанный HistoryCursor fallback | сверен result + P12 coverage |
| P12.16 | done_with_deviations | Аудит F1: гибридная доставка сообщений — content под бюджетом, GET /messages/{message}, гидратация клиента | сверен result + P12 coverage |
| P12.17 | done_with_deviations | Аудит F3: testkit как SemVer-поверхность и правила абстрактных SPI-классов | сверен result + P12 coverage |
| P12.18 | done_with_deviations | Аудит F5/F6: legacy-остатки, мёртвые deprecated-пути и ссылки на план в исходниках | сверен result + P12 coverage |
| P12.19 | todo | Scoped stabilization review непроверенных публичных контрактов (P08.3–P08.7 + коррекции) | A08; независимое одобрение открыто |
| P13.1 | done_with_deviations | IA + генераторы reference + CI актуальности | сверен result + P13 coverage |
| P13.2 | done | Tutorials/how-to/concepts под новую архитектуру | сверен result + P13 coverage |
| P13.3 | done | Plugin author guide + testkit docs + acme-badge walkthrough | сверен result + P13 coverage |
| P13.4 | done_with_deviations | Per-package README/docs, CHANGELOG-процесс, CONTRIBUTING, policies | сверен result + P13 coverage |
| P13.5 | done_with_deviations | DX: ошибки компиляции, `chatom:about`, Boost skill | сверен result + P13 coverage |
| P15.1 | done_with_deviations | Полные PHP/PG/MySQL/JS suites и reference consumers на стабилизированном коде | сверен result + P15 coverage |
| P15.2 | skipped | Mutation: security и consistency зоны core (из P12.10) | отмена/перенос сверены; не исполнялся |
| P15.3 | skipped | Mutation: security и consistency зоны feature-пакетов и testkit (из P12.11) | отмена/перенос сверены; не исполнялся |
| P15.4 | skipped | Mutation: general зоны всех пакетов и полный отчёт порогов (из P12.12) | отмена/перенос сверены; не исполнялся |
| P15.5 | done_with_deviations | Конвергенция: BC prepare всех пакетов, финальный composer check (mutation — P16, D41) | сверен result + P15 coverage |
| P15.6 | done_with_deviations | Ускорение тестовых прогонов (D40) | сверен result + P15 coverage |
| P16.1 | skipped | Mutation: security и consistency зоны core (из P15.2) | отмена/перенос сверены; не исполнялся |
| P16.2 | skipped | Mutation: security и consistency зоны feature-пакетов и testkit (из P15.3) | отмена/перенос сверены; не исполнялся |
| P16.3 | skipped | Mutation: general зоны всех пакетов и полный отчёт порогов (из P15.4) | отмена/перенос сверены; не исполнялся |
| P14.1 | skipped | Candidate freeze + manifest + инвалидация | отмена/перенос сверены; не исполнялся |
| P14.2 | skipped | Package combination matrix (PHP/Laravel/DB/JS) | отмена/перенос сверены; не исполнялся |
| P14.3 | skipped | BC baseline + release tooling dry-run | отмена/перенос сверены; не исполнялся |
| P14.4 | skipped | Release notes + readiness verdict | отмена/перенос сверены; не исполнялся |
| P14.5 | skipped | [OWNER-GATE] Публикация (manual, вне обычного исполнения) | отмена/перенос сверены; не исполнялся |
| P14.6 | skipped | Bench qualification после freeze: strict historical hotspots, candidate PR regression и SeaweedFS blob inventory | отмена/перенос сверены; не исполнялся |
