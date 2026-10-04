# pplx-05 — perplexity search, 2026-09-26

**Query:** PostgreSQL per-channel gapless message sequence number: contention of UPDATE counter row under high concurrency, alternatives (sequences, advisory locks, block allocation, bigint), best practices for chat message ordering

**Answer (verbatim):**

If you truly require gapless, committed, per-channel numbering, one counter row per channel is the straightforward correct design—but it necessarily serializes message creation within each hot channel. Sequences, advisory locks, and larger integers do not remove that trade-off; they either permit gaps or move the serialization point. For most chats, use a bigint message ID plus a per-channel ordering key, and don’t require gaplessness.

## What the counter row guarantees

A transaction can atomically increment a channel’s counter and insert the message:
```
BEGIN; UPDATE channels SET last_message_no = last_message_no + 1 WHERE id = $1 RETURNING last_message_no; INSERT INTO messages (channel_id, message_no, body) VALUES ($1, $returned_no, $2); COMMIT;
```
The update locks that channel’s row until the transaction ends. Concurrent sends to the same channel queue behind that lock; sends to different channels can proceed independently. Because the counter change rolls back with the message insert, a rolled-back transaction does not consume a number. Keep this transaction very short—do not do application work, network calls, or fan-out while holding the lock. PostgreSQL documents that row locks block competing writers until the transaction ends.
This establishes a serial order for successful commits on that channel, but it is a throughput ceiling for that channel. If that serialization point is already the bottleneck, changing the lock mechanism won’t make strict gaplessness scalable.

## Alternatives and their trade-offs

PostgreSQL sequences are multi-session safe, but nextval values are not reclaimed on rollback, so they cannot provide gapless numbering. Advisory locks are application-enforced, and transaction-level variants release automatically at transaction end; using them instead of the counter-row lock still leaves one-at-a-time progress if every send to a channel must be serialized.
Block allocation reduces how often a shared allocator is updated, but it does not produce a strictly gapless committed sequence: a process can reserve a range and fail before using all of it. It also complicates per-channel ordering if writers use blocks concurrently. Treat blocks as an allocation optimization for IDs, not as a solution to gapless chat positions.

## Ordering for chat messages

First decide what “order” means: database-assigned order, client send order, or the order users see after delivery. These can differ when clients retry, networks delay requests, or messages are processed asynchronously.
For ordinary chat, a robust default is:
- Give each message a bigint identity or other unique ID.
- Store channel_id and a server-side created_at; index (channel_id, created_at, id) and order by all three fields as applicable—typically ORDER BY created_at, id within the channel.
- Use a client-generated idempotency key with a unique constraint so retries do not create duplicate messages.
- Treat delivery as at-least-once or asynchronous; clients should deduplicate by message ID and reconcile using a cursor or timestamp-plus-ID.
- If the UI needs a stable position for pagination or read markers, consider a per-channel monotonic position, but accept gaps if using a sequence or a distributed allocator.
Timestamps alone can tie and may not represent commit order, so add a unique tie-breaker. A sequence ID is also not a commit-order guarantee: transactions can obtain values and commit in a different order. If consumers require strict per-channel order, define how they handle delayed or out-of-order commits rather than assuming sequence allocation alone guarantees it.

## Practical recommendation

Start with a bigint message ID and deterministic per-channel ordering; measure before adding a per-channel counter. If gaplessness is genuinely required—for example, the number is an externally meaningful channel position—use the transactional counter update and insert in one short transaction, enforce UNIQUE (channel_id, message_no), and monitor lock waits and transaction duration. If a single popular channel outgrows that serialized write path, the honest options are to relax gaplessness/order semantics or route that channel through a single writer; there is no counter trick that preserves strict gapless numbering while letting same-channel allocations proceed independently.

Sources:
1. postgresql.org/docs/current/explicit-locking.html
