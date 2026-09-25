# Трассировка аудита и требований

Статус всех строк: **запланировано**, если отдельно не указана поправка к исходной формулировке. Эта таблица доказывает покрытие планом, а не выполнение работ. Основной владелец отвечает за закрывающее evidence; поддерживающая фаза не размывает ответственность.

## Полный CH-backlog исходного аудита

| ID | Обязательство / уточнение | Владелец | Поддержка | Критерий закрытия |
|---|---|---|---|---|
| CH-001 | Изолировать mutable SendContext | P03 | P01.3/P02.3 → `findings/P02/regression-baseline.md` | Nested/interleaved/reused-container независимы |
| CH-002 | Created/replayed paths | P04 | P01.3/P06 | Повтор не создаёт новые child/domain/delivery intents |
| CH-003 | Fingerprint и conflict | P04 | P01.3/P07 | Same key/different intent → стабильный conflict |
| CH-004 | Mandatory pipeline authority | P03 | P02.3 → `findings/P02/regression-baseline.md` | Невалидная composition отвергнута до команды |
| CH-005 | Transaction connection | P03 | P04/P06 | Все atomic writes на одной фактической транзакции |
| CH-006 | Panel isolation | P03 | P01.2/P07/P08 | Dedicated/shared/aliases явно различены; negative tests |
| CH-007 | Membership races | P05 | P02.3 → `findings/P02/regression-baseline.md` | Transition/counter корректны при concurrent add/remove/rejoin |
| CH-008 | Unread cursor | P05 | P01.4/P07 | Tuple, monotonicity, scope/deletion/late commit policy |
| CH-101 | Enum validation | P07 | P03 | HTTP invalid input 4xx; PHP domain rules не обходятся |
| CH-102 | Pagination bounds | P07 | P10 | 0/negative/float/huge/cursor abuse bounded и documented |
| CH-103 | Explicit error codes | P07 | P01.5/P02.4 → `findings/P02/public-contract-baseline.md` | Class rename не меняет machine code |
| CH-104 | Package JSON errors | P07 | P03 | Custom prefix/Accept работают, чужие routes не затронуты |
| CH-105 | Event envelope | P07 | P01.5/P06 | Schema/version/audience согласованы с HTTP/SDK |
| CH-106 | Transport guarantees | P06 | P01.4/P07 | Crash/retry/recovery evidence, honest delivery semantics |
| CH-107 | Membership queries | P10 | P05 | Нет unbounded pluck; SQL plan и dataset приложены |
| CH-108 | Activity vs last message | P05 | P01.4/P07 | Пустой channel корректно представлен и пагинируется |
| CH-201 | Glossary | P01.2 | P01.6/P11.4 | Actor/participant/membership/viewer однозначны |
| CH-202 | ChannelMember naming | P09 | P01.2 | Мотивированный rename/retain, compatibility mode и migration |
| CH-203 | accepted_by identity | P08 | P09 | Фактический ID и public name соответствуют Actor |
| CH-204 | Forum Message/Post | P08 | P01.2/P09 | Один public forum язык, явное соответствие core |
| CH-205 | Typed config keys | P03 | P01.2 | Unknown core keys fail-fast; extensions остаются extensible |
| CH-206 | Immutable runtime Panel | P03 | P01.2/P02.3 → `findings/P02/regression-baseline.md` | Freeze/lifecycle/cacheability, нет late mutation |
| CH-207 | Schema builder responsibility | P09 | P08 | Definitions понятны, dependency order/parity сохранены |
| CH-208 | JSON/JSONB | P08 | P10/P11.4 | Реальные types, query requirements и docs совпадают |
| CH-301 | Doctor | P10 | P03 | Config early checks + schema/readiness diagnostics |
| CH-302 | Public API snapshots | P02.4 | P07/P12 · `findings/P02/public-contract-baseline.md` | Реальный generator/baseline/CI; behavioral gates отдельно |
| CH-303 | PostgreSQL concurrency | P02.2/P02.3 | P04–P06 · `findings/P02/harness-receipt.md` | Расширен уже существующий job; реальная конкуренция |
| CH-304 | Architecture tests | P09 | P02.5/P08 · `findings/P02/gate-sensitivity.md` | Core/companion/internal boundaries fail on violation |
| CH-305 | Query/index matrix | P10 | P05/P08 | Каждый критичный query/index связан с измерением |
| CH-306 | Metrics/tracing | P10 | P04/P06 | Observability объясняет failures без PII/high cardinality |
| CH-307 | Исторические комментарии → ADR | P09 | P11.4 | Код описывает invariants; ADR links проверяются |
| CH-308 | Repo metadata | P11.4 | P12 | LICENSE/SECURITY/templates/ignore/links/archives проверены |

