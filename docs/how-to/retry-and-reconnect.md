---
title: Retry and reconnect
description: Client retry, two-device isolation, reconnect and revocation as proven on packed npm tarballs.
release_truth: mixed
---

# Retry and reconnect

Client-side retry, reconnect and revocation, as observed against packed npm tarballs (`tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json`). Workspace `file:` and `npm link` installs are not that evidence.

Observed on `@axiomasoft/chatom` (ESM-only) with two `ChatomChat` instances:

| Outcome | Meaning |
| --- | --- |
| Optimistic send | Local message appears before HTTP 201 |
| Failed send then retry | `retryOptimistic` recovers the same client message |
| Reconnect | A missed message appears after transport recovery |
| Revoke | Membership revocation **clears** that channel in the store |
| Gap | Position jump → `store.recovery(channel) === "gap"` |
| Two devices | Two stores, not two browsers |

Cross-space isolation was observed with `space: site_a` and `space: site_b` using the same channel id. Forum vote and hide were observed with `ForumClient` against a mock HTTP surface; server-side concurrency is covered by `tests/Feature/Forum`.

## Envelope handling and recovery

Realtime consumers receive CloudEvents envelopes and dispatch on envelope `type`, with resource fields inside `data`. Actor identity is a typed reference; `chatomactor` uses `type:id`. The core client deduplicates known events by `(source, id)`, ignores duplicate revisions, and marks a channel gap when a received `chatomposition` skips a position. It records structurally valid unknown event types for diagnostics; malformed envelopes are reported and ignored. A known thin fact that cannot supply a complete projection requests recovery. See [Event wire contract](/reference/events-wire) and [Wire versioning](/reference/wire-versioning).

`GET /channels/{channel}/recovery` (under the configured prefix) returns a bounded authoritative snapshot. Apply `disposition: replace` as a replacement; apply `disposition: clear` by removing channel state after revocation, absence, or scope mismatch. An expired or mismatched checkpoint still receives a fresh snapshot with the corresponding `checkpoint_verdict`; it does not promise event replay.

The checkpoint spelling is `chatom-recovery.v1.{space}.{channel}.{unix}`. Its freshness window is 900 seconds. It is distinct from the opaque history cursor, history continuation position, and private `last_read_position`. See [REST wire contract](/reference/rest-wire).
