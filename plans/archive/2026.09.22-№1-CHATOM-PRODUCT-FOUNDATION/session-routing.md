# Сессионный маршрут и независимые аудиты

**Актуализирован:** 2026-09-23. Статус на входе: P00.1–P00.3 закрыты;
первый открытый пункт — P00.4. Эта таблица — точный выбор модели и сессионных
групп поверх общей классификации в `plan.md`/`roadmap.md`. Статус перед каждым
запуском всё равно берётся из generated `status.md`/item state, а не из этой даты.

Группа экономит запуск контекста: читает общий phase contract и
`execution-blueprints.md` один раз, затем закрывает пункты **по порядку** с
индивидуальными validation и receipt. Там, где указан «+ close», close-пункт
выполняется в той же сессии после зелёных предыдущих пунктов, но остаётся
отдельным lifecycle action. Если группа упирается в blocker, следующий пункт
не стартует. Не объединять через неготовую dependency, несовместимый diff или
изменённое публичное решение.

`Composer 2.5 Standard` означает именно стандартный экономичный режим, не Fast,
который в Cursor может быть выбран по умолчанию. Лестница сессии:
`Composer 2.5 Standard` < `Grok 4.6` < `Grok 4.7` < `Sol`.
`Grok 4.6` и `Grok 4.7` — оба Cursor frontier/high; `Grok 4.7` старше внутри
класса. `Sol` — три контрольных аудита с наибольшим риском необратимого дефекта.
Это рабочая оценка риска, а не утверждение о сравнительном бенчмарке.

