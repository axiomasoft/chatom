# Roadmap исполнения — 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION

**Обновлён:** 2026-09-23 · **Соответствует plan.md:** migration version 0.3.0

Точный выбор Composer 2.5 Standard / Grok 4.6 / Grok 4.7 / Sol, объединение
пунктов по сессиям и независимые аудиты находятся в [сессионном маршруте](session-routing.md).
Таблица ниже сохраняет item-level dependencies и исходные классы риска; для
запуска использовать сессионный маршрут и текущий generated state.

## Правило группировки

- P00–P12 are detailed; the independent whole-plan design audit and its bounded remediation are
  complete with a GREEN changed-risk recheck. P00.1–P00.3 are already terminal; the next open
  item is P00.4 as of 2026-09-23. Tag, publish and deploy remain separate acts.
- Execution grouping comes from `plan.md` Routing. Recommended batches admit a ready subset after
  dependency checks; `solo` preserves its external/public compatibility boundary.
- Item lifecycle and validation remain separate inside a batch; groups never cross phase close,
  audit or owner/irreversible boundaries.

## Карта исполнения

| Item | Batch | Запуск | Model class/Effort | Гейт владельца | Примечание |
|:--|:--|:--|:--|:--|:--|
| P00.1 | B00-REPO | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Repository/support baseline; closed. |
| P00.2 | B00-REPO | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Consumes P00.1 outputs and shared repository context. |
| P00.3 | solo | plan-run | frontier/high | lifecycle: whole design + audit GREEN | External read-only release/consumer evidence and compatibility mode. |
| P00.4 | B00-SYNTHESIS | plan-run series | frontier/high | lifecycle: whole design + audit GREEN | Full CH/A/N/C classification. |
| P00.5 | B00-SYNTHESIS | ↑ | frontier/high | lifecycle: whole design + audit GREEN | Final P00 reconciliation and downstream inputs. |
| P01.1 | B01-CANON | plan-run series | frontier/high | lifecycle: whole design + audit GREEN | Bounded Perplexity discovery, direct primary-source verification and question ledger. |
| P01.2 | B01-CANON | ↑ | frontier/high | lifecycle: whole design + audit GREEN | Product language, identity and core/companion boundaries. |
| P01.3 | B01-CANON | ↑ | frontier/high | lifecycle: whole design + audit GREEN | Operation outcomes, idempotency and replay semantics. |
| P01.4 | B01-CONVERGENCE | plan-run series | frontier/high | lifecycle: whole design + audit GREEN | Ordering/read/recovery, delivery tiers and visibility timing. |
| P01.5 | B01-CONVERGENCE | ↑ | frontier/high | lifecycle: whole design + audit GREEN | PHP/HTTP/event/TS matrix and UX01–UX07 traces. |
| P01.6 | B01-CONVERGENCE | ↑ | frontier/high | lifecycle: whole design + audit GREEN | Contradiction scan and finite P02–P08 contract. |
| P02.1 | B02-EVIDENCE | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Artifact-only installs in clean Laravel consumers; evidenced support rows. |
| P02.2 | B02-EVIDENCE | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Safe destructive-test guard, independent PostgreSQL sessions, barriers and crash controls. |
| P02.3 | B02-EVIDENCE | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Commit-bound N01–N04 and CH-001–CH-008 reproducers with finite known-red policy. |
| P02.4 | B02-GATES | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Deterministic PHP/TS surface snapshots and shared contract fixtures. |
| P02.5 | B02-GATES | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Gate sensitivity, isolated targeted mutation tooling and risk-based CI cadence. |
| P02.6 | B02-GATES | ↑ | implementation/high | lifecycle: whole design + audit GREEN | P02 contradiction scan and finite downstream evidence contract. |
| P03.1 | B03-RUNTIME | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Compile and validate immutable definitions. |
| P03.2 | B03-RUNTIME | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Explicit operation context and protected pipeline. |
| P03.3 | B03-ISOLATION | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Connection-aware storage and transaction isolation. |
| P03.4 | B03-ISOLATION | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Authorization and scope across HTTP/PHP/cache/jobs/events. |
| P03.5 | B03-CLOSE | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Absence-safe capabilities and diagnostics. |
| P03.6 | B03-CLOSE | ↑ | implementation/high | lifecycle: whole design + audit GREEN | P03 contradiction scan and downstream contract. |
| P04.1 | solo | plan-run | frontier/high | lifecycle: whole design + audit GREEN | Command coverage, receipt contract, primary-source register and D19. |
| P04.2 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | Connection-bound receipt store, savepoint conflict path and migration proof. |
| P04.3 | B04-COMMANDS | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Atomic message outcome, children and event intents. |
| P04.4 | B04-COMMANDS | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Durable extension actions, actor projection and N03 proof. |
| P04.5 | B04-LIFECYCLE | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Replay authorization, deletion/retention and fingerprint evolution. |
| P04.6 | B04-LIFECYCLE | ↑ | implementation/high | lifecycle: whole design + audit GREEN | P04 contradiction scan and downstream contract. |
| P05.1 | solo | plan-run | frontier/high | lifecycle: whole design + audit GREEN | Transition tables, primary-source verification and D20 ordering/linearization decision. |
| P05.2 | B05-CORE | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Membership/role/frozen transitions, lock order and exact member projection. |
| P05.3 | B05-CORE | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Commit-compatible message position, activity separation and optimistic revisions. |
| P05.4 | B05-VIEWER | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Reaction/pin state transitions and convergent aggregates. |
| P05.5 | B05-VIEWER | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Monotonic private read watermark, unread/readBy visibility and late-commit proof. |
| P05.6 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | P05 contradiction scan, projection ownership and downstream contract. |
| P06.1 | solo | plan-run | frontier/high | lifecycle: whole design + audit GREEN | Delivery/recovery guarantee matrix, primary-source verification and D21. |
| P06.2 | B06-RELAY | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Same-connection event intents and atomic destination fan-out. |
| P06.3 | B06-RELAY | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Fenced delivery leases, retries, DLQ and crash recovery. |
| P06.4 | B06-BOUNDARIES | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Endpoint audience/revocation, signing/rotation and SSRF-safe egress. |
| P06.5 | B06-BOUNDARIES | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Scoped authoritative snapshot recovery for best-effort realtime. |
| P06.6 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | P06 contradiction scan and downstream delivery/recovery contract. |
| P07.1 | solo | plan-run | frontier/high | lifecycle: whole design + audit GREEN | Contract ownership/toolchain evidence, D22 and compatibility/evolution policy. |
| P07.2 | B07-SERVER | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Transport-neutral PHP operations, outcomes, errors and caller/implementer compatibility. |
| P07.3 | B07-SERVER | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Executable HTTP schemas, errors, cursors, limits and optimistic preconditions. |
| P07.4 | B07-WIRE | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Versioned event envelopes, audience boundaries and shared/viewer payload separation. |
| P07.5 | B07-WIRE | ↑ | implementation/high | lifecycle: whole design + audit GREEN | TypeScript runtime boundary, N08 repair and authoritative reconnect convergence. |
| P07.6 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | P07 contradiction scan and downstream public-contract index. |
| P08.1 | solo | plan-run | frontier/high | lifecycle: whole design + audit GREEN | D23 companion/data/content lifecycle ownership and threat contract. |
| P08.2 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | Forum/poll forward migrations, constraints and real transition races. |
| P08.3 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | Structured-content, attachment and voice-media security lifecycle. |
| P08.4 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | P08 contradiction scan and finite P09–P12 contract. |
| P09.1 | solo | plan-run | frontier/high | lifecycle: whole design + audit GREEN | D24 package/public/evolution decision and selective naming verdicts. |
| P09.2 | B09-EVOLUTION | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Independently installable metapackage/core/companion artifacts and absence proof. |
| P09.3 | B09-EVOLUTION | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Selective names, populated forward migrations and mixed-version compatibility. |
| P09.4 | B09-EVOLUTION | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Behaviour-preserving Reactions pilot and mutation-sensitive architecture gates. |
| P09.5 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | P09 contradiction scan and finite P10–P12 contract. |
| P10.1 | solo | plan-run | frontier/high | lifecycle: whole design + audit GREEN | D25 operational contract and archived-gate disposition. |
| P10.2 | B10-OPERABILITY | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Reproducible query plans, contention/load baseline and budgets. |
| P10.3 | B10-OPERABILITY | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Bounded telemetry/audit and read-only doctor. |
| P10.4 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | Safe repair/redrive/recovery and P10 reconciliation. |
| P11.1 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | Executable current-claim manifest and bounded docs/snippet/reference gate. |
| P11.2 | B11-CONSUMERS | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Packed Composer Laravel consumers for comments, isolation and public overrides. |
| P11.3 | B11-CONSUMERS | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Packed npm chat/forum consumers and reconnect convergence proof. |
| P11.4 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | Tested guidance/governance plus inline P11 reconciliation. |
| P12.1 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | Freeze candidate artifacts, evidence identities and finite rerun map. |
| P12.2 | B12-QUALIFY | plan-exec series | implementation/high | lifecycle: whole design + audit GREEN | Qualify exact packed artifacts, public contracts and upgrade/recovery paths. |
| P12.3 | B12-QUALIFY | ↑ | implementation/high | lifecycle: whole design + audit GREEN | Run candidate-sensitive security, failure, recovery and operational gates. |
| P12.4 | solo | plan-exec | implementation/high | lifecycle: whole design + audit GREEN | Reconcile digests, residual risks, release notes and deterministic readiness verdict. |
| whole plan | — | plan-audit design | frontier/high | satisfied | Independent audit completed; DA-01–DA-06 repaired and rechecked GREEN. |

## Готовые launch-block'и групп

The next execution action, subject to current generated state, is:

```text
task:plan-run 2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION P00.4 P00.5
```

Группа содержит два последовательных lifecycle action: P00.5 стартует после
закрытия P00.4. Оба пункта остаются evidence-only.

## Гейты владельца (сводно)

No P00–P11 item requires an additional owner gate. The conservative compatibility default handles
unknown external adoption; a genuinely unresolved product choice becomes one decision request with
a recommended default. Publication, external mutation and implementation remain out of scope.