CH-202 не требует безусловных aliases: это зависит от реального compatibility mode D02. CH-303 не требует заново добавлять PostgreSQL job: C01 исправляет предпосылку. CH-006 не предписывает вводить shared-table tenancy как новую feature.

## Существенные рекомендации из текста аудита вне CH-таблиц

| ID программы | Тема исходного текста | Владелец | Evidence/результат |
|---|---|---|---|
| A01 | Feature-first layout, provider registrars, commands/actions/repositories | P09 | Пилот, границы ответственности, неизменность поведения |
| A02 | Core/companion dependency direction | P09 | Реальные Composer artifacts и architecture tests |
| A03 | Public baseline всех поверхностей, implementer BC, config defaults | P07 | PHP/wire/config/schema/commands inventory и classification |
| A04 | Узкая классификация unique violations | P04 | Чужой unique/FK error не скрыт replay path |
| A05 | Shared/global outbox vs panel connections | P06 | Atomicity и recipient scope доказаны |
| A06 | Channel/member/reaction/ranking/last-message projections и repair | P10 | Owner/source/rebuild matrix, drift tests и safe repair |
| A07 | Unified event creation для send/edit/delete/member/read/reaction | P06 | Единая semantics, без обязательного нового framework |
| A08 | Gate и panel policy divergence; reasoned authorization | P03 | Одинаковое решение HTTP/PHP/consumer и safe reason mapping |
| A09 | Route conventions и ephemeral typing semantics | P07 | Согласованные методы/idempotency; rename только с причиной |
| A10 | Optimistic edits и concurrent mark-read | P05 | Выбранная precondition/LWW; отсутствие backward cursor |
| A11 | Forum table map/multi-panel, sidecar ownership, slug scope | P08 | Поддержка доказана либо ограничение fail-fast documented |
| A12 | Forum constraints/checks/taxonomy cycles/feed indexes | P08 | Invalid state невозможен/отвергнут, реальные query plans |
| A13 | Floating scores, precise cursors и mutable ranking | P08 | Exact DB ordering values; tie-breaker; live/snapshot semantics |
| A14 | Boolean/timestamp/metadata/state naming | P09 | Избирательный naming verdict с data/wire migration cost |
| A15 | Batch extension/viewer projection и N+1 | P10 | Query budgets по page size/extension kinds, Resource без I/O |
| A16 | SSRF webhooks/link cards, DNS/redirects | P06 | Targeted negative egress tests и explicit trusted endpoint policy |
| A17 | MIME/bombs/path/overwrite/ownership, voice resource limits | P08 | Adversarial upload/media/storage tests |
| A18 | HMAC secrets/timestamps/replay и private metadata | P06 | Signing protocol, rotation/redaction, audience tests |
| A19 | Mass assignment, morph/source allowlist, XSS, content limits | P08 | Domain and renderer negative/property tests; bounded input |
| A20 | Panel selector, cursor tampering, distributed rate limits, TOCTOU | P03 | Scope/auth proof; P05/P07 усиливают write/wire paths |
| A21 | SQL identifier validation, generated names, schema qualification | P03 | Dialect limits/collisions/config errors предсказуемы |
| A22 | Fresh/upgrade/rollback, all ID strategies, feature combinations | P09 | Supported/risk-based matrix, data parity и recovery |
| A23 | Mutation testing и architecture invariants | P02.5 | `findings/P02/gate-sensitivity.md`; тесты чувствительны к дефекту, proof не заменён coverage |
| A24 | Audit trail moderation/role/removal/endpoints/repair | P10 | Кто/что/когда/correlation без утечки body/secrets |
| A25 | Safety net до rename, runtime validation hypotheses | P02.3 | `findings/P02/regression-baseline.md`; reproducers до fixes, valid storage modes проверены до redesign |

