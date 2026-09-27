---
id: D36
date: 2026-09-27
status: accepted
item: P00.4
items: [P00.4, P00.5, P03.1, P04.1]
supersedes: []
superseded_by: null
---
# D36 — closed core module set (accepted)

**Actor:** author-choice по мандату владельца «остальные кодовые решения выбирай самые правильные» (`brief/01-owner-decisions.md`).
**Evidence:** RAG:— `findings/P00/surface-catalog.json` (537 types and their current first
segments), D21, D22, D31, `research/P03-design.md` §3.2,
`artifacts/P03-design/module-map-p03.csv`.

## Решение

Закрытый набор первых namespace-сегментов core совпадает с нормативной
картой P03 (31 сегмент):

`Actors`, `Agents`, `Audit`, `Authorization`, `Capabilities`, `Channels`, `Configuration`,
`Diagnostics`, `Documents`, `Errors`, `Events`, `Facades`, `Http`, `Internal`, `Members`,
`Mentions`, `Messages`, `Notifications`, `Operations`, `Outbox`, `Pins`, `Plugins`,
`Reactions`, `ReadState`, `Realtime`, `Repair`, `Schema`, `Spaces`, `Storage`, `Support`,
`Telemetry`.

`Facades` и `Internal` — infrastructure-сегменты; остальные сегменты задают
владеющую доменную границу. Корневые `ChatomServiceProvider`, `Chatom` и
`ChatManager` остаются вне модулей. Атрибуты `Api`/`Spi` живут внутри
владеющего модуля. Публичные `Contracts`, `Data`, `Enums`, `Events`, `Exceptions`
также живут внутри владеющего модуля по D21. Типы не остаются в прежних
слоевых корнях `Models`, `Services`, `Repositories`, `Policies`, `Pipeline`,
`Content` или `Panels`.

## Почему

Каталог показал типы в `Audit`, `Repair`, `Telemetry`, `Capabilities`,
`Configuration` и других границах, которые краткий список из target-architecture
не закрывал. P03 уже определил однозначное место для каждого типа; D36
принимает этот полный набор, чтобы P00.5 и P04 не принимали новых решений.

## Consequences

P00.5 фиксирует список в `root/architecture.md`; P03.1 строит полную карту namespace moves;
P04.1 генерирует allowlist/scanner из того же закрытого набора.
