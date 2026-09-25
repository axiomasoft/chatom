# P04.1 durable receipt contract

Concrete schema, states, and conflict path for D19. Product code is unchanged.
N01 and N03 stay `confirmed-static`.

## Where the row lives

One receipt table per panel storage boundary, on that panel's connection.
It is not shared across panels, not partitioned with `chatom_messages`, and not
stored on the application default connection. An alias of one boundary (D06) is
one table. The resolved panel id is still a key column so two panel ids cannot
share a key by accident.

Logical table: `receipts`. Physical name and the unique constraint use the panel
table prefix. The constraint's logical id is `receipt_key`. P04.2 matches the
PostgreSQL error's constraint name to that panel's physical name.

## Key

Unique `receipt_key`:

1. `panel_id` — resolved panel, not the raw selector.
2. `actor_namespace`
3. `actor_id`
4. `operation` — the family id (`message.send`, `extension.act`, …).
5. `target_key` — the canonical target string in `command-coverage.md`.
6. `client_key` — the caller key. Never an empty string. No key means no row.

The fingerprint is not part of the unique key.

## Columns

| Column | Required | Meaning |
|:--|:--|:--|
| `panel_id`, `actor_namespace`, `actor_id`, `operation`, `target_key`, `client_key` | yes | The key above |
| `fingerprint_version` | yes | Integer. Version 1 is the algorithm below |
| `fingerprint` | yes | Lower-hex SHA-256 of the version's canonical intent |
| `state` | yes | `in_flight`, `committed`, or `rolled_back` |
| `outcome` | on commit | `created` or `unchanged`. Null while `in_flight` or `rolled_back` |
| `resource_type`, `resource_id` | on commit | The resource this attempt bound. Null on `rolled_back` |
| `delivery_intent_id` | when a fact was staged | One reference. Null when delivery is off or the attempt failed |
| `retention` | yes | `active`, `resource_deleted`, or `resource_purged` |
| `attempt` | yes | Starts at 1. Increments when `rolled_back` becomes a new `in_flight` |

No response body, no intent payload, no `expires_at`. Replay builds the current
Viewer projection (D09). P04.5 does that read. It does not need an original-response
column.

## Fingerprint version 1

UTF-8 JSON. Object keys sorted lexicographically at every object. Arrays keep the
caller's order. A missing field stays missing; JSON `null` stays present. No Unicode
normalization and no trim that changes meaning. Digest is SHA-256 over those bytes.

`message.send` version 1 covers channel, sender Actor, body and derived text,
omitted-versus-null fields, order-sensitive attachments, mentions, extension nodes,
reply/parent, and the target. A body-only hash is not version 1.

A different `fingerprint_version` on the same key is `fingerprint_version`, not a
replay and not a new write.

## States

```text
no row + key present
  → insert in_flight inside the panel transaction
in_flight → committed     on success, same transaction as the mutation
in_flight → rolled_back   only as a committed failure receipt after the domain
                           work has been rolled back to the savepoint
rolled_back + same fingerprint → new in_flight (attempt + 1), not a replay
committed does not return to in_flight
```

`in_flight` is not committed by itself. Other sessions do not observe it. They
block on `receipt_key` until the holder commits or rolls back. This item sets no
wait timeout. After the holder finishes, the waiter takes the committed, rolled-back,
or absent path. A crash before commit leaves no receipt and no domain rows.

## Conflict path

```text
BEGIN on the panel connection
  SAVEPOINT receipt
  insert or take the receipt row
  on unique_violation of this panel's receipt_key only:
    ROLLBACK TO receipt
    SELECT the winner on this same write connection
    same version and digest, committed → stop; outcome is replayed or unchanged
    different version or digest → stop; fingerprint_mismatch or fingerprint_version; no write
    same version and digest, rolled_back → new attempt
  else:
    domain mutation and, when delivery is enabled, one intent id
    set committed, resource identity, intent id
COMMIT
```

Any other integrity error, including `23505` on `(channel_id, client_message_id)`
or on a reaction/pin/membership unique, is not this path. If that error aborts the
PostgreSQL transaction, the outer transaction rolls back. The caller does not issue
a `SELECT` in that aborted block. `25P02` is not `replayed`.

A failure after the receipt insert and before commit rolls back to the savepoint,
then commits one `rolled_back` row for that key and fingerprint with no resource id
and no intent id. Validation, authorization, and a missing revision fail before the
insert: no receipt row.

Winner readback uses the write connection (`useWritePdo` is the Laravel reference).
Not a replica.

## Diagrams

Create (`message.send`, keyed `channel.create`, keyed `extension.act`):

```text
winner
  no row → in_flight → mutation + one intent → commit → created
  crash or full ROLLBACK before commit → no row, no children, no intent
  later same key + same fingerprint → new attempt, not replayed

concurrent duplicate
  second insert waits on receipt_key
  winner commits → waiter ROLLBACK TO savepoint, reads winner, replayed, no second write
  winner rolls back → waiter inserts and becomes the new attempt
  25P02 is not the waiter's outcome

lost response
  winner already committed → same key + same fingerprint → replayed
  one resource, one intent id, current Viewer projection

different intent
  committed or rolled_back row exists → fingerprint_mismatch → no write
  no row (failed before insert, or full rollback) → new attempt

old fingerprint version
  row exists with another fingerprint_version → fingerprint_version → no write
```

Update and action (`message.edit`, `message.delete`, keyed channel and role updates,
`forum.hide`, `forum.restore`):

```text
missing expected revision → invalid_intent, no receipt
revision is not current → stale_revision, no receipt, no write
current, stored state already matches, no key → unchanged, no fact
current, stored state differs, no key → one write; lost-response retry is not promised
same key + same fingerprint, committed → replayed, no second write, no second audit row
same key + different fingerprint → fingerprint_mismatch, no write
winner rollback before commit → no receipt; same fingerprint may try again
```

Deletion and expiry:

```text
soft delete or hide
  receipt and resource id remain
  retention = resource_deleted
  replay does not restore cleared content
  projection follows the deletion state (P04.5)

purge
  retention = resource_purged
  the key is not freed
  a later retry does not create a new resource
  not_found versus a content-free tombstone is P04.5

expiry
  no TTL and no expires_at
  committed and rolled_back rows stay for the life of the storage boundary
  idempotency.ttl 600 is not this rule
```

## Compatibility

Mode is `migration/deprecation` (`findings/P00/compatibility-mode.md`).

The receipt table is additive. The migration that adds it does not drop or rewrite
`(channel_id, client_message_id)`. Rolling that migration back drops the receipt
table only. Existing sends still dedupe on the live channel-scoped key, which is
the known incomplete scope, not the D19 key.

Public surface inventory does not gain a route or an error envelope here. Outcome
codes are product codes, not exception class names (D13). HTTP status for them is
P07.3. Codes this contract names: `fingerprint_mismatch`, `fingerprint_version`,
`stale_revision`, `invalid_intent`, plus the existing tags `created`, `unchanged`,
`replayed`, `conflict`, and `in_flight`.

Soft-deleted message frames keep `client_message_id` (`docs/reference/data-model.md`).
That column is not the receipt. Both can exist. Replay still does not restore body.
