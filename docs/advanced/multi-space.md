---
title: Multi-space deployments
description: Running several spaces in one application, on one or more database connections, and what isolation each setup guarantees.
---

# Multi-space deployments

<!-- source: packages/core/src/Spaces/Space.php, packages/core/src/Spaces/Internal/Services/ConnectionSpaceTransactions.php, packages/core/src/Spaces/Exceptions/MixedConnectionException.php, packages/core/src/Spaces/Exceptions/SharedStorageException.php -->

One application can host many spaces: the built-in `default` space plus a space for each domain entity that needs its own chat. [Add a space](/guides/add-a-space) shows how to create one. This page covers what changes when there is more than one, and how to keep them apart.

## What is isolated

Each space is its own **storage boundary**.

| Isolated per space | How |
| --- | --- |
| Tables | A table prefix or an explicit table map per space. Two spaces that would claim the same physical table on the same database fail definitions compilation instead of silently sharing it. |
| Models | A model map per space, with space-aware models. |
| Id strategy | `uuid7`, `ulid` or `bigint` per space. It cannot be changed once the space is installed. |
| Policies, drivers, settings | Per-space overrides fall back to the global `chatom.*` configuration. |
| Operation stages | A space can contribute stages that run only for its own operations. |
| Idempotency receipts, outbox rows | Stored with the space, in its transaction. |
| Channel types | Each space restricts the set of channel types it allows. |

An id is only meaningful together with its space. The same channel id in two spaces is two different channels, so pass the space on every call — a `SpaceId` in PHP, the `space` parameter over REST. A call that names an unknown space fails; it never falls back to the default one. To pick the space of a request from a route parameter, a subdomain or a header instead of the `space` parameter, bind a `SpaceSelector` (`chatom.http.space_selector`, see [Tenancy](/advanced/tenancy#choosing-the-space-of-a-request)). Realtime channels of a space other than `default` are named `chatom.space.{space}.channel.{id}`.

## Sharing storage on purpose

Use `aliasOf()` when a second space id should read and write the same tables as another. An alias is not a second isolated space. Two spaces without an alias that point at the same tables are a configuration error.

## One connection or several

A space writes through one named database connection, set with `connection()` on the space. The default is `database.default`.

- **One connection for all spaces** is the simplest option and gives you real cross-space transactions only if your own code opens them. chatom itself never spans spaces in one operation.
- **A connection per space** puts each chat on its own database or schema, which lets you size, back up and retire them independently.

Within an operation, every write must use the connection of the space that started it. If a model resolves to a different connection, the transaction is refused with a `MixedConnectionException` (`mixed_connection`) instead of writing half of the data somewhere else. Connections used by spaces must be declared in your database configuration.

## Operating several spaces

- `chatom:schema:sync`, `chatom:schema:status`, `chatom:schema:doctor` and `chatom:doctor` accept `--space=` to act on one space; the schema commands take every space when it is omitted. `chatom:repair` and `chatom:webhooks:egress-profile` act on the `default` space unless you pass `--space=`.
- `chatom:relay` and `chatom:prune` visit every space.
- Webhook endpoint subscriptions are stored with their space.
- Realtime events carry the space, and the driver is resolved per space, so different spaces can broadcast over different transports.

## How many spaces

Separate tables per space suit a handful of domain-meaningful chats. Each space adds its own set of tables and its own migrations, and every schema command has to visit each of them. If you need thousands of small chats, model them as channels of one space instead, and use a space for the domain boundary.

## Related

- [Spaces](/concepts/spaces) — the full model and the provider API.
- [Schema lifecycle](/advanced/schema)
- [Schema commands](/operations/schema)
