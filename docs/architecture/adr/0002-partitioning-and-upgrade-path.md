---
title: "ADR-0002: Partitioning and upgrade path"
description: Why chatom_messages can be partitioned by RANGE on its own primary key, and the proven, non-breaking upgrade path from a single table to a partitioned one.
outline: [2, 3]
---

# ADR-0002: Partitioning and upgrade path for `chatom_messages`

## Status

Accepted. Second ADR in the package's schema-freeze series (after [ADR-0001](/architecture/adr/0001-package-structure-canon)).

## Context

chatom commits to a scaling promise: moving a deployment up a load tier must never require a breaking migration of the core tables. "Breaking" is defined by a closed list of seven operations in the package's scale contract, the first of which is changing a primary key — including adding a column to a composite key.

At higher load, the core's single write-heavy table, `chatom_messages`, becomes a natural partitioning candidate. But declarative partitioning has no global indexes: a partitioned table's primary key and every unique constraint on it must include **all** columns of the partitioning key. The schema, as designed, failed this requirement on two axes:

- **The primary key is single-column (`id`)** and doesn't include any candidate partitioning column. Partitioning by `created_at` would require the PK to become `(created_at, id)` — a forbidden operation.
- **Four foreign keys point at the messages table** (from reactions, pins, mentions, and the generic extension child-table), and PostgreSQL/MySQL both restrict what a partitioned table can do with foreign keys, in different ways.

**A prior assumption had to be corrected.** An earlier read of a comparable open-source project's schema had produced the belief that "you cannot put a foreign key on a partitioned table" — that is true of that project's own design choice at its own scale, not a database limitation: PostgreSQL has supported foreign keys referencing a partitioned table since version 12. The genuinely hard limitation lives elsewhere: MySQL 8.4's partitioned InnoDB tables are incompatible with foreign keys on either side. This makes the decision one about **portability across the three supported databases**, not about feasibility on any single one.

Two further constraints shape the solution space: the ID strategy is swappable by the consumer (`uuid7` default, plus `ulid` and `bigint`), so any promise must hold across all three branches or be explicitly narrowed; and because the package delivers its schema via `loadMigrationsFrom` rather than published migration files, the upgrade path cannot be "edit your migration" — it must be a command or a migration shipped by an installable package.

## Decision

**Partitioning `chatom_messages` is declared possible in the form `PARTITION BY RANGE (id)` — on the primary key itself.** The core does not ship partitioning; an optional package (`chatom-partitioning`) enables it via eight steps, none of which falls into the forbidden-operations list.

### 1. The partitioning key is the primary key itself

If the partitioning key is `id` itself, the requirement "the PK includes every partitioning-key column" is satisfied trivially, and the PK stays single-column. This works on all three ID-strategy branches:

