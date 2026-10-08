---
title: Performance
description: How to read the measured performance reference, which scale contract it relates to, and how to check that your own queries use the shipped indexes.
---

# Performance

<!-- source: docs/reference/performance.md, docs/reference/scale-contract.md, docs/reference/data-model.md, packages/core/config/chatom.php -->

chatom publishes three performance documents. They answer different questions, and none of them is a promise about your hardware.

| Document | Question it answers |
| --- | --- |
| [Scale contract](/reference/scale-contract) | What does the design guarantee structurally, whatever the traffic? |
| [Measured performance](/reference/performance) | What did chatom do on one labelled host with a deterministic dataset? |
| [Data model](/reference/data-model) | Which index serves which query? |

## Read the measurements correctly

The measured reference is **evidence, not a guarantee**. When you read it:

1. Check the **host and limits** first. Numbers from a 4-CPU database container say little about a managed database, and the reverse.
2. Read the **observation** column. A profile that was unstable across its repetitions, or that had errors or dropped work, has no published numbers or is a ceiling observation, not a capacity budget.
3. Compare **profiles with your traffic shape**. Spreading sends over many channels and sending to one hot channel are different workloads.
4. Read **Known ceilings**. Sends to one channel serialize on purpose, to keep committed positions gapless. Reactions and votes keep channel and message locks. Exact unread counts scan the positions above the member's watermark, so their cost grows with the unread backlog.

To get numbers for your own host, follow *Reproduce on your host* in the measured reference. Each host keeps its own accepted baselines.

## What the design guarantees

The scale contract lists structural invariants you can rely on when you plan capacity:

- history and lists are paged with cursors, never offsets, so deep pages cost the same as the first;
- read state is one watermark per member, not a row per message and member;
- a repeated send with the same client key returns the stored message;
- deleting a message keeps its row skeleton, so surrounding pagination is stable;
- presence and typing state live in a TTL store, not in database tables;
- raising a deployment level adds tables and indexes, and never changes the primary key of a core table.

## Settings that matter

| Setting | Default | Effect |
| --- | --- | --- |
| `chatom.pagination.default_limit` | `50` | Page size when the request does not name one. |
| `chatom.pagination.max_limit` | `100` | Largest accepted page size. |
| `chatom.messages.max_content_bytes` | `65536` | Largest serialized message document. |
| `chatom.messages.max_nodes` | `5000` | Most nodes in one document. |
| `chatom-broadcasting.max_payload_bytes` | `8192` | Budget for one realtime envelope. |

Keep page sizes small for UI lists; a small page is cheaper and the client follows the cursor for more.

## Check your queries against the indexes

The data model page has a **Query to index** table. It maps each hot query — channel history by position, send idempotency, a user's channels, a channel roster, reactions of a message, outbox rows that are due and so on — to the index that serves it. Every row is checked against the generated schema, so the names exist.

When you add your own query on chatom tables, for example a report over messages of a space:

1. Look for an index that already serves it in the table above.
2. Run `EXPLAIN` on the real database, with realistic row counts. SQLite cannot show the plans of the supported servers (PostgreSQL 17 and MySQL 8.4).
3. If you need a new index, add it in your own follow-up migration on the space's table. Adding an index is an allowed, non-breaking change; changing a key is not.

`php artisan chatom:doctor` reports missing or drifted indexes of the compiled schema, and `chatom:schema:doctor` compares the live schema with the expected one.

## Related

- [Octane](/advanced/octane)
- [Run workers](/how-to/run-workers)
- [Monitoring](/operations/monitoring)
