---
type: analysis
tags: [chatom, audit, ecosystem, planning-input]
created: 2026-10-30
status: planning-input
source_file: ../../../../edufy/audits/2026-10-30-ecosystem/source/edufy-next-eco.md
source_lines: "423–440, 958–1156, 1296–1383, 1895–2011, 2893–2904, 4946–5008, 5815–5851, 7006–7027"
---

# Chatom: AI transcript и durable delivery

Вход для будущего плана Opus. Выводы диалога сведены без повторов; это не план исполнения и не подтверждение реализации. Общие поправки и зависимости: [Edufy-Ecosystem-Audit-Map-2026-10-30](../../../../edufy/audits/2026-10-30-ecosystem/00-ECOSYSTEM-MAP.md).

## Граница изменения

Chatom остаётся движком conversation/channel, actor/membership, сообщений, history/edit/read cursor, visibility и delivery primitives. Model client, pedagogical memory, context compiler и Actions runtime в core не добавляются.

Локальный README checkout `e9f7145a6f7f` описывает Laravel 13, ordered write pipeline, transaction/outbox и idempotency. Это не проверка конкретного pin Edufy. Существующие массовые изменения Chatom сохранены; этот аудит не требует перепроектирования готового ядра.

В Edufy `chatom.requirements.md` описывает fail-closed `ChatomMessengerDriver`, незарегистрированный provider и открытый delivery bridge. Прежде чем строить shell, подтвердить реально рабочую интеграцию через MessengerPort и актуальную compatibility matrix.

## Каноническая история

В Chatom — ровно одна пользовательская история: final user text, стабилизированный voice transcript, AI visible replies/interrupted portions, human messages, видимые системные события, threads/replies, file/artifact/citation/action refs, редакции и moderation/visibility.

В AgenTools — message refs, working state, summary, context manifests, invocation/outcome/usage и delivery intents; временный зашифрованный payload для доставки/диагностики не превращается во второй transcript archive. Loqum timeline хранит media-факты отдельно.

Не сохранять в сообщении system prompt/security policy, chain of thought, secrets/tokens, private tool args, сырой retrieval или opaque provider continuation.

## Typed AI extension

Исходная идея `chatom-ai` переосмысляется как extension/adapter AgenTools-Chatom с минимальным Chatom plugin для typed nodes, если он действительно нужен. Не заводить два комплекта AI integration.

Нужны: AI Actor provider, `ai_citation`/`artifact_ref`/`action_ref`, assistant/session/Turn refs, response version, delivery status final/interrupted/failed/cancelled, visibility/redaction и purge/invalidation hooks. Проверить возможности существующего rich document/plugin API; не бесконтрольный JSON в extra_data.

AI actor — identity представления сообщения, не способ обойти grants. Message metadata подчиняется той же видимости, что и текст; родитель не получает child transcript через техническую metadata-ссылку.

## Один durable bridge

```mermaid
flowchart LR
    C["Chatom commit: message + outbox"] --> R["Единственный выбранный relay"]
    R --> I["Host / AgenTools durable inbox"]
    I --> T["Turn / Run"]
    T --> D["Durable response delivery intent"]
    D --> C2["Chatom message + stable key"]
    C2 --> Receipt["Delivery receipt"]
```

Установить owner каждого inbox/outbox/receipt и один маршрут логической доставки. Два пакета могут иметь собственные outboxes для разных границ, но два relay не отправляют одно сообщение параллельно.

Input dedup: стабильный source event и конкретный assistant (`message_id + assistant_id` из ранней схемы). Reply key-кандидат: `ai:{assistant_id}:{turn_id}:final`; scope/редакцию/вариант ответа согласовать с реальным client key API. Тот же key с другим payload — конфликт, не тихая замена.

After-commit dispatch сам по себе не гарантирует durable trigger: scanner/relay должен восстанавливать работу после commit-before-dispatch. Если ответ готов, Chatom недоступен — повторить delivery, а не generation. Потерян receipt — destination dedup/lookup.

## Voice, edit и purge

Interim STT в историю не пишется. После barge-in базовый transcript отражает delivered/interrupted часть. Если UI показал больше, сохранить различие display/voice delivery и не считать display evidence слышимости. Несказанный текст не попадёт в summary как пройденный материал.

Edit/delete события инвалидируют summary/memory candidates/history indexes/context/provider caches через adapter dependency graph. Политика historical run/audit retention согласуется с host; не создавать скрытую копию удалённой переписки.

## Вход Opus

Подтвердить stable cursor/order при конкурентных отправках; tenant/space isolation; membership revoke между jobs в long-lived workers; client key/payload conflict; held/hidden до moderation; file links через Files/owner visibility; no message text logs; realtime outage без потери commit/read; conformance MessengerPort и точного package pin.

Ограничить работу адаптерами и недостающими generic extension seams. Schema/core API менять только по доказанному gap, не ради школьной логики.
