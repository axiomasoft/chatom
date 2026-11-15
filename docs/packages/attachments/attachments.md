---
title: Attachments API
---
<!-- Generated from packages/attachments/docs/attachments.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Attachments API

**Attachments** let a client upload a binary once (behind a swappable [StorageDriver](/reference/drivers)) and then reference its metadata when sending a message. The upload endpoint is a thin HTTP entry over a space-aware service — no Eloquent or storage logic lives in the controller.

## Upload flow

The upload is a **two-step round trip** by design: the binary never travels inside a message-send request. You upload the file first, get back a small metadata object, and then echo that object into `attachments[]` when you send the message.

```
POST channels/{id}/attachments   ──▶  { type, url: <staging id>, size_bytes, name, meta, state }
                                          │
                                          ▼
POST channels/{id}/messages      ◀──  attachments: [ { type, url: <that id>, size_bytes, ... } ]
```

`url` is the staging row id, not a CDN address. Send looks that row up. An arbitrary URL is rejected, and a changed size on a real id is rejected too. Type and size are checked again at send against the stored row.

### Upload endpoint

```
POST {prefix}/channels/{channel}/attachments
```

The route prefix defaults to `api/v1/chatom` (configurable via `CHATOM_ROUTE_PREFIX`). Like every chatom route it runs the base middleware (`chatom.route.middleware`, default `['api']`) plus `chatom.user`, which resolves the acting [Actor](/concepts/members-and-grants) and returns `401` when it cannot.

Route name: `chatom.channels.attachments` → `AttachmentController@store`.

**Request** — `multipart/form-data` with a single required `file` field:

| Field | Type | Notes |
|-------|------|-------|
| `file` | file (required) | The upload. The service applies the authoritative per-type, space-aware size limit and returns 413 when exceeded. A default size does not override a larger type or space allowance. |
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
    "id": "019a7540-1234-7000-8000-000000000001",
    "url": "019a7540-1234-7000-8000-000000000001",
    "state": "validated",
    "size_bytes": 84213,
    "name": "photo.png",
    "meta": []
  }
}
```

::: tip The binary stays behind the driver
Only the resolved `url`/locator, `type`, `size_bytes`, `name` and `meta` travel back. The bytes themselves live behind the `StorageDriver` — the domain persists only metadata.
:::

### What the controller does

`AttachmentController@store` is intentionally thin. In order:

1. **Resolve the channel** through the space-aware channel service (`Chatom::channels()->find()`); `404 channel_not_found` if it does not exist.
2. **Authorize** — the actor needs `SendMessage`. A non-member gets `404 channel_not_found`. A member without the grant gets `403 action_not_allowed`.
3. **Feature gate** — the channel's space must have the `attachments` feature enabled; otherwise `422 attachments.disabled`.
4. **Hand off** to `AttachmentService::uploadToChannel()`, which validates and stores, then return `AttachmentResource` with `201`.

No Eloquent calls and no storage logic live in the controller.

### `AttachmentService::uploadToChannel()` — MIME → type, validation, storage

```php
public function uploadToChannel(ChannelId $channel, UploadedFile $file, ?string $space = null, ?Actor $actor = null): Attachment
```

The deprecated host adapter `upload(Channel)` delegates here. The actor is required. The method commits a staging row before any bytes are written, then stores the file and marks the row validated. It does four things:

**1. Infer the type from the file bytes.** The client-declared type is never trusted. `finfo` reads the real path; a missing path becomes `application/octet-stream`. A client `image/*` type whose bytes are not an image is rejected as `attachment_mime_spoofed`:

| MIME prefix | `MediaKind` |
|-------------|------------------|
| `image/*` | `image` |
| `video/*` | `video` |
| `audio/*` | `voice` |
| anything else | `document` |

::: warning Four media kinds
`MediaKind` is exactly `image`, `document`, `voice`, `video`. Note `audio/*` maps to **`voice`** (not "audio"), and there is no separate generic `file` case — non-media uploads become `document`.
:::

**2. Assert the type is allowed.** Against the space's `attachments.allowed_types` list. An empty list (the default) allows all types. A disallowed type throws `MessageRejectedException` → `422 message_rejected` with reason `attachment_type_not_allowed`.

**3. Assert the size is within the limit.** Against the per-type byte ceiling from `attachments.max_size`, falling back to the `default` key. An absent per-type limit falls back to the configured default; only the explicit unsafe-unbounded setting removes the bound. An oversized file throws `AttachmentTooLargeException` → `413 attachments.too_large`, carrying both the limit and the actual size in the body.

**4. Store the binary** under a per-space, per-channel prefix plus a random 192-bit suffix independent of the row id:

```
chatom/{space-segment}/{channel-key}/{random-suffix}
```

The default space uses `default`; every other segment is the hexadecimal encoding of the exact space id, so case and punctuation cannot create collisions. Existing stored keys stay valid. Display names are capped at 255 characters. A send accepts at most 100 distinct attachment tokens; type must be a known media kind and `size_bytes` a JSON integer. Finalization preserves the send-list order so `attachmentIndex` keeps identifying the intended file.

The client file name is metadata (`name`) and is not a path segment. The returned model is rendered by `AttachmentResource`. Width, height, duration and waveform stay in `meta` when a probe supplies them.

::: tip Same rules as the send pipeline
The type/size checks here mirror the `ValidateAttachments` send-pipe — same config keys (`attachments.allowed_types`, `attachments.max_size`), same exceptions and error codes. That is the contract that makes the upload→send round trip safe: a validated upload won't be re-rejected for type or size when you send. See [Message pipeline](/advanced/extending#custom-send-pipeline-pipes).
:::

### Attaching to a message send

The upload response is the exact shape you put into `attachments[]` on the message-send request. `SendMessageRequest` validates each entry:

| Field | Rule |
|-------|------|
| `attachments` | optional array, at most 100 entries |
| `attachments.*.type` | required, a known `MediaKind` value from the mapping above |
| `attachments.*.url` | required, canonical staging token, distinct within the send |
| `attachments.*.size_bytes` | required, JSON integer, `min:0` |
| `attachments.*.name` | optional, nullable string, at most 255 characters |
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
| `flysystem` (default) | `FlysystemStorageDriver` | Writes to the configured disk via Laravel's `Storage` (Flysystem). `store()` appends a UUID with no extension. `uploadToChannel()` passes the staging id as the final segment. The client name is never used for the path. Returns `disk->url(...)`. `temporaryUrl()` signs a URL on disks that support it and degrades to the plain URL on those that don't (e.g. the local driver). |
| `null` | `NullStorageDriver` | Fail-fast placeholder: `store()` throws `StorageDriverUnavailableException` rather than persist a phantom locator. `delete()` is a no-op (`false`); `temporaryUrl()` is identity pass-through. |

The active driver is `chatom.drivers.storage` (env `CHATOM_STORAGE`, default `flysystem`), overridable per space via `driver('storage', '<name>')`. The Flysystem disk is `chatom-attachments.disk` (env `CHATOM_ATTACHMENTS_DISK`), falling back to the application's default disk when unset — so the same code targets local, S3, or any Flysystem adapter.

### Attachment configuration

```php
// config/chatom.php — the driver name only
'drivers' => [
    'storage' => env('CHATOM_STORAGE', 'flysystem'), // flysystem|null
],

// config/chatom-attachments.php — limits are not keys of config/chatom.php
'disk' => env('CHATOM_ATTACHMENTS_DISK'), // null = app default disk
'allowed_types' => [],                    // empty = allow all MediaKind values
'max_size' => [
    'default' => 25 * 1024 * 1024,        // 25 MB; per-type keys override
],
```

Per-type overrides use the `MediaKind` value as the key, e.g.:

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

## See also

- [Drivers reference](/reference/drivers) — full StorageDriver contract and registration
- [Spaces](/concepts/spaces) — per-space features, drivers and settings
- [Message pipeline](/advanced/extending#custom-send-pipeline-pipes) — where `ValidateAttachments` runs on send
- [REST API reference](/reference/rest-api) — the complete route surface and error-code mapping