- **`uuid7`** — monotonic (timestamp in the high bits; PostgreSQL compares `uuid` byte-wise).
- **`ulid`** — monotonic lexicographically, provided the key column declares a **deterministic collation** — string comparison order otherwise depends on the database's locale/collation version, not just the bytes, and both partition boundaries and row routing are decided by that comparison. Verified empirically: on the Crockford base32 alphabet used by ULIDs, all 496 ordered character pairs compare identically under `C`, libc `en_US.utf8` and ICU `en-US` collations — but a locale-based collation carries a *version*, and the same run produced a server warning about a version mismatch with the OS library. A key whose order depends on an OS library version is unsuitable for partition boundaries regardless of today's apparent agreement, so `collate "C"` (or the MySQL/SQLite binary equivalent) remains required.
- **`bigint`** — monotonic by sequence order (no temporal locality, but that doesn't matter — see the dividend below).

### 2. The application, not the database, owns the delete cascade

While the cascading delete of a message's dependents is done only by the database, dropping the foreign keys automatically removes an observable integrity guarantee — a forbidden operation. Once the application code is the declared owner of the cascade, dropping the FK stops removing anything observable: behaviour is identical, only the mechanism enforcing it changes.

On PostgreSQL, the foreign key is additionally re-attached to the partitioned root after the attach step. On MySQL 8.4 it is not re-attached — the guarantee is held by application code alone there. SQLite has no declarative partitioning, so the question doesn't arise, and levels requiring partitioning are simply not offered on SQLite.

**Step order matters and is part of the decision, not an implementation detail.** Testing surfaced a defect not named by any prior source: `ATTACH PARTITION` on a table that still has an incoming foreign key **succeeds silently** and quietly narrows the guarantee, because the FK stays bound to the partition rather than the root — the first row that lands in a different partition becomes unreachable through that FK. This is the worst class of forbidden operation: a migration that formally succeeds while consumer-observed behaviour has already changed. Dropping the FK must therefore happen *before* the attach step, and the reverse order must be closed off by a test.

### 3. The idempotency key moves to a separate, unpartitioned table

The send-idempotency unique index, `(channel_id, sender_id, client_message_id)`, does not contain `id` and therefore cannot exist as a unique constraint on the partitioned table — verified twice: the database rejects the constraint outright, and two rows with the same key were both accepted into different partitions on a hand-assembled configuration.

The fix: at the partitioning step, uniqueness moves into a dedicated, **unpartitioned** key table `(channel_id, sender_id, client_message_id) → message_id`, owned by the `chatom-partitioning` package. This is squarely a permitted operation (a new table from an installable package, plus swapping the repository implementation) — and the seam for it already exists in v1: idempotency resolution goes through the contract method `MessageRepository::findByClientMessageId()`, bound behind an interface in the container.

### 4. Partitioning is not shipped; partitions are created by the package's own idempotent command

A partitioned table at the entry-level deployment profile is a pure tax — the core is designed for that profile to stay cheap. So v1 proves partitioning is *possible*, without enabling it by default.

Future partitions are created by an idempotent command belonging to the optional package, never by a database extension (which would require cluster-wide privileges an installed package doesn't have and shouldn't request). The command validates any consumer-configured table name against an allow-list of registered spaces before using it in DDL, since physical table names are consumer-configurable and therefore a potential DDL-injection vector.

### 5. Retention is not promised; sharding is out of scope beyond this

Partitioning by itself does not give cheap deletion of old data: `DROP PARTITION` removes tombstones that the schema's soft-delete guarantee requires it to keep, and — after the FK is dropped — leaves dependent rows orphaned. The package's obligation ends at partitioning a single database; anything beyond that (horizontal sharding, an alternate storage backend for the feed) is a SaaS-layer concern outside the package.

## Consequences

**What becomes proven, not promised.** The scaling commitment for the move from the entry tier to a higher tier is backed by eight named steps, each classified against the forbidden-operations list, with the load-bearing pair (drop-FK-then-attach) reproduced by an executable SQL script (see the appendix below).

**What becomes required work that didn't exist before.** An application-level cascading delete for messages — today the cascade is done entirely by the database. Without it, the FK-drop step remains a forbidden operation and the whole upgrade path falls apart.

**What gets more expensive.** Sending a message at the higher tier gains a second insert in the same transaction (the idempotency-key table). The cost is paid only after the upgrade, and only by consumers who have upgraded.

**What gets cheaper, for free.** Every feed except the channel list is already keyed on `id`. Under `RANGE (id)` partitioning, that means keyset pagination carries a predicate on the partitioning key and prunes partitions automatically — the first page of a channel's feed plans as an `Append` of ordered, per-partition index-only scans with no `Sort` node at all.

**What stays honestly unpleasant.** A query that doesn't carry a predicate on `id` — the idempotency resolve query is the example — scans every partition. This is the second, independent reason the idempotency-key table (step 3) exists, and it is a real, named boundary of the promise: point queries that don't carry the partitioning key get linearly more expensive with the number of partitions.

**What narrows.** Level 2+ is not supported on SQLite (no declarative partitioning there at all); on MySQL 8.4, foreign keys on the messages table disappear after the upgrade. Across the ID-strategy axis, nothing narrows — all three branches are covered.

**Trigger for revisiting this decision, declared in advance.** If a later load profile shows that scanning all partitions on the send hot path costs more than the feed benefit gained, the decision is revisited toward a different partitioning-key form — not toward the underlying scaling commitment itself.

## Alternatives considered

**A. A composite primary key `(created_at, id)` from day one.** Gives time-based partitioning without a later PK change. Rejected: every consumer at the entry tier pays immediately, even those who never scale up, and a composite PK on a write-heavy table makes every secondary index more expensive. This is a tax on the lower tier to buy a form only needed at the top — a direct violation of the package's tiered-cost principle.

**B. Partition by `created_at` while keeping the single-column PK.** Rejected by the database itself: the constraint declaration is refused with the same error observed for the idempotency key, and fixing it is exactly the forbidden operation this ADR exists to avoid.

**C. HASH partitioning on `channel_id`.** Gives even write distribution and puts a channel's point-lookups in a single partition. Rejected twice over: the PK `(id)` doesn't contain `channel_id` (same forbidden operation), and a channel's feed stops being an ordered range scan across partitions — losing exactly the dividend named above. This form is genuinely appropriate for point-lookup-dominated workloads; chatom's profile is feed-dominated, the opposite case.

**D. Abandon partitioning entirely and record it as a promise never made.** Would preserve the FK and the idempotency unique constraint untouched. Rejected: it doesn't solve the scaling problem, it removes an entire tier from the target profile, while changing nothing about the entry-tier schema in return.

**E. Hold idempotency in a shared cache-store claim instead of a database table at L2+.** The mechanism already exists and is already mandatory for other purposes. Rejected: a cache gives a window between check and insert, and the send-idempotency guarantee is defined as a property of the storage layer, not "usually works" — replacing a unique index with a cache window is exactly the class of silent weakening this decision exists to prevent.

**F. Denormalize dependent tables to remove the reference to the message entirely** (the approach taken by a comparable open-source project). Rejected: that project denormalizes because it has no tombstone contract and builds its feed differently; chatom's soft-delete guarantee requires the frame and branch links to survive deletion, so the reference to the message stays a first-class column of the dependent tables. The foreign *key* is dropped; the foreign *key column* is not.

## Appendix: proof script

The script below is executed as a single transaction ending in `ROLLBACK` — it leaves no objects behind and can be run against any PostgreSQL ≥ 12.

```sql
BEGIN;

-- 1. Today's core shape: single-column PK + idempotency key + a dependent table with an FK.
CREATE TABLE p_messages (
  id                uuid PRIMARY KEY,
  channel_id        uuid NOT NULL,
  sender_id         uuid NOT NULL,
  client_message_id text,
  CONSTRAINT p_messages_idem UNIQUE (channel_id, sender_id, client_message_id)
);
CREATE TABLE p_reactions (
  id         uuid PRIMARY KEY,
  message_id uuid NOT NULL REFERENCES p_messages(id) ON DELETE CASCADE
);

-- 2. Partitioned root with the same single-column PK — closes the PK requirement by form.
CREATE TABLE p_root (LIKE p_messages INCLUDING DEFAULTS) PARTITION BY RANGE (id);
ALTER TABLE p_root ADD PRIMARY KEY (id);            -- succeeds: partition key = PK

-- 3. A unique idempotency key ON THE ROOT is rejected by the database.
SAVEPOINT s3;
ALTER TABLE p_root ADD CONSTRAINT idem UNIQUE (channel_id, sender_id, client_message_id);
-- ERROR: unique constraint on partitioned table must include all partitioning columns
ROLLBACK TO s3;

-- 4. ATTACH while the FK is still live succeeds silently — and narrows the guarantee.
--    This is exactly why the drop-FK-then-attach order is mandatory.
SAVEPOINT s4;
ALTER TABLE p_root ATTACH PARTITION p_messages
  FOR VALUES FROM ('00000000-0000-0000-0000-000000000000')
              TO   ('80000000-0000-0000-0000-000000000000');   -- succeeds, no error
CREATE TABLE p_p2 PARTITION OF p_root
  FOR VALUES FROM ('80000000-0000-0000-0000-000000000000')
              TO   ('ffffffff-ffff-ffff-ffff-ffffffffffff');
INSERT INTO p_root VALUES ('90000000-0000-0000-0000-000000000001',
  gen_random_uuid(), gen_random_uuid(), 'k1');
INSERT INTO p_reactions VALUES (gen_random_uuid(), '90000000-0000-0000-0000-000000000001');
-- ERROR: … violates foreign key constraint
-- DETAIL: Key (message_id)=(…) is not present in table "p_messages"  <- refers to the PARTITION
ROLLBACK TO s4;

-- 5. Correct order: drop FK -> ATTACH -> re-add FK on the ROOT.
ALTER TABLE p_reactions DROP CONSTRAINT p_reactions_message_id_fkey;
ALTER TABLE p_root ATTACH PARTITION p_messages
  FOR VALUES FROM ('00000000-0000-0000-0000-000000000000')
              TO   ('80000000-0000-0000-0000-000000000000');
ALTER TABLE p_reactions ADD CONSTRAINT rx_fk
  FOREIGN KEY (message_id) REFERENCES p_root(id) ON DELETE CASCADE;

-- 6. PK composition and unique-constraint count on the root.
SELECT string_agg(a.attname, ',') AS pk
  FROM pg_index i
  JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey)
 WHERE i.indrelid = 'p_root'::regclass AND i.indisprimary;               -- id
SELECT count(*) AS unique_constraints_on_root
  FROM pg_constraint WHERE conrelid = 'p_root'::regclass AND contype = 'u';   -- 0

ROLLBACK;
```

The `ulid` and `bigint` branches, partition pruning under a keyset cursor, and the Crockford-base32 collation comparison are verified the same way, in separate rolled-back transactions.

## See also

- [Data model reference](/reference/data-model) — the full column/index reference for `chatom_messages` and the tables that reference it.
- [ADR-0001: package structure canon](/architecture/adr/0001-package-structure-canon)
- [Spaces (embeddable modules)](/concepts/spaces)