## Дополнительные находки этой сессии

| Находка | Владелец | Связанные инварианты | Что обязательно проверить |
|---|---|---|---|
| N01 | P04 | F05/F06 | PostgreSQL aborted transaction/savepoint, write readback |
| N02 | P06 | F05/F08 | Crash до/во время fan-out, после queue dispatch |
| N03 | P04 | F06/F11 | Rollback cache claim, collision scope, viewer replay parity |
| N04 | P05 | F07 | Старый/чужой/неизвестный target, ложный readBy |
| N05 | P02.1 | F14 | `findings/P02/support-matrix.md`: PHP floor, test tooling и фактический Laravel job version |
| N06 | P00 | F01/F14 | Целевые docs против current artifacts; recheck P09/P11 |
| N07 | P06 | F01/F05/F12 | Trusted global endpoint либо panel-scoped routing |
| N08 | P07 | F08/F09 | Поздний thin event не стирает HTTP state; replay/reconnect |
| N09 | P08 | F11/F14 | JSON grammar/schema/docs parity |
| N10 | P05 | F07/F08 | Late commit не спрятан обещанием stable tuple |
| N11 | P03 | F02/F11 | Nonempty core-only history без attachment table |

## Продуктовые гарантии и конечные доказательства

| Обязательство | Основные фазы | Финальное доказательство |
|---|---|---|
| F01/F02/F04 | P03 | Invalid config, auth/scope matrix, nested/runtime reuse |
| F03/F05/F06 | P04/P05 | PHP/HTTP parity, transaction/failure/concurrency suite |
| F07 | P05 | Ordering/read model traces и explicit limitations |
| F08 | P06/P07 | Relay crash recovery + клиентская convergence |
| F09/F10 | P01.2/P01.5/P07 | Glossary, schemas, caller/implementer fixtures |
| F11 | P08/P09 | Companion contract suite и standalone installs |
| F12 | P03/P06/P08 | Negative security paths; audience/revocation/retention |
| F13 | P10 | Query plans, baseline, diagnostics, repair exercise |
| F14 | P02.1/P02.4–P02.6/P09/P11.1–P11.4/P12 | Artifact install, BC snapshot/fixtures, executable docs and release evidence |
| UX01 | P09/P11.2 | Чистая минимальная установка и runnable comments guide |
| UX02 | P04–P07/P11.3 | Retry + два устройства + disconnect/reconnect |
| UX03 | P03/P08/P11.2/P11.3 | Пересекающиеся IDs в разных contexts, jobs и клиенте |
| UX04 | P08/P11.3 | Полный forum flow включая конкуренцию и moderation |
| UX05 | P03/P09/P11.2 | Reference consumer overrides без internal API |
| UX06 | P06/P10/P11.4 | Crash/recovery и диагностируемая transport failure |
| UX07 | P09/P11.4/P12 | Migration + mixed versions + restoration rehearsal |

## Как поддерживать таблицу

При детализации добавить ссылку на phase/item и будущий evidence carrier, не менять текущий статус на Done. При исполнении — commit, scenario, environment, результат и residual risk. Если finding опровергнут, оставить строку и evidence опровержения. Новая находка получает новый ID и владельца; её нельзя потерять в prose заметке.
