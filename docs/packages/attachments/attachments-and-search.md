---
title: Attachments & search
---
<!-- Generated from packages/attachments/docs/attachments-and-search.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Attachments & search

Two read/write features that sit on top of the message domain: **attachments** let a client upload a binary once (behind a swappable [StorageDriver](/reference/drivers)) and then reference its metadata when sending a message, while **search** runs a channel-scoped full-text query over message bodies behind a swappable [SearchDriver](/reference/drivers). Both are thin HTTP entries over space-aware services — no Eloquent or storage logic lives in the controllers.

## Attachments

The upload is a **two-step round trip** by design: the binary never travels inside a message-send request. You upload the file first, get back a small metadata object, and then echo that object into `attachments[]` when you send the message.

```
POST channels/{id}/attachments   ──▶  { type, url, size_bytes, name, meta }
                                          │
                                          ▼
POST channels/{id}/messages      ◀──  attachments: [ { type, url, size_bytes, ... } ]
```

This keeps message sends small and idempotent, lets the storage layer own the (collision-resistant) filename, and means the same validation rules apply at upload time and again at send time — an upload that succeeds cannot be rejected at send time for type or size.

### Upload endpoint

```
POST {prefix}/channels/{channel}/attachments
```

The route prefix defaults to `api/v1/chatom` (configurable via `CHATOM_ROUTE_PREFIX`). Like every chatom route it runs the base middleware (`chatom.route.middleware`, default `['api']`) plus `chatom.user`, which resolves the acting [Actor](/concepts/members-and-grants) and returns `401` when it cannot.

Route name: `chatom.channels.attachments` → `AttachmentController@store`.

**Request** — `multipart/form-data` with a single required `file` field:

| Field | Type | Notes |
|-------|------|-------|
| `file` | file (required) | The upload. A cheap kilobyte ceiling is derived from `chatom-attachments.max_size.default` for the FormRequest `max:` rule; the authoritative per-type, space-aware check runs in the service. |
| `space` | string (optional) | Space selector carried on the request. Omit for the default space. |

::: code-group

```bash [cURL]
curl -X POST https://app.test/api/v1/chatom/channels/01J.../attachments \
  -H "Authorization: Bearer <token>" \
  -F "file=@./photo.png"
```

```php [PHP (HTTP client)]
$metadata = Http::withToken($token)
    ->attach('file', file_get_contents('photo.png'), 'photo.png')
    ->post('https://app.test/api/v1/chatom/channels/01J.../attachments')
    ->json();
```

:::

**Response** — `201 Created` with the attachment metadata (the shape of `AttachmentResource` over an `AttachmentData` value object):

```json
{
  "data": {
    "type": "image",
    "url": "https://cdn.test/chatom/default/01J.../9f1c....png",
    "size_bytes": 84213,
    "name": "photo.png",
    "meta": {}
  }
}
```

::: tip The binary stays behind the driver
Only the resolved `url`/locator, `type`, `size_bytes`, `name` and `meta` travel back. The bytes themselves live behind the `StorageDriver` — the domain persists only metadata.
:::

### What the controller does

`AttachmentController@store` is intentionally thin. In order:

1. **Resolve the channel** through the space-aware channel service (`Chatom::channels()->find()`); `404 channel_not_found` if it does not exist.
2. **Authorize** — the actor must be able to *view* the channel (membership). A non-member gets `403 not_a_member`. Uploading is a write, but membership is the access gate.
3. **Feature gate** — the channel's space must have the `attachments` feature enabled; otherwise `422 attachments.disabled`.
4. **Hand off** to `AttachmentService::upload()`, which validates and stores, then return `AttachmentResource` with `201`.

No Eloquent calls and no storage logic live in the controller.

### `AttachmentService::upload()` — MIME → type, validation, storage

```php
public function upload(Channel $channel, UploadedFile $file, ?string $space = null): AttachmentData
```

The service is a read-only evaluator over space settings plus the storage driver — it persists no domain entity. It does four things:

**1. Infer the type from the file's MIME.** The client-declared type is never trusted at upload; the type is derived from `UploadedFile::getMimeType()`:

| MIME prefix | `AttachmentType` |
|-------------|------------------|
| `image/*` | `image` |
| `video/*` | `video` |
| `audio/*` | `voice` |
| anything else | `document` |

::: warning Four media kinds
`AttachmentType` is exactly `image`, `document`, `voice`, `video`. Note `audio/*` maps to **`voice`** (not "audio"), and there is no separate generic `file` case — non-media uploads become `document`.
:::

**2. Assert the type is allowed.** Against the space's `attachments.allowed_types` list. An empty list (the default) allows all types. A disallowed type throws `MessageRejectedException` → `422 message_rejected` with reason `attachment_type_not_allowed`.

**3. Assert the size is within the limit.** Against the per-type byte ceiling from `attachments.max_size`, falling back to the `default` key. A zero or unset limit means *unbounded*. An oversized file throws `AttachmentTooLargeException` → `413 attachments.too_large`, carrying both the limit and the actual size in the body.

**4. Store the binary** via the space-aware `StorageDriver` under a per-space, per-channel path prefix:

```
chatom/{space-slug}/{channel-key}/{driver-chosen-filename}
```

The service supplies only the directory prefix; the driver appends its own collision-resistant filename. The returned `AttachmentData` carries `type`, `url`, `sizeBytes`, the original client name, and an empty `meta` array (width/height/duration/waveform are a consumer concern — populate `meta` yourself before sending if you want them persisted).

