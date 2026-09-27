<!-- plan-projection
projection: status-view
projection_version: v1
source_scope: plan core + phases + journal
through: 2026-09-27
inputs_sha256: 5f12ca7e3ae9fdb9bd1a0746e0729aa6ffc0820fc1ced9fa841e711d85a2026a
generated_by: task plan-views status
-->

# Статус плана

> Не править руками: это генерируемый вид.

## 0. Meta

| Поле | Значение |
|:--|:--|
| Version | — |
| Status | ⬜ Not started |
| Last Updated | 2026-09-27 |

## 4. Phase Index & Status Board

| Phase | Title | Items 🟢/всего | Status |
|:--|:--|:--|:--|
| P08 | Плагинная модель, lifecycle расширений, testkit | 0/9 | ⬜ Not started |
| P09 | Security hardening | 0/5 | ⬜ Not started |
| P10 | Wire-контракты и TS-клиенты | 0/6 | ⬜ Not started |
| P11 | Performance envelope | 0/5 | ⬜ Not started |
| P12 | Quality convergence («идеальная кодовая база») | 0/5 | ⬜ Not started |
| P13 | Документация и DX | 0/5 | ⬜ Not started |
| P14 | Релизная квалификация 1.0.0-rc.1 | 0/5 | ⬜ Not started |

## Phase P08

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P08.1 | Plugin/Manifest/Registrar SPI + компилятор графа + кэш + disable | ⬜ Not started | — |
| P08.2 | Nodes: NodeDefinition, codecs/upgraders, UnknownNode, eager upgrade команда | ⬜ Not started | — |
| P08.3 | Перевод attachments + voice-message (включая финальные SPI вместо временных точек PLAN2.P02) | ⬜ Not started | — |
| P08.4 | Перевод poll, forum | ⬜ Not started | — |
| P08.5 | Перевод webhooks, broadcasting, presence, search; удаление LegacyRegistration | ⬜ Not started | — |
| P08.6 | Frontend registry в `@axiomasoft/chatom` + плагинные фабрики в JS-пакетах | ⬜ Not started | — |
| P08.7 | Testkit (PHP+JS) | ⬜ Not started | — |
| P08.8 | `examples/acme-badge` + CI-доказательство + docs «Writing a plugin» | ⬜ Not started | — |
| P08.9 | Agent SPI (боты-участники) + пример бота из отдельной таблицы | ⬜ Not started | — |

## Phase P09

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P09.1 | Egress profiles, metadata deny-list, privileged ability + audit | ⬜ Not started | — |
| P09.2 | Secret store + no-leak сканеры + ротация | ⬜ Not started | — |
| P09.3 | Voice-message probe + attachments lifecycle hardening | ⬜ Not started | — |
| P09.4 | Негативная матрица авторизации (генерируемая) | ⬜ Not started | — |
| P09.5 | Fuzz/property тесты + CI security гейты + SECURITY.md | ⬜ Not started | — |

## Phase P10

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P10.1 | Envelope v1 + event schemas по пакетам + эмиссия | ⬜ Not started | — |
| P10.2 | Standard Webhooks подпись/заголовки + verifier + ротация | ⬜ Not started | — |
| P10.3 | problem+json ошибки + OpenAPI по пакетам + conformance всех маршрутов | ⬜ Not started | — |
| P10.4 | Генерация TS-типов, удаление ручных wire-типов, AsyncAPI | ⬜ Not started | — |
| P10.5 | Клиенты: recovery/unknown-event контракт, lint/publint/attw/size, поверхности | ⬜ Not started | — |
| P10.6 | Wire versioning policy + docs + reconciliation | ⬜ Not started | — |

## Phase P11

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P11.1 | Окружение, датасеты, формат результатов | ⬜ Not started | — |
| P11.2 | Профили + сбор метрик; baseline прогон | ⬜ Not started | — |
| P11.3 | Query-plan регресс-тесты | ⬜ Not started | — |
| P11.4 | Проверка гипотез hotspots + доказанные исправления | ⬜ Not started | — |
| P11.5 | CI-гейт + публикация envelope | ⬜ Not started | — |

## Phase P12

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P12.1 | PHPStan max+strict по пакетам (серия по размеру: search, presence, broadcasting, voice-message, poll, attachments, webhooks, testkit, forum, core) | ⬜ Not started | — |
| P12.2 | Type coverage + Rector-наборы | ⬜ Not started | — |
| P12.3 | Mutation per package + пороги + CI | ⬜ Not started | — |
| P12.4 | Гигиена комментариев/стиля + dead code | ⬜ Not started | — |
| P12.5 | JS lint/knip/coverage + Roave BC подготовка + reconciliation | ⬜ Not started | — |

## Phase P13

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P13.1 | IA + генераторы reference + CI актуальности | ⬜ Not started | — |
| P13.2 | Tutorials/how-to/concepts под новую архитектуру | ⬜ Not started | — |
| P13.3 | Plugin author guide + testkit docs + acme-badge walkthrough | ⬜ Not started | — |
| P13.4 | Per-package README/docs, CHANGELOG-процесс, CONTRIBUTING, policies | ⬜ Not started | — |
| P13.5 | DX: ошибки компиляции, `chatom:about`, Boost skill | ⬜ Not started | — |

## Phase P14

| ID | Title | Status | Updated |
|:--|:--|:--|:--|
| P14.1 | Candidate freeze + manifest + инвалидация | ⬜ Not started | — |
| P14.2 | Package combination matrix (PHP/Laravel/DB/JS) | ⬜ Not started | — |
| P14.3 | BC baseline + release tooling dry-run | ⬜ Not started | — |
| P14.4 | Release notes + readiness verdict | ⬜ Not started | — |
| P14.5 | [OWNER-GATE] Публикация (manual, вне обычного исполнения) | ⬜ Not started | — |

## 6. Update Log

| Дата | Кто (role/model) | Что |
|:--|:--|:--|
| 2026-09-27 | claude-opus-5-5/high | plan-design · no-op · top layer authored: P08-P14 skeletons transferred from PLAN2 without renumbering (PLAN2.D33, rolling design) |

## Owner Gates

- —
