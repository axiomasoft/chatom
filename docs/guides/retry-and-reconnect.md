---
title: Retry and reconnect
description: How the TypeScript client sends optimistically, retries a failed send, catches up after a reconnect and handles revocation and gaps.
---

# Retry and reconnect

<!-- source: packages/core/js/core/chat.ts, packages/core/js/core/optimistic.ts, packages/core/js/core/store.ts, packages/core/js/core/realtime.ts, packages/core/src/Messages/Internal/Services/RecoveryService.php -->

The `ChatomChat` client from `@axiomasoft/chatom` keeps a local store per signed-in actor and reconciles it
with the server. You get the behaviour below without extra code.

| Situation | What the client does |
| --- | --- |
| Send | The message appears at once with a generated `client_message_id`, before the server answers `201`. |
| Send fails | The message stays in the store as failed. `channel.retry(localId)` sends it again with the same `client_message_id`, so the server stores it once. |
| Connection drops and returns | The client asks the recovery endpoint for a snapshot and fills in what it missed. |
| Membership revoked | The recovery answer is `clear` and the channel disappears from the store. |
| A position is skipped | `store.recovery(channelId)` becomes `"gap"` and the client recovers the channel. |
| Two devices | Each device has its own `ChatomChat` and store; both receive the same events. |

## Events

Realtime events are CloudEvents envelopes. The client dispatches on the envelope `type` and reads the resource
from `data`. It drops duplicates by `(source, id)`, ignores revisions it already has, and records unknown event
types for diagnostics without failing. See [Events wire contract](/reference/events-wire).

## The recovery endpoint

`GET /channels/{channel}/recovery` returns a bounded snapshot of the channel for the acting actor:

- `disposition: replace` replaces the local state of the channel;
- `disposition: clear` removes it (revoked, deleted, or in another space).

The response carries a checkpoint, `chatom-recovery.v1.{space}.{channel}.{unix}`, valid for 900 seconds. An
expired or mismatched checkpoint still gets a fresh snapshot, with a `checkpoint_verdict` that says so; the
server does not replay events. The checkpoint is not a history cursor. See [REST wire contract](/reference/rest-wire).
