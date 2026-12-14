---
title: Search
description: Channel-scoped message search behind a swappable SearchDriver, with a zero-infrastructure database driver.
---
<!-- Generated from packages/core/docs/search.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Search

chatom ships channel-scoped full-text search over message bodies, newest first, behind a swappable `SearchDriver`. Searching only requires the actor to be able to *view* the channel.

The `database` driver is part of `axiomasoft/chatom`. Select it with `CHATOM_SEARCH=database` (`chatom.drivers.search`) and expose the endpoint by listing `search` in `chatom.route.endpoints`:

```php
// config/chatom.php
'route' => ['endpoints' => ['search']],
```

Without the group the route does not exist; the driver stays available to PHP callers.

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
2. **Authorize** — the actor must be able to view the channel; otherwise the response is `404 channel_not_found`.
3. **Run** `SearchService::search()` with the trimmed `q` and the clamped `limit`, and return the hits through `MessageResource`.

## `SearchService` — driver dispatch and hydration

```php
public function search(Channel $channel, string $query, ?int $limit = null): Collection
```

The service is a read-only evaluator over the configured `SearchDriver`. It:

1. Reads the channel's **space** and resolves that space's `search` driver override (space `??` global).
2. Asks the driver with a `SearchQuery` (`SpaceId`, channel id, text, limit, cursor) and gets a `SearchResult` — message **ids** in rank order and the cursor of the next page.
3. **Reads the ids back in the same space** (one query per driver answer) and keeps only the messages of the channel that the viewer is authorized to read (`ViewerMessageReader` / `MessageListingScope`): a deleted message is shown to nobody, a pending or hidden one only to a moderator of the channel. An id the space does not hold — another space's, a stale index entry — is dropped and reveals nothing.
4. While withheld or foreign ids leave the page short, asks the driver for the missing remainder after its cursor. One search examines at most **8 × `pagination.max_limit`** ids; past that the page is shorter than the limit and `nextCursor` continues after the ids examined.

The `limit` is clamped to `pagination.max_limit`, defaulting to `pagination.default_limit` — the same bound every list endpoint applies. The REST response is unchanged: a page of messages.

## SearchDriver — the swap seam

```php
interface SearchDriver
{
    public function search(SearchQuery $query): SearchResult;
}

final readonly class SearchQuery
{
    public function __construct(
        public SpaceId $space,
        public string $channelId,
        public string $text,
        public int $limit = 20,
        public ?string $cursor = null,
    ) {}
}

final readonly class SearchResult
{
    /** @param list<string> $messageIds */
    public function __construct(public array $messageIds, public ?string $nextCursor = null) {}
}
```

The contract works on scalar identifiers — it must not depend on Eloquent — and has no indexing methods: an external engine keeps its own index (fed from the outbox or a listener of its own), and core never trusts what it answers. Built-in implementations:

| Name | Class | Behaviour |
|------|-------|-----------|
| `database` (default) | `DatabaseSearchDriver` | Zero-infrastructure: the messages table **is** the index. `search()` runs a scoped, case-insensitive substring match in the messages table of the query's space and returns ids newest first, paged by a keyset cursor. |
| `null` | `NullSearchDriver` | No-op driver returning no ids. |

The active driver is `chatom.drivers.search` (env `CHATOM_SEARCH`, default `database`), overridable per space via `driver('search', '<name>')`.

## How the Database driver matches

The default driver favours **portability over power**. Its query is a `LIKE %term%` with two deliberate clauses so it behaves identically across SQLite, PostgreSQL and MySQL:

- `LOWER(body) LIKE LOWER(?)` — portable case-insensitivity (notably PostgreSQL's `LIKE` is case-sensitive by default).
- `ESCAPE '!'` — without an explicit escape character, SQLite/PostgreSQL have no default, so a user term containing a literal `_` or `%` (e.g. `file_name`, `50%`) would treat those as wildcards and never match. The driver escapes `!`, `%`, `_` in the term first.

Rows are scoped to `channel_id` in the space's table, filtered to non-null bodies and non-deleted messages, ordered newest-first (`created_at` desc, then key desc) and capped at `limit`. An empty/whitespace query short-circuits to an empty result. The driver does not decide visibility — pending and hidden messages are candidates, because a moderator is shown them — core narrows the ids afterwards.

::: warning Database driver tradeoff
`LIKE` gives you exact substring matching with **no ranking and no typo tolerance**. For relevance scoring or fuzzy matching, swap in a dedicated engine driver (Manticore/Meilisearch) that answers ids from its own index — which `SearchService` then reads back and de-stales for you. A per-engine PostgreSQL driver would instead use `ILIKE` / `pg_trgm`, but that is an optimisation on top of this portable baseline.
:::

::: tip Space awareness
The query carries the `SpaceId`, and the Database driver resolves the message model of **that** space, so a per-space `Message` subclass on its own table is searched correctly and two spaces with the same ids never see each other's rows.
:::

## Error responses (search)

| Condition | Status | `error` code |
|-----------|--------|--------------|
| Unknown channel | `404` | `channel_not_found` |
| Actor not a channel member | `403` | `not_a_member` |
| Empty / whitespace `q` | `200` | — (empty result set) |

## Query to index

The search driver owns no tables. The default `database` driver queries the core messages table and relies on its channel history index; see [Query to index](/reference/data-model#query-to-index).

## See also

- [Drivers reference](/reference/drivers) — full SearchDriver contract and registration
- [Spaces](/concepts/spaces) — per-space features, drivers and settings
- [REST API reference](/reference/rest-api) — the complete route surface and error-code mapping
