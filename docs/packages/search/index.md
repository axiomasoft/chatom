---
title: Search
description: The axiomasoft/chatom-search package — channel-scoped message search behind a swappable SearchDriver, with a zero-infrastructure database driver.
---
<!-- Generated from packages/search/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Search

Install `axiomasoft/chatom-search` to add channel-scoped full-text search over message bodies, newest first, behind a swappable `SearchDriver`. Searching only requires the actor to be able to *view* the channel.

```sh
composer require axiomasoft/chatom-search
```

## Search endpoint

```
GET {prefix}/channels/{channel}/search?q=<term>&limit=<n>
```

Route name: `chatom.channels.search` → `SearchController@index`.

| Query param | Notes |
|-------------|-------|
| `q` | The search term. An absent/empty/whitespace term yields an empty result set (no error). |
| `limit` | Optional. Clamped to `chatom.pagination.max_limit` (100); defaults to `chatom.pagination.default_limit` (50) when omitted. |
| `space` | Optional space selector. |

**Request:**

```bash
curl -G https://app.test/api/v1/chatom/channels/01J.../search \
  -H "Authorization: Bearer <token>" \
  --data-urlencode "q=invoice" \
  --data-urlencode "limit=20"
```

**Response** — a `MessageResource` collection of the matching messages (same shape as the message history endpoint), newest first:

```json
{
  "data": [
    { "id": "01J...", "channel_id": "01J...", "body": "the invoice is attached", "...": "..." }
  ]
}
```

## What the controller does

`SearchController@index` mirrors the other read endpoints:

1. **Resolve the channel** (space-aware); `404 channel_not_found` if absent.
2. **Authorize** — the actor must be able to view the channel; a non-member gets `403 not_a_member`.
3. **Run** `SearchService::search()` with the trimmed `q` and the clamped `limit`, and return the hits through `MessageResource`.

## `SearchService` — driver dispatch and hydration

```php
public function search(Channel $channel, string $query, ?int $limit = null): Collection
```

The service is a read-only evaluator over the configured `SearchDriver`. It:

1. Reads the channel's **space** from its discriminator and resolves that space's `search` driver override (space `??` global).
2. Calls the driver's `search(channelId, query, limit)`.
3. **Normalises both result shapes to `Message` models** so the HTTP layer always sees models:
   - A driver returning already-hydrated `Message` models (the default `DatabaseSearchDriver`) passes through untouched.
   - A driver returning scalar ids (an external engine like Manticore/Meilisearch) has each id resolved through the read repository (space-aware). Ids whose row no longer exists are **dropped**, so a stale external index never surfaces a phantom hit.

The `limit` is clamped to `pagination.max_limit`, defaulting to `pagination.default_limit` — the same bound every list endpoint applies.

## SearchDriver — the swap seam

```php
interface SearchDriver
{
    public function indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void;
    public function deleteMessage(string $messageId): void;

    /** @return Collection<int, mixed>  Message models or scalar ids */
    public function search(string $channelId, string $query, int $limit = 20): Collection;
}
```

The contract works on scalar identifiers — it must not depend on Eloquent. Built-in implementations:

| Name | Class | Behaviour |
|------|-------|-----------|
| `database` (default) | `DatabaseSearchDriver` | Zero-infrastructure: the messages table **is** the index. `indexMessage`/`deleteMessage` are deliberate no-ops (the row already exists / removal follows the message row). `search()` runs a scoped, case-insensitive substring match and returns hydrated `Message` models. |
| `null` | `NullSearchDriver` | No-op driver returning an empty collection. |

The active driver is `chatom.drivers.search` (env `CHATOM_SEARCH`, default `database`), overridable per space via `driver('search', '<name>')`.

## How the Database driver matches

The default driver favours **portability over power**. Its query is a `LIKE %term%` with two deliberate clauses so it behaves identically across SQLite, PostgreSQL and MySQL:

- `LOWER(body) LIKE LOWER(?)` — portable case-insensitivity (notably PostgreSQL's `LIKE` is case-sensitive by default).
- `ESCAPE '\'` — without an explicit escape character, SQLite/PostgreSQL have no default, so a user term containing a literal `_` or `%` (e.g. `file_name`, `50%`) would treat those as wildcards and never match. The driver escapes `\`, `%`, `_` in the term first.

Rows are scoped to `channel_id`, filtered to non-null bodies, ordered newest-first (`created_at` desc, then key desc) and capped at `limit`. An empty/whitespace query short-circuits to an empty collection.

::: warning Database driver tradeoff
`LIKE` gives you exact substring matching with **no ranking and no typo tolerance**. For relevance scoring or fuzzy matching, swap in a dedicated engine driver (Manticore/Meilisearch). Those would implement `indexMessage`/`deleteMessage` to feed an external index and return scalar ids from `search()` — which `SearchService` then hydrates and de-stales for you. A per-engine PostgreSQL driver would instead use `ILIKE` / `pg_trgm`, but that is an optimisation on top of this portable baseline.
:::

::: tip Space awareness on read
The Database driver resolves the message model through the **default** space's model map, so a per-space `Message` subclass on its own table is searched correctly. A per-space `$space` argument is not yet part of the `SearchDriver` contract — it would be threaded here once added.
:::

## Error responses (search)

| Condition | Status | `error` code |
|-----------|--------|--------------|
| Unknown channel | `404` | `channel_not_found` |
| Actor not a channel member | `403` | `not_a_member` |
| Empty / whitespace `q` | `200` | — (empty result set) |

## Query to index

This package owns no tables. The default `database` driver queries the core messages table and relies on its channel history index; see [Query to index](/reference/data-model#query-to-index).

## See also

- [Drivers reference](/reference/drivers) — full SearchDriver contract and registration
- [Spaces](/concepts/spaces) — per-space features, drivers and settings
- [REST API reference](/reference/rest-api) — the complete route surface and error-code mapping