::: tip Same rules as the send pipeline
The type/size checks here mirror the `ValidateAttachments` send-pipe — same config keys (`attachments.allowed_types`, `attachments.max_size`), same exceptions and error codes. That is the contract that makes the upload→send round trip safe: a validated upload won't be re-rejected for type or size when you send. See [Message pipeline](/advanced/extending#custom-send-pipeline-pipes).
:::

### Attaching to a message send

The upload response is the exact shape you put into `attachments[]` on the message-send request. `SendMessageRequest` validates each entry:

| Field | Rule |
|-------|------|
| `attachments.*.type` | required, string |
| `attachments.*.url` | required, string |
| `attachments.*.size_bytes` | required, integer, `min:0` |
| `attachments.*.name` | optional, nullable string |
| `attachments.*.meta` | optional, array |

A message may carry attachments **without** a body — `body` is `required_without:attachments`.

```json
// POST channels/{id}/messages
{
  "attachments": [
    {
      "type": "image",
      "url": "https://cdn.test/chatom/default/01J.../9f1c....png",
      "size_bytes": 84213,
      "name": "photo.png",
      "meta": {}
    }
  ]
}
```

On send these become `AttachmentData` instances inside the internal `SendMessageInput`, and the `ValidateAttachments` pipe re-checks type and size before persistence.

### StorageDriver — the swap seam

```php
interface StorageDriver
{
    public function store(UploadedFile $file, string $path): string; // returns url/locator
    public function delete(string $url): bool;
    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string;
}
```

Built-in implementations:

| Name | Class | Behaviour |
|------|-------|-----------|
| `flysystem` (default) | `FlysystemStorageDriver` | Writes to the configured disk via Laravel's `Storage` (Flysystem). Stores under a UUID filename that keeps the original extension — the client name is never used for the path. Returns `disk->url(...)`. `temporaryUrl()` signs a URL on disks that support it and degrades to the plain URL on those that don't (e.g. the local driver). |
| `null` | `NullStorageDriver` | Fail-fast placeholder: `store()` throws `StorageDriverUnavailableException` rather than persist a phantom locator. `delete()` is a no-op (`false`); `temporaryUrl()` is identity pass-through. |

The active driver is `chatom.drivers.storage` (env `CHATOM_STORAGE`, default `flysystem`), overridable per space via `driver('storage', '<name>')`. The Flysystem disk is `chatom-attachments.disk` (env `CHATOM_ATTACHMENTS_DISK`), falling back to the application's default disk when unset — so the same code targets local, S3, or any Flysystem adapter.

### Attachment configuration

```php
// config/chatom.php
'drivers' => [
    'storage' => env('CHATOM_STORAGE', 'flysystem'), // flysystem|null
],

'attachments' => [
    'disk' => env('CHATOM_ATTACHMENTS_DISK'), // null = app default disk
    'allowed_types' => [],                    // empty = allow all AttachmentType values
    'max_size' => [
        'default' => 25 * 1024 * 1024,        // 25 MB; per-type keys override
    ],
],
```

Per-type overrides use the `AttachmentType` value as the key, e.g.:

```php
'max_size' => [
    'default' => 25 * 1024 * 1024,
    'image'   => 10 * 1024 * 1024,
    'video'   => 100 * 1024 * 1024,
],
```

All of `allowed_types`, `max_size`, the storage driver and the `attachments` feature flag are resolvable per space — see [Spaces](/concepts/spaces).

### Error responses (attachments)

| Condition | Status | `error` code |
|-----------|--------|--------------|
| Unknown channel | `404` | `channel_not_found` |
| Actor not a channel member | `403` | `not_a_member` |
| `attachments` feature off for the space | `422` | `attachments.disabled` |
| Type outside the space's allow-list | `422` | `message_rejected` (reason `attachment_type_not_allowed`) |
| File over the per-type / default size limit | `413` | `attachments.too_large` |
| Storage driver is `null` | (driver throws `StorageDriverUnavailableException`) | — |

All chatom errors share the JSON shape `{ "error": "<code>", "message": "<human-readable>" }`.

## Search

Channel-scoped full-text search over message bodies, newest first, behind a swappable `SearchDriver`. Searching only requires the actor to be able to *view* the channel.

### Search endpoint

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

### What the controller does

`SearchController@index` mirrors the other read endpoints:

1. **Resolve the channel** (space-aware); `404 channel_not_found` if absent.
2. **Authorize** — the actor must be able to view the channel; a non-member gets `403 not_a_member`.
3. **Run** `SearchService::search()` with the trimmed `q` and the clamped `limit`, and return the hits through `MessageResource`.

### `SearchService` — driver dispatch and hydration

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

### SearchDriver — the swap seam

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

### How the Database driver matches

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

### Error responses (search)

| Condition | Status | `error` code |
|-----------|--------|--------------|
| Unknown channel | `404` | `channel_not_found` |
| Actor not a channel member | `403` | `not_a_member` |
| Empty / whitespace `q` | `200` | — (empty result set) |

## See also

- [Drivers reference](/reference/drivers) — full StorageDriver / SearchDriver contracts and registration
- [Spaces](/concepts/spaces) — per-space features, drivers and settings
- [Message pipeline](/advanced/extending#custom-send-pipeline-pipes) — where `ValidateAttachments` runs on send
- [REST API reference](/reference/rest-api) — the complete route surface and error-code mapping
