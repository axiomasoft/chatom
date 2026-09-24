---
id: D19
date: 2026-09-23
status: accepted
item: P04.1
items: [P04.1, P04.2, P04.3, P04.4, P04.5]
supersedes: []
superseded_by: null
---
# D19 — Receipt schema and command coverage

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P04/command-coverage.md`; `findings/P04/receipt-contract.md`; `research/P04-source-register.md`. Affirms `decisions/D08.md` and `decisions/D09.md`. Compatibility mode `migration/deprecation` from `findings/P00/compatibility-mode.md`.

## Решение

Receipt-backed families (`message.send`, keyed edits and deletes, keyed channel and role updates, `extension.act`, keyed forum hide/restore) store one receipt row on the panel connection. The unique key is resolved panel, Actor namespace, Actor id, operation, canonical target, and caller key. The fingerprint is not in the key: version 1 is SHA-256 of canonical JSON (sorted object keys, stable array order, omitted distinct from null, no Unicode normalization). States are `in_flight` (uncommitted), `committed`, and `rolled_back`. The same key and fingerprint is one attempt; a different fingerprint or fingerprint version is `conflict` and writes nothing. The row stores the digest, outcome, resource identity, retention, and at most one delivery-intent id. It does not store the response body or an expiry. Natural families (direct channel, host channel, membership add/remove/mute, reaction, pin, read mark, forum vote) do not get a receipt row. `idempotency.ttl` 600 is not completion and not retention. No TTL is adopted.

## Почему

D08 left the schema and the expiry to this item, and D09 forbids an original-response column. A shared receipt for naturally idempotent rows was rejected because those rows already have a unique identity and a repeat is `unchanged`. Committing `in_flight` before the mutation was rejected because that is the N03 cache claim. A numeric TTL was rejected because F06 forbids borrowing one and this item measured none. `createOrFirst` was rejected as the protocol: the installed Laravel 13.32.0 method is a savepoint plus a write-PDO read, and it does not compare a fingerprint. SQLite’s default `ABORT` keeps the transaction open, and SQLite allows only one writer, so it cannot stand in for the PostgreSQL `23505` / `25P02` proof. The live `(channel_id, client_message_id)` index stays until P04.3; it is not the key.

## Consequences

P04.2 adds the additive table and the named `receipt_key` savepoint path on the panel write connection, and does not treat another unique violation or `25P02` as replay. N01 stays `confirmed-static` until that passes. P04.3 moves `message.send` onto this key, including the Actor (`OB-P01.3-SEND-KEY-SCOPE`), and stops replaying a different body (CH-003) or re-entering side-effect pipes (`OB-P01.3-REPLAY-PIPES`). P04.4 uses the same row for `extension.act` (`OB-P01.3-EXT-KEY-SCOPE`); N03 stays open until that passes. P04.5 rechecks current rights, deletion, and purge before returning a projection, and does not add `expires_at` without a measured horizon. HTTP status for these codes is P07.3.
