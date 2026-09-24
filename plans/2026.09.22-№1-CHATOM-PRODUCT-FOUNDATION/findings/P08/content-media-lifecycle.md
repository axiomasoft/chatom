# P08.3 content and media lifecycle

D23 window for the live `url` / `type` / `size` attachment body, and the
checks that close the public-blob gap.

## Deprecation window

| Surface | Until this item | After this item |
|:--|:--|:--|
| HTTP upload `201` | Public disk `url` plus client MIME, no row | Row in `validated` or `failed`. Response `url` is the row id, not a disk URL. `state` is present. Bytes sit on a generated key with no client filename. |
| HTTP/PHP send of `{type,url,size}` | Inserts a finalized row from the client body | Still accepted when `url` is not a `validated` row id (migration window for in-process `AttachmentData`). A `url` that is a `validated` id finalizes that row and only then exposes `storage_key`. |
| Already-stored message rows | No `state` column | Forward migration adds `state` default `finalized`, plus `storage_key` and actor columns. Published `2024_01_01_000005` is not rewritten. |
| Public read | Any stored url | `AttachmentResource` emits the disk locator only when `state` is `finalized`. |

No new size or retention number. Probe timeout stays the voice package's existing 15s. Receipts are not pruned.

## Purge

`MessageService::purge` deletes blobs only when no webhook delivery for that
`message_id` is `pending` or `leased`. `suppressed` does not block. A blocked
purge throws `attachment_purge_blocked` and leaves the message. `delivered`
and `dead` do not block; deleting the blob does not unsend those attempts.

## Content

Write allowlist, unknown-node read round-trip, and `http` / `https` / `mailto`
stay in `DocumentValidator`. Vue `UnknownNode` and `LinkNode` render through
text interpolation and drop non-allowlisted hrefs. Mass assignment on
`Attachment` is the fillable list; origin, role, and sender are not columns.
