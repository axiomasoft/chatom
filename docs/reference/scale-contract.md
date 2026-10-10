---
title: Scale & performance contract
description: The throughput envelope, pagination limits and hard invariants chatom guarantees at each deployment scale, from a bare comment thread to a corporate messenger.
outline: [2, 3]
---

# Scale & performance contract

This page defines deployment levels, pagination and size limits, and the structural invariants a consumer can rely on when planning capacity. The [measured performance reference](/reference/performance) publishes host-labelled capacity evidence separately. Measurements depend on the host and traffic shape; the guarantees below describe the package contract.

[[toc]]

## Scale levels

chatom is designed to grow through four levels, each defined by installed packages and traffic shape:

| Level | Installed packages | Typical traffic shape | What it adds | Infrastructure |
| --- | --- | --- | --- | --- |
| **L0 — comments** | core only | read-heavy comment threads | nothing beyond the bare core (six tables) | database only |
| **L1 — team chat / forum** | core + `chatom-delivery` (broadcast branch) + `chatom-attachments` + `chatom-presence`; optionally `axiomasoft-chatom-forum` | team conversations and forum discussions | realtime broadcast, attachments, presence and typing | + Redis or Reverb, object storage, a queue |
| **L2 — corporate messenger** | L1 + the outbox branch of `chatom-delivery` + `chatom-push` + `chatom-search` with an external engine | mixed corporate messaging and integrations | outgoing integrations, push, external search, an unread cache layer, read-replica reads | + a scheduler, a push gateway, a search engine, replicas |
| **L3 — platform / SaaS** | outside the package's scope | multi-tenant traffic and concentrated hot channels | message partitioning, sharding via a swappable `MessageRepository`, a separate transport layer | outside the package's scope |

::: tip Upgrading a level is additive
Moving to a higher level is `composer require` plus publishing that layer's migrations — it never requires an `ALTER` on any of the six core tables. Installing a package associated with a level (e.g. `chatom-delivery`) does not by itself mean every feature of that package is under load — its outbox branch, for instance, only starts costing anything once actually used for outgoing webhooks.
:::

::: warning L3 is not tested by the package
The package only guarantees it does not *block* the move to L3 (partition-friendly keys, a swappable repository). There is no L3-scale load environment in this project, and none is promised — L3 readiness is verified by schema review, not by a load profile.
:::

## What counts as a breaking migration

Raising a scale level must never require a breaking change to the six core tables. The following is the exhaustive definition of what "breaking" means here:

**Allowed when adding a layer:**

- new tables belonging to the package being installed (its own migration, its own publish tag);
- new indexes on core tables, including partial indexes, as long as key shape is unchanged;
- new nullable columns on core tables where "absent" is a legitimate value;
- new values in open registries (channel type, extension type, pipeline position);
- swapping a driver via configuration, including replacing `MessageRepository` in a consuming app.

**Disallowed — and this list is what "breaking migration" means:**

- changing the PRIMARY KEY of any core table, including adding a column to a composite key;
- dropping a FK declared in the core table shape (the integrity guarantee a consumer observes disappears);
- renaming or dropping a core column or table;
- adding `NOT NULL` without a default to an existing column, or narrowing its type;
- silently changing the meaning of an existing column while keeping its name;
- a mandatory backfill that requires downtime or holds a write lock for its duration;
- changing the ID strategy of an already-installed space (the key shape changes across all its tables).

This list does not restrict a package's own tables under its own SemVer policy, and it does not restrict a consumer adding its own follow-up columns via its own migrations.

## Pagination limits

List endpoints use Laravel cursor pagination, capped and defaulted by config:

| Setting | Config key | Default |
| --- | --- | --- |
| Default page size | `chatom.pagination.default_limit` | `50` |
| Max page size | `chatom.pagination.max_limit` | `100` (a larger requested `limit` is clamped, not rejected) |

See [REST API reference — cursor pagination](/reference/rest-api#cursor-pagination) for the request/response shape.

## Attachment size limits

| Setting | Config key | Default |
| --- | --- | --- |
| Max attachment size | `chatom-attachments.max_size.default` | `26214400` bytes (25 MiB); `0` = unbounded |
| Per-type override | `chatom-attachments.max_size.<type>` | overrides the default for that `AttachmentType` |

An oversized upload raises `AttachmentTooLargeException` (`413`). See [Drivers reference](/reference/drivers) for the storage driver behind uploads.

## Structural guarantees

These are architectural invariants the package is built to preserve, independent of scale level:

- **Cursor-based reads, not offsets.** Message history and channel lists page via a NOT NULL, monotonic, per-channel-unique cursor key — never `OFFSET`. This keeps pagination stable under concurrent inserts and efficient at any table size.
- **Read state is a cursor, not per-message receipts.** Each member stores a `last_read_position` watermark with its message pointer. Exact unread counts use a `COUNT(*)` over committed positions above that watermark, excluding own, silent, pending, hidden and deleted messages. Total unread sums those counts across active memberships. Work grows with the eligible unread backlog and the number of joined channels: on the bench `ci` dataset a reader in 222 channels costs about 1 ms of database time on PostgreSQL and 40 ms on MySQL. That is within the 1.0 budget. The count is always exact; there is no bounded ("99+") variant that stops counting early. No per-message receipt table or send-time recipient fan-out is used. See [REST API reference — Reads](/reference/rest-api#reads-read-receipts).
- **Send idempotency.** A `client_message_id`, unique within a channel's scope, makes a repeated send return the existing message rather than erroring or duplicating — safe under concurrent retries.
- **Deletion is a tombstone.** Deleting a message preserves its row skeleton (id, feed position, thread links) rather than removing it outright, so surrounding pagination and threads are undisturbed.
- **Ephemeral state has no tables.** Presence and typing state live in a TTL-based store (cache/array/redis), never in the database — the L0 (bare core) deployment carries no tax for a feature it doesn't use.
- **Outbox delivery has a single retry owner.** The outgoing-webhook branch uses `FOR UPDATE SKIP LOCKED` with backoff and a dead-letter queue on exhaustion, so a crashed worker cannot cause duplicate delivery.
- **Partition-friendly by design.** Core table keys are chosen so that raising to a sharded/partitioned deployment (L3) does not require changing the PRIMARY KEY or dropping FKs that a consumer depends on — see [What counts as a breaking migration](#what-counts-as-a-breaking-migration).

::: tip Host-labelled measurements
The [measured performance reference](/reference/performance) publishes historical latency/throughput evidence with its host, dataset, runtime, date and revision. These observations are measured, not guaranteed. Each machine uses its own ignored configuration and baselines; structural invariants above remain the durable contract. Measure your deployment against its own hot-channel and traffic profile.
:::

## See also

- [Drivers reference](/reference/drivers) — the broadcast, storage, search, push and presence drivers behind the infrastructure this page assumes.
- [REST API reference](/reference/rest-api) — cursor pagination parameters and response shape in full.
- [Configuration reference](/reference/config-schema) — every `chatom.*` config key, including `pagination` and `attachments`.
- [SemVer policy](/reference/semver-policy) — what counts as a breaking change to the public API and registries.