**Правило старшей модели для батча.** Если в одну сессию объединены два или
три пункта, модель сессии = max требований членов по `plan.md` Routing
(class/effort) и Review, без ослабления gate. Любой `frontier/*` член поднимает
всю группу на `Grok 4.7`. `implementation/high` + `full` → не ниже `Grok 4.6`.
`implementation/high` + `light` → `Composer 2.5 Standard`, если в группе нет
более старшего члена. Конфликт «группа на младшей модели, пункт требует
старшую» закрывается сразу поднятием группы, а не поздним ROUTE_UNDERSHOOT.
Если модель недоступна, сохранить план проверки и выбрать ближайшую доступную
из пула без ослабления gate.
Нормативные сведения о Composer Standard/Fast и Sol проверены 2026-09-23:
[Cursor Composer 2.5](https://prod.cursor.com/docs/models/cursor-composer-2-5),
[OpenAI GPT-6 Sol](https://developers.openai.com/api/docs/models/gpt-6-sol).
Perplexity использован только для поиска сведений о моделях; решение по
Grok 4.6/4.7 опирается на локальный результат P00.1–P00.3 и риск работ, без
недоказанного ценового или benchmark ранжирования. Тариф/пул перед запуском
проверить в текущем аккаунте; это не критерий корректности плана.

В самих фазах Perplexity нужен только в узких исследовательских точках:
P01.1 (семантика), P02.1/P03.1 (support и lifecycle), P04.1 (DB conflict),
P05.1 (lock/order), P06.1 (delivery), P07.1 (wire toolchain), P08.1
(content/companion ownership), P09.1 (package/upgrade). Исполнитель ставит
один конкретный вопрос из item contract, записывает query/date/leads в
соответствующий `research/Pxx-source-register.md`, затем проверяет применимый
тезис по первичному документу или исходнику нужной версии. Новые запросы не
переоткрывают принятое D-решение без противоречащего evidence. P10–P12
потребляют уже проверенные решения и измеряют локальные артефакты.

## Запуски

| № | Последовательные пункты одной сессии | Модель | Граница и доказательство |
|:--|:--|:--|:--|
| S01 | P00.4 → P00.5 | Grok 4.7 | Синтез source/claim/owner, затем заморозка P00 baseline. Оба пункта frontier/high → старшая модель группы. |
| S02 | P01.1 → P01.2 | Grok 4.7 | Primary-source ledger, glossary/trust/storage boundaries. |
| S03 | P01.3 → P01.4 | Grok 4.7 | Outcomes/replay и независимые ordering/read/delivery axes. |
| S04 | P01.5 → P01.6 | Grok 4.7 | UX01–UX07/cross-surface matrix и canon close. |
| S05 | P02.1 | Composer 2.5 Standard | Packed consumer support rows; отсутствие платформы фиксируется. |
| S06 | P02.2 → P02.3 | Grok 4.6 | Disposable DB, two-session barriers, commit-bound known-red reproducers. |
| S07 | P02.4 → P02.5 → P02.6 | Grok 4.6 | Surface fixtures, negative controls, CI, evidence close. Три пункта implementation/high+full → не Composer. |
| S08 | P03.1 → P03.2 | Grok 4.6 | Immutable compile и явный context/pipeline. |
| S09 | P03.3 → P03.4 | Grok 4.7 | Named connection, authorization и cross-panel leakage. |
| S10 | P03.5 → P03.6 | Composer 2.5 Standard | Core-only absence и runtime close. |
| S11 | P04.1 | Grok 4.7 | D19 command coverage, receipt/schema/replay contract; decision before migration. |
| S12 | P04.2 | Grok 4.7 | Savepoint, named constraint, primary readback и rollback race. |
| S13 | P04.3 → P04.4 | Grok 4.7 | Send и extension actions on one receipt/transaction boundary. |
| S14 | P04.5 → P04.6 | Grok 4.7 | Current ACL, retention/mixed versions и command close. |
| S15 | P05.1 | Grok 4.7 | D20 ordering, lock order, late-commit semantics. |
| S16 | P05.2 → P05.3 | Grok 4.7 | Membership и message position/revision with independent PG races. |
| S17 | P05.4 → P05.5 → P05.6 | Grok 4.6 | Reaction/pin/read state, private projection and transition close. |
| S18 | P06.1 | Grok 4.7 | D21 durability/audience/recovery matrix. |
| S19 | P06.2 → P06.3 | Grok 4.7 | Atomic intent/fanout, fenced lease/retry/DLQ. |
| S20 | P06.4 | Grok 4.7 | Endpoint auth, key lifecycle and hostile egress boundary. |
| S21 | P06.5 → P06.6 | Grok 4.6 | Scoped snapshot reconciliation and delivery close. |
| S22 | P07.1 | Grok 4.7 | D22 single contract owner, toolchain and compatibility. |
| S23 | P07.2 → P07.3 | Grok 4.7 | PHP implementer/caller and HTTP contract. |
| S24 | P07.4 → P07.5 → P07.6 | Grok 4.7 | Event privacy, TS convergence and wire close. |
| S25 | P08.1 | Grok 4.7 | D23 companion ownership/content threat boundary. |
| S26 | P08.2 | Grok 4.7 | Forward populated migrations and forum/poll races. |
| S27 | P08.3 → P08.4 | Grok 4.7 | Hostile content/media lifecycle and companion close. |
| S28 | P09.1 | Grok 4.7 | D24 selective public/data evolution before package edits. |
| S29 | P09.2 → P09.3 | Grok 4.7 | Artifact graph, fresh/populated/mixed-version proof. |
| S30 | P09.4 → P09.5 | Grok 4.6 | Bounded Reactions pilot, architecture gate and close. |
| S31 | P10.1 → P10.2 | Grok 4.7 | D25, measured baseline/query/index/contention evidence. P10.1 frontier/high поднимает группу. |
| S32 | P10.3 | Grok 4.6 | Bounded telemetry, audit and read-only doctor. implementation/high+full → не Composer. |
| S33 | P10.4 | Grok 4.6 | Dry-run, scoped repair/redrive, restore and P10 close. |
| S34 | P11.1 → P11.2 | Composer 2.5 Standard | Claim/snippet gate and clean packed Laravel consumers. |
| S35 | P11.3 → P11.4 | Composer 2.5 Standard | Packed npm consumers, evidenced docs/governance and close. |
| S36 | P12.1 → P12.2 | Grok 4.6 | Freeze digests then qualify exact packed artifacts/upgrade. |
| S37 | P12.3 → P12.4 | Grok 4.7 | Candidate-sensitive gates then deterministic readiness verdict. |

S01–S37 — **максимальные рекомендуемые** группы, не требование держать
неограниченный контекст. При переполнении разделить на границе закрытого item;
не разрывать незакрытую транзакцию/миграцию между сессиями без handoff с
точными файлами, рисками и следующим тестом. Ветка P01.3/P01.4 либо
P10.2/P10.3 может выполняться независимо после общего предшественника, но
одновременное редактирование одного worktree не подразумевается маршрутом.

## Контрольные аудиты

Аудит выполняет **другая сессия**, не исполнитель проверяемой группы, по
точному diff от предыдущего контрольного commit. Это целевой review, а не
повторение всего plan-design audit, уже завершённого GREEN. Аудитор читает
state/evidence и запускает только проверки, способные опровергнуть ключевой
инвариант. Отчёт: `finding ID | severity | file/line | failing scenario |
evidence | owner item | correction/recheck`. Ошибка возвращается owning item;
после исправления нужен changed-risk recheck. Все Major/Blocker закрываются
до следующей зависимой группы.
Каждый отчёт записывается в `findings/execution-audits/Axx.md` и содержит
`from/to commit`, проверенные item IDs, команды/результаты, вердикт GREEN/RED и
список точных upstream receipts. Исполнитель следующей группы проверяет этот
файл; наличие отчёта без GREEN и без закрытия Major/Blocker не открывает gate.

| Receipt | После | Модель аудитора | Что оспорить | Gate продолжения |
|:--|:--|:--|:--|:--|
| A01 | S04 (P00–P01) | Grok 4.7 | Claim confidence/consumer unknown, CH/A/N/C ownership; outcomes/identity/order/delivery и UX01–UX07 across surfaces. | P02 не строится на ложной базе или противоречивом каноне. |
| A02 | S10 (P02–P03) | Grok 4.7 | Test isolation, genuine PG sessions, known-red sensitivity, frozen public snapshot; cross-panel leakage и mandatory pipeline bypass. | P04 получает чувствительный harness и доверенный context/storage boundary. |
| A03 | S14 (P04) | Sol | Receipt uniqueness/savepoint/rollback, duplicate child/event effects, replay ACL/retention. | Один committed outcome на intent. |
| A04 | S17 (P05) | Grok 4.7 | Late commit/history/read watermark, role races, aggregate divergence. | D20 подтверждён реальными PG трассами. |
| A05 | S24 (P06–P07) | Sol | Intent loss, stale lease, ambiguous POST, endpoint SSRF/revocation, snapshot race; PHP/HTTP/event/TS drift, viewer leak, N08. | Recovery и одна публичная семантика доказаны вместе. |
| A06 | S30 (P08–P09) | Grok 4.7 | Companion table ownership, populated migrations, hostile bytes/storage crashes; dependency direction, packed install, mixed-version compatibility. | D23/D24 upgrade и threat boundaries доказаны. |
| A07 | S35 (P10–P11) | Grok 4.7 | Measured budgets, repair authority, docs/consumer artifact truth. | P12 получает воспроизводимые evidence IDs. |
| A08 | S37 (P12) | Sol | Exact candidate digests, invalidation map, residual risks and verdict. | Release readiness verdict; публикация отдельно. |

Аудит может быть лёгким по фактическому diff, но нельзя пропустить его
инварианты из-за зелёного unit suite. Если контрольный аудит обнаруживает
публичное/продуктовое решение вне принятого D-record, сначала обновляется
decision и downstream impact, затем меняется код и повторяется proof.
Если аудитор Grok 4.7 не может разрешить конкретное противоречие по первичным
артефактам и репродуктору, эскалация Sol ограничивается этим finding, а не
повторным полным аудитом.
