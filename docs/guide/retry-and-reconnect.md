---
title: Retry and reconnect
description: Client retry, two-device isolation, reconnect and revocation as proven on packed npm tarballs.
release_truth: mixed
---

# Retry and reconnect

Cookbook for UX02. Packed proof is `tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json` (P11.3). Workspace `file:` / `npm link` installs are not this proof.

Observed on `@chatom/client` (ESM + advertised CJS) with two `ChatomChat` instances:

| Outcome | Meaning |
| --- | --- |
| Optimistic send | Local message appears before HTTP 201 |
| Failed send then retry | `retryOptimistic` recovers the same client message |
| Reconnect | A missed message appears after transport recovery |
| Revoke | Membership revocation **clears** that channel in the store |
| Gap | Position jump → `store.recovery(channel) === "gap"` |
| Two devices | Two stores, not two browsers |

Cross-panel isolation (UX03) uses `panel: site_a` / `site_b` with the same channel id. Forum vote/hide (UX04) used `ForumClient` against a mock HTTP surface; server concurrency remains `tests/Feature/Forum`.

Unknown schema or recovery failure is the `gap` / `clear` snapshot, not a silent merge. Server recovery checkpoint spelling is P06 (`chatom-recovery.v1.{panel}.{channel}.{unix}`), distinct from history seek and `last_read_position`.
