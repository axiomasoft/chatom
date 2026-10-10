---
title: Paginate history
description: Page through channel history, pins and other lists with signed cursors, and handle a rejected cursor.
---

# Paginate history

<!-- source: packages/core/src/Http/Resources/Concerns/CollectsCursorPages.php, packages/core/src/Http/Resources/CursorResourceCollection.php, packages/core/src/Messages/Data/MessageHistory.php, packages/core/src/Support/Data/Page.php, packages/core/config/chatom.php -->

Every list in chatom is paginated with **cursors**, never with offsets. A cursor is stable while new messages arrive and costs the same on page one and page one thousand. History is ordered newest first.

## PHP

`history()` returns a `Page` with `items` and `nextCursor`:

```php class=illustrative
use Chatom\Facades\Chatom;
use Chatom\Messages\Data\MessageHistory;

$cursor = null;

do {
    $page = Chatom::messages()->history(new MessageHistory(
        channel: $channel->id,
        cursor: $cursor,
        limit: 50,
    ));

    foreach ($page->items as $message) {
        // newest first
    }

    $cursor = $page->nextCursor;
} while ($page->hasMore());
```

## REST

```bash
# first page
curl 'https://app.test/api/v1/chatom/channels/{channel}/messages?limit=50' \
  -H 'Authorization: Bearer <token>'

# older messages: pass meta.next_cursor back as cursor
curl 'https://app.test/api/v1/chatom/channels/{channel}/messages?cursor=<next_cursor>' \
  -H 'Authorization: Bearer <token>'
```

The response carries `data`, `links` and `meta`. Use these fields of `meta`:

| Field | Meaning |
| --- | --- |
| `next_cursor` | Pass as `cursor` for the next page. `null` means there is none. |
| `prev_cursor` | The cursor for the opposite direction, `null` at the start. |
| `cursor` | The same value as `next_cursor`. |
| `per_page` | The page size that was applied. |

Follow a non-null `next_cursor` even when a page is shorter than `limit`; stop only when it is `null`.

::: warning Do not follow `links.next` / `links.prev` in 1.0.0-rc.1
The `links` URLs carry Laravel's raw cursor, which chatom refuses with `422` (`#/cursor`). Page with `meta.next_cursor` and `meta.prev_cursor` only.
:::

## Rules for cursors

- **Treat a cursor as opaque.** Store it and send it back unchanged. Do not parse it, build one or reuse it on another list.
- **Cursors are signed and scoped to the list** they came from. A raw Laravel cursor, an edited one, or one from another list is refused with `422` `application/problem+json`, and `errors[].pointer` is `#/cursor`. Restart from the first page when you see it.
- **`limit`** defaults to `chatom.pagination.default_limit` (50). Over REST, a value outside `1..chatom.pagination.max_limit` (100 by default) is rejected with a `validation_failed` error. The PHP API clamps a larger value to the maximum instead.

The same parameters and response shape apply to the channel list, pins and the mentions inbox. Search, unread counts and presence lists are not paginated this way.

## Build a paginated list in a plugin

A plugin that serves a cursor-paginated resource list uses the `Chatom\Http\Resources\Concerns\CollectsCursorPages` trait on its resource, so its cursors are signed by the same code path as core:

```php class=illustrative
use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Illuminate\Http\Resources\Json\JsonResource;

final class TopicResource extends JsonResource
{
    use CollectsCursorPages;
}
```

Return `TopicResource::collection($paginator)` from the controller. An unsigned list would be rejected by clients that follow the contract. See the [REST wire contract](/reference/rest-wire#success-bodies-and-pagination).

## Keeping a live view in sync

History is for loading. For new messages after the first load, use realtime events and the recovery snapshot instead of polling page one; see [Retry and reconnect](/guides/retry-and-reconnect).
