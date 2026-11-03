---
title: Operation facts at package seams
---

# ADR-0005: Operation facts at package seams

Status: accepted; the 2026-09-29 model-backed decision is superseded by the immutable seam contract below. Callable legacy host contracts remain available under the [SemVer policy](/reference/semver-policy); this is an additive migration, with no scheduled removal.

The exact-class blackboard publishes write-once, final readonly facts. Core supplies `PersistedMessage(MessageSnapshot)` after Persist and `CompletedMessage` after Project. Snapshots and nested values carry scalar IDs and immutable data, never a foreign model, builder, relation, container or lazy collection. An operation handle is server-issued authority for its live operation/transaction; a snapshot alone grants no authorization.

First-party Project/Record stages consume these values and write only their own tables. They call typed owner operations for foreign writes. Read ports provide bounded snapshots or authorized viewer views; `MessageViewContributor` hydrates owned fields from `MessageSnapshot` pages. No first-party path uses `SentMessage`, `MessageTransition`, `MessageMutation` or model hydration as a compatibility shortcut. Those retained model-valued contracts are host-only deprecated adapters.

Authorize → Lock → Reauthorize → Persist protects every write. The owner alone supplies its operation's unconditional Persist; contributions cannot replace another owner's Persist. Receipt replay skips contributed effects. Contexts are operation-local, and a fact cannot be overwritten. A readonly wrapper around a mutable model would not meet this contract.

Project writes same-DB derived state. Record captures integration events and durable delivery intents in the same originating space transaction. `IntegrationEvents::record` requires a registered owner Record stage and enforces its published schema, event identity and audience. `DeliveryWriter::stage` stores a separate delivery identity. AfterCommit process listeners are best effort; they cannot provide required delivery.

The external [badge example](https://github.com/axiomasoft/chatom/blob/main/examples/acme-badge/README.md) proves typed commands/facts, registered integration family, receipt replay/conflict, rollback, lost wake/ack recovery and projection repair without repeating delivery. The limits are at-least-once transport, receiver deduplication by a stable key and current authorization at dispatch; no cross-DB transaction or exactly-once remote effect is promised.
