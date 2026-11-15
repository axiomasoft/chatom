---
title: REST API reference
description: The complete HTTP surface over the chatom chat domain — auth, every endpoint, request/response shapes, the error contract and cursor pagination.
outline: [2, 3]
---

# REST API reference

chatom ships a complete, headless REST surface over the chat domain: thin controllers, Laravel `FormRequest` validation, `JsonResource` responses and a single domain-exception → HTTP-status mapping. Every route runs the configured base middleware (default `api`) plus `chatom.user`, which resolves the acting [Actor](/concepts/members-and-grants) and `401`s when it cannot.

This page documents every **core** route, grouped by domain, plus authentication, the error contract and cursor pagination. Behaviour beyond the wire — grants per channel type, the send pipeline, broadcasting — lives in the [Concepts](/concepts/channels-and-messages) and [Realtime](/packages/core/broadcasting) sections. The presence, typing and search routes are core routes that load only when `chatom.route.endpoints` lists their group (see [Core adapters](/packages/core/)). Companion packages add their own surface under the same prefix and auth — see [Forum package endpoints](#forum-package-endpoints) below.

## Base URL & route names

All routes are registered under a configurable prefix and a shared `chatom.` name prefix.

| Setting | Config key | Default |
| --- | --- | --- |
| URL prefix | `chatom.route.prefix` (`CHATOM_ROUTE_PREFIX`) | `api/v1/chatom` |
| Base middleware | `chatom.route.middleware` | `['api']` |
| Auth middleware | appended automatically | `chatom.user` |
| Route-name prefix | fixed | `chatom.` |

So `POST channels` resolves to `POST /api/v1/chatom/channels`, route name `chatom.channels.store`. Build URLs with `route('chatom.channels.store')` rather than hardcoding the prefix.

::: tip Content type
Write endpoints accept JSON bodies (`Content-Type: application/json`); the attachment-upload endpoint accepts `multipart/form-data`. Success responses use `application/json`; errors on registered `chatom.*` routes use `application/problem+json` regardless of the mount prefix or `Accept` header (see [the error contract](#error-contract)).
:::

## Authentication

chatom never owns authentication. The `chatom.user` middleware ([`ResolveChatomUser`](https://github.com/axiomasoft/chatom)) resolves the acting `Actor` for every protected route, stashes it in the `chatom_user` request attribute and hands it to the controllers. If no actor can be resolved, the request is rejected with `401`.

### How the actor is resolved

Resolution goes through a `ActorProvider`:

```php
interface ActorProvider
{
    public function type(): string;
    public function kind(): ActorKind;
    public function resolveMany(array $ids): array;
    public function recognizes(Actor $actor): bool;
    public function fromRequest(Request $request): ?Actor;
}
```

- **Default — `EloquentUserProvider`.** When `chatom.actors.providers` is empty, the `user` provider uses the guard's authenticated actor and resolves ids through `chatom.actors.user_model`.
- **Custom providers.** Register one `ActorProvider` class per stable type in `chatom.actors.providers`. Types may reuse the same id without colliding.

::: warning `X-Chatom-Actor` is not built in
There is **no** built-in `X-Chatom-Actor` header. It is a convention used by a *custom* `ActorProvider` (chatom's own test suite ships one that reads `X-Chatom-Actor`). To act as a given actor, wire a resolver that maps your transport's identity to a `Actor`. The examples on this page assume such a resolver and use `X-Chatom-Actor` purely for illustration.
:::

```php
// config/chatom.php — point chatom at your resolver
'actors' => [
    'providers' => [\App\Chat\HeaderActorProvider::class],
    'user_model' => \App\Models\User::class,
    'default_type' => 'user',
],
```

```php
// A minimal header-based resolver
final class HeaderActorProvider implements \Chatom\Actors\Contracts\ActorProvider
{
    public function type(): string { return 'user'; }
    public function kind(): \Chatom\Actors\Enums\ActorKind { return \Chatom\Actors\Enums\ActorKind::Human; }
    public function resolveMany(array $ids): array { /* id => Actor */ }
    public function recognizes(\Chatom\Actors\Contracts\Actor $actor): bool { return $actor instanceof \App\Models\User; }

    public function fromRequest(\Illuminate\Http\Request $request): ?\Chatom\Actors\Contracts\Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return $id ? \App\Models\User::find($id) : null;
    }
}
```

### The 401 response

When the resolver returns anything that is not a `Actor`, the middleware short-circuits before the controller runs:

```http
HTTP/1.1 401 Unauthorized
Content-Type: application/problem+json
```

```json
{
  "type": "urn:chatom:problem:unauthenticated",
  "title": "Unauthorized",
  "status": 401,
  "detail": "No chatom actor could be resolved for this request.",
  "code": "unauthenticated",
  "instance": "/api/v1/chatom/channels"
}
```

### Authorization (grants)

Once authenticated, each endpoint applies its own authorization, expressed through the space's channel/message policies (`SpacePolicyResolver`) and, for writes that pass through services, the channel-type grant matrix:

- **`view` (membership).** Most channel-scoped reads and ephemeral writes only require the actor to be able to *view* the channel — i.e. to be a member. A channel the actor cannot view answers `404 channel_not_found`, the same body as a missing channel. A message the actor cannot view answers `404 message_not_found`. A member who can view the channel but lacks the action grant still gets `403`.
- **Action grants.** Mutations check a specific grant (update/delete channel, add/remove member, edit/delete message, pin, react). A member lacking the grant gets `403 action_not_allowed` (or `403 reaction_not_allowed` for reactions). The grant matrix is defined per [channel type](/concepts/channels-and-messages); a [space](/concepts/spaces) may override policies.

The per-endpoint **Auth** column below names the check the access layer performs.

## Channels

### List channels

Cursor-paginated channels the actor belongs to.

| | |
| --- | --- |
| **Method / path** | `GET channels` |
| **Route name** | `chatom.channels.index` |
| **Auth** | authenticated actor (results scoped to the actor's memberships) |

**Query parameters**

| Param | Type | Notes |
| --- | --- | --- |
| `type` | string | Filter by channel type. |
| `space` | string | Space selector (default space when omitted). |
| `include_archived` | bool | Include archived channels (default `false`). |
| `cursor` | string | Cursor pagination — see [Pagination](#cursor-pagination). |
| `limit` | int | Page size, capped at `chatom.pagination.max_limit` (100); default `chatom.pagination.default_limit` (50). |

**Response** `200` — a cursor-paginated collection of [Channel resources](#channel-resource).

### Create channel

| | |
| --- | --- |
| **Method / path** | `POST channels` |
| **Route name** | `chatom.channels.store` |
| **Auth** | authenticated actor (becomes the channel `Owner`) |

**Body** (`CreateChannelRequest`)

| Field | Rules | Notes |
| --- | --- | --- |
| `type` | `required, string` | Key into the channel-type registry. Unknown type → `422 invalid_channel_type`. |
| `name` | `sometimes, nullable, string, max:255` | |
| `space` | `sometimes, nullable, string` | |
| `members` | `sometimes, array` of `{type, id}` | Initial members besides the creator, as ActorRefs (`type` is a lowercase actor type alias, `id` 1..64 bytes). |
| `member_ids` | `sometimes, array` of `string` | Shorthand for `members` of the default actor type `user`. |
| `settings` | `sometimes, array` | Overrides on the channel-type definition. |
| `extra_data` | `sometimes, array` | JSONB escape hatch. |

The creator is the **resolved actor**, never a body field — it cannot be spoofed.

**Response** `201` — a [Channel resource](#channel-resource).

```bash
curl -X POST https://app.test/api/v1/chatom/channels \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H 'X-Chatom-Actor: 42' \
  -d '{"type":"messaging","name":"Launch","member_ids":["7","9"]}'
```

### Show channel

| | |
| --- | --- |
| **Method / path** | `GET channels/{channel}` |
| **Route name** | `chatom.channels.show` |
| **Auth** | `view` (membership) — non-member → `404 channel_not_found` |

**Response** `200` — a [Channel resource](#channel-resource). Unknown id → `404 channel_not_found`.

### Update channel

| | |
| --- | --- |
| **Method / path** | `PATCH channels/{channel}` |
| **Route name** | `chatom.channels.update` |
| **Auth** | `update` grant → `403 action_not_allowed` on denial |

**Body** (`UpdateChannelRequest`) — only presentation attributes are mutable; `type`/`id`/ownership are not editable here.

| Field | Rules |
| --- | --- |
| `name` | `sometimes, nullable, string, max:255` |
| `settings` | `sometimes, array` |
| `extra_data` | `sometimes, array` |
| `revision` | `required, integer, min:1` — the `revision` of the [Channel resource](#channel-resource); a stale value is `412 stale_revision`. |

**Response** `200` — the updated [Channel resource](#channel-resource).

### Delete channel

| | |
| --- | --- |
| **Method / path** | `DELETE channels/{channel}` |
| **Route name** | `chatom.channels.destroy` |
| **Auth** | `delete` grant → `403 action_not_allowed` on denial |

**Body:** `{ "revision": 1 }`. Soft-deletes the channel. A stale revision returns `412 stale_revision`; a later HTTP delete of the tombstone returns `404 channel_not_found`. **Response** `204 No Content`.

### Archive / unarchive channel

| | |
| --- | --- |
| **Method / path** | `POST channels/{channel}/archive` · `POST channels/{channel}/unarchive` |
| **Route name** | `chatom.channels.archive` · `chatom.channels.unarchive` |
| **Auth** | `delete` grant → `403 action_not_allowed` on denial |

**Body:** `{ "revision": 1 }`. A stale revision returns `412 stale_revision`, so repeating a request with the same revision fails once the first one succeeded. Archiving hides the channel from listings and makes it read-only: sends, edits, reactions and pins return `409 channel_archived` until it is unarchived. Reading, read receipts and message deletion still work. There is no public freeze operation (`frozen` is set only on direct channels). **Response** `200` — the [Channel resource](#channel-resource) with `archived_at` set (archive) or cleared (unarchive).

## Members

### Add member

| | |
| --- | --- |
| **Method / path** | `POST channels/{channel}/members` |
| **Route name** | `chatom.channels.members.store` |
| **Auth** | `addMember` grant → `403 action_not_allowed` on denial |

**Body** (`AddMemberRequest`)

| Field | Rules | Notes |
| --- | --- | --- |
| `member` | `required_without:user_id`, `{type, id}` | The target actor as an `ActorRef`. Exclusive with `user_id`. |
| `user_id` | `required_without:member, string` | Shorthand for `member: {"type": "user", "id": user_id}` — the default actor type. |
| `role` | `sometimes`, `MemberRole` enum | `owner` · `moderator` · `member` · `guest`. Defaults to `member`. |

**Response** `201` — a [Member resource](#member-resource).

### Remove member

| | |
| --- | --- |
| **Method / path** | `DELETE channels/{channel}/members/{member}` — `{member}` is `type:id` (the canonical `ActorRef` string); a bare id is the shorthand of the default actor type `user` |
| **Route name** | `chatom.channels.members.destroy` |
| **Auth** | `removeMember` grant → `403 action_not_allowed` on denial |

`{member}` is the target actor identifier. **Response** `204 No Content`.

## Messages

### List messages (history)

Cursor-paginated channel history, newest-first.

| | |
| --- | --- |
| **Method / path** | `GET channels/{channel}/messages` |
| **Route name** | `chatom.messages.index` |
| **Auth** | `view` (membership) → `404 channel_not_found` |

**Query parameters** — `cursor`, `limit` (see [Pagination](#cursor-pagination)).

**Response** `200` — a cursor-paginated collection of [Message resources](#message-resource).

### Get a message

One message, for example to complete a realtime event that arrived with `partial: true` (see [Event wire contract](/reference/events-wire#message-delivery-content-and-partial)).

| | |
| --- | --- |
| **Method / path** | `GET messages/{message}` |
| **Route name** | `chatom.messages.show` |
| **Auth** | a message the actor cannot view, including a hidden channel, pending, hidden and deleted messages → `404 message_not_found` |

**Response** `200` — the same [Message resource](#message-resource) and `viewer_state` as a history element, with an `ETag` revision tag.

### Send message

| | |
| --- | --- |
| **Method / path** | `POST channels/{channel}/messages` |
| **Route name** | `chatom.messages.store` |
| **Auth** | `view` (membership) at the access layer; send-grant, rate-limit, content and attachment checks run inside the [send pipeline](/concepts/channels-and-messages) |

**Body** (`SendMessageRequest`)

| Field | Rules | Notes |
| --- | --- | --- |
| `content` | `required_without_all:body,…`, `nullable, array` | A [message document](/concepts/documents-and-nodes) (`schemaVersion`, `type: doc`, `content`). Carries mention and extension nodes. Size-limited by `chatom.limits`. |
| `body` | `required_without_all:content,…`, `nullable, string` | Plain text, stored as a one-paragraph document. Either `content`, `body` or a field contributed by a package (`attachments`) is required. |
| `type` | `sometimes`, `MessageType` enum | `regular` · `system` · `ephemeral` · `error` · `deleted`. Defaults to `regular`. |
| `reply_to_id` | `sometimes, nullable, string` | |
| `parent_id` | `sometimes, nullable, string` | Thread root. |
| `client_message_id` | `sometimes, nullable, string` | Idempotency / echo correlation. |
| `silent` | `sometimes, boolean` | Suppresses notifications / unread bump. |
| `extra_data` | `sometimes, array` | |

Unknown fields are rejected with `422 validation_failed`. Mentions are `mention` nodes inside `content`; plain `@name` text is not parsed (see [Mentions](/concepts/reactions-pins-mentions#mentions)).

With `axiomasoft/chatom-attachments` installed, the body also accepts `attachments`:

| Field | Rules | Notes |
| --- | --- | --- |
| `attachments` | `sometimes, array, max:100` | Each item references an already-uploaded binary (see [Attachments](#attachments)). |
| `attachments.*.type` | `required, string` | `MediaKind`: `image` · `document` · `voice` · `video`. |
| `attachments.*.url` | `required, string` | The url returned by the upload endpoint. |
| `attachments.*.size_bytes` | `required, integer, min:0` | |
| `attachments.*.name` | `sometimes, nullable, string` | |
| `attachments.*.meta` | `sometimes, array` | width/height/duration/etc. |

The channel and sender come from the route and the resolved actor, never the body.

**Response** `201` — a [Message resource](#message-resource).

Pipeline-driven failures map to status codes: a vetoed/filtered message → `422 message_rejected`, slow-mode → `429 rate_limit_exceeded` (with `Retry-After`), a disallowed/oversized attachment → `422 attachments.disabled` / `413 attachments.too_large`. See the [exception table](#exception-status-table).

```bash
curl -X POST https://app.test/api/v1/chatom/channels/01J.../messages \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H 'X-Chatom-Actor: 42' \
  -d '{"body":"Hi team","client_message_id":"c-1001"}'
```

### Edit message

| | |
| --- | --- |
| **Method / path** | `PATCH messages/{message}` |
| **Route name** | `chatom.messages.update` |
| **Auth** | `update` (own message + edit grant) → `403 action_not_allowed` on denial |

**Body** (`EditMessageRequest`)

| Field | Rules | Notes |
| --- | --- | --- |
| `content` | `required_without:body, nullable, array` | The new message document. |
| `body` | `required_without:content, nullable, string` | Plain text, stored as a one-paragraph document. |
| `extra_data` | `sometimes, nullable, array` | `null` / absent leaves it untouched. |
| `revision` | `required, integer, min:1` | The `revision` of the [Message resource](#message-resource) being edited; a stale value is `412 stale_revision`. |

**Response** `200` — the [Message resource](#message-resource), with `edited_at` stamped. Unknown id → `404 message_not_found`.

### Delete message

| | |
| --- | --- |
| **Method / path** | `DELETE messages/{message}` |
| **Route name** | `chatom.messages.destroy` |
| **Auth** | `delete` (own vs any-message grant) → `403 action_not_allowed` on denial |

**Query / body**

| Param | Type | Notes |
| --- | --- | --- |
| `scope` | `DeleteScope` | `self` or `everyone`; defaults to `self`. Core stores a content-free tombstone for both scopes. |
| `revision` | integer | Required expected message revision (`min:1`). |

Soft-deletes the message. **Response** `204 No Content`.

### Recover a channel

| | |
| --- | --- |
| **Method / path** | `GET channels/{channel}/recovery` |
| **Route name** | `chatom.channels.recovery` |
| **Auth** | answers `200` with `disposition: clear` when the channel is missing or the actor may not view it |

**Query parameters** — `checkpoint` (from a previous answer), `limit`, `space`.

**Response** `200` — a bounded snapshot with `disposition` (`replace` or `clear`), the latest messages, a new
`checkpoint` and a `history_cursor` for older messages. See [Retry and reconnect](/guides/retry-and-reconnect#the-recovery-endpoint).

### Extension node action

| | |
| --- | --- |
| **Method / path** | `POST messages/{message}/nodes/{instance}/actions` · `POST messages/{message}/nodes/{instance}/actions/replay` |
| **Route name** | `chatom.nodes.actions` · `chatom.nodes.actions.replay` |
| **Auth** | message view plus the `InteractWithExtension` grant → `404 message_not_found` / `403 action_not_allowed` |

**Body** (`ExtensionActionRequest`)

| Field | Rules | Notes |
| --- | --- | --- |
| `action_id` | `required, string, max:64` | An action the node's handler declares, for example `vote` for a poll. |
| `value` | `nullable` | Action input, validated by the handler. |
| `idempotency_key` | `required, string, max:128` | A retry with the same key returns the committed result and does not run the handler again. |

**Response** `200` — `{ "data": <actor projection>, "event_id": "..." }`. The replay route takes the same body and
returns the projection of an action that already committed; it never runs a new action. See
[Polls](/packages/poll/#voting) for a worked example.

## Reactions

### Add reaction

| | |
| --- | --- |
| **Method / path** | `POST messages/{message}/reactions` |
| **Route name** | `chatom.reactions.store` |
| **Auth** | enforced by the service (membership + flag + grant) → `403 reaction_not_allowed` on denial |

**Body** (`AddReactionRequest`)

| Field | Rules |
| --- | --- |
| `emoji` | `required, string, max:64` |

Idempotent: re-adding the same emoji returns the existing reaction without firing a duplicate event.

**Response** `201` — a [Reaction resource](#reaction-resource). Unknown message → `404 message_not_found`.

### Remove reaction

| | |
| --- | --- |
| **Method / path** | `DELETE messages/{message}/reactions` |
| **Route name** | `chatom.reactions.destroy` |
| **Auth** | enforced by the service |

**Body** — same `emoji` field as add. Idempotent. **Response** `204 No Content`.

## Pins

### Pin message

| | |
| --- | --- |
| **Method / path** | `POST messages/{message}/pin` |
| **Route name** | `chatom.pins.store` |
| **Auth** | enforced by the service (membership + `PinMessage` grant) → `403 action_not_allowed` for a member without the grant |

Idempotent. **Response** `201` — a [Pin resource](#pin-resource). Unknown message → `404 message_not_found`.

### Unpin message

| | |
| --- | --- |
| **Method / path** | `DELETE messages/{message}/pin` |
| **Route name** | `chatom.pins.destroy` |
| **Auth** | enforced by the service |

Idempotent. **Response** `204 No Content`.

### List pins

| | |
| --- | --- |
| **Method / path** | `GET channels/{channel}/pins` |
| **Route name** | `chatom.channels.pins` |
| **Auth** | `view` (membership) → `404 channel_not_found` |

**Query parameters** — `cursor`, `limit`.

**Response** `200` — a cursor-paginated collection of [Pin resources](#pin-resource), each with the pinned `message` eager-loaded.

## Mentions

### Mentions inbox

The acting actor's own mentions across channels, newest-first.

| | |
| --- | --- |
| **Method / path** | `GET mentions` |
| **Route name** | `chatom.mentions.index` |
| **Auth** | authenticated actor (the inbox is scoped to the actor — no extra grant) |

**Query parameters** — `space`, `cursor`, `limit`.

**Response** `200` — a cursor-paginated collection of [Mention resources](#mention-resource), each with the mentioning `message` eager-loaded.

## Attachments

### Upload attachment

Upload a binary, then reference the returned metadata inside `attachments[]` when [sending a message](#send-message).

| | |
| --- | --- |
| **Method / path** | `POST channels/{channel}/attachments` |
| **Route name** | `chatom.channels.attachments` |
| **Auth** | `SendMessage`; a non-member → `404 channel_not_found`; a member without the grant → `403 action_not_allowed`; the space's `attachments` feature must be on |

**Body** — `multipart/form-data` (`UploadAttachmentRequest`)

| Field | Rules | Notes |
| --- | --- | --- |
| `file` | `required, file` | A `max:` kilobyte rule is derived from `chatom-attachments.max_size.default` (a cheap ceiling). |

The authoritative, space-aware and per-type type/size check runs in `AttachmentService` after upload: a disallowed type or an oversized file → `413 attachments.too_large`; when the space has attachments turned off → `422 attachments.disabled`.

**Response** `201` — an [Attachment resource](#attachment-resource). Echo its shape into `attachments[]` to attach it to a message.

```bash
curl -X POST https://app.test/api/v1/chatom/channels/01J.../attachments \
  -H 'Accept: application/json' -H 'X-Chatom-Actor: 42' \
  -F 'file=@/path/to/photo.jpg'
```

## Search

### Search messages in a channel

| | |
| --- | --- |
| **Method / path** | `GET channels/{channel}/search` |
| **Route name** | `chatom.channels.search` |
| **Auth** | `view` (membership) → `404 channel_not_found` |

**Query parameters**

| Param | Type | Notes |
| --- | --- | --- |
| `q` | string | The search term. Absent/empty yields an empty result set. |
| `limit` | int | Capped at `chatom.pagination.max_limit`. |

Runs the configured [search driver](/reference/drivers). **Response** `200` — a collection of [Message resources](#message-resource) (hits, not cursor-paginated).

## Reads (read receipts)

chatom uses a per-member read **cursor** (not per-message receipts).

### Mark read

| | |
| --- | --- |
| **Method / path** | `POST channels/{channel}/read` |
| **Route name** | `chatom.reads.store` |
| **Auth** | `view` (membership) → `404 channel_not_found` |

**Body** (`MarkReadRequest`)

| Field | Rules | Notes |
| --- | --- | --- |
| `up_to` | `sometimes, nullable, string` | Advance the cursor to this message id. Absent → the channel's latest message. |

**Response** `200` — a plain JSON object:

```json
{ "channel_id": "01J...", "unread_count": 0 }
```

### Unread count

| | |
| --- | --- |
| **Method / path** | `GET channels/{channel}/unread` |
| **Route name** | `chatom.reads.unread` |
| **Auth** | `view` (membership) → `404 channel_not_found` |

**Response** `200`:

```json
{ "channel_id": "01J...", "unread_count": 12 }
```

## Typing (ephemeral)

Typing state is ephemeral (a TTL key in the presence store) and broadcast over the configured driver; nothing is persisted.

### Start / stop typing

| | |
| --- | --- |
| **Method / path** | `POST channels/{channel}/typing/start` · `POST channels/{channel}/typing/stop` |
| **Route name** | `chatom.typing.start` · `chatom.typing.stop` |
| **Auth** | `view` (membership) → `404 channel_not_found` |

**Response** `204 No Content`.

## Presence (ephemeral)

### Heartbeat

Refresh the acting actor's online TTL (refreshed every `chatom.presence.heartbeat_ttl` seconds, default 30).

| | |
| --- | --- |
| **Method / path** | `POST presence/heartbeat` |
| **Route name** | `chatom.presence.heartbeat` |
| **Auth** | authenticated actor |

**Response** `204 No Content`.

### Online in channel

| | |
| --- | --- |
| **Method / path** | `GET channels/{channel}/online` |
| **Route name** | `chatom.presence.online` |
| **Auth** | `view` (membership) → `404 channel_not_found` |

**Response** `200` — the ids of members currently online:

```json
{ "channel_id": "01J...", "online": ["42", "7"] }
```

## Forum package endpoints {#forum-package-endpoints}

The optional [forum module](/packages/forum/) mounts a Q&A surface under the **same** prefix, base middleware and `chatom.user` resolver as core, with the route-name prefix `chatom.forum.`. Full request/response shapes and semantics live on the [Forum feature page](/packages/forum/); the surface at a glance:

| Method / path | Route name | Auth |
| --- | --- | --- |
| `GET forum/categories` | `chatom.forum.categories.index` | authenticated actor |
| `GET forum/tags` | `chatom.forum.tags.index` | authenticated actor |
| `POST forum/topics` | `chatom.forum.topics.store` | `CreateTopic` grant |
| `GET forum/topics` | `chatom.forum.topics.index` | authenticated actor |
| `GET forum/topics/{slug}` | `chatom.forum.topics.show` | `view` (membership) |
| `POST forum/topics/{slug}/accept` | `chatom.forum.topics.accept` | `AcceptAnswer` grant |
| `POST forum/messages/{id}/vote` | `chatom.forum.messages.vote` | membership + `InteractWithExtension` grant |
| `POST forum/messages/{id}/flag` | `chatom.forum.messages.flag` | topic member |
| `POST forum/messages/{id}/hide` | `chatom.forum.messages.hide` | `DeleteAnyMessage` grant |
| `POST forum/messages/{id}/restore` | `chatom.forum.messages.restore` | `DeleteAnyMessage` grant |
| `GET forum/topics/{slug}/flags` | `chatom.forum.topics.flags` | `DeleteAnyMessage` grant |
| `POST forum/flags/{id}/resolve` | `chatom.forum.flags.resolve` | `DeleteAnyMessage` grant |
| `POST forum/topics/{slug}/read` | `chatom.forum.topics.read` | topic member |
| `GET forum/subscriptions` | `chatom.forum.subscriptions.index` | authenticated actor |
| `POST forum/subscriptions` | `chatom.forum.subscriptions.store` | authenticated actor |
| `PUT forum/subscriptions` | `chatom.forum.subscriptions.update` | authenticated actor |
| `DELETE forum/subscriptions` | `chatom.forum.subscriptions.destroy` | authenticated actor |
| `GET forum/search` | `chatom.forum.search` | authenticated actor |

The forum reuses the core [error contract](#error-contract). A denied grant is `403 action_not_allowed`, an unknown topic slug `404 channel_not_found`, a belonging/validation failure `422`. Topic list and search cursors match the core shape, but an omitted `limit` is 20, then capped at `max_limit`, not the core default of 50.
Both `hide` and `restore` require a JSON `revision` integer from the current message.

## Resource shapes

`thread_root_id` is the top-level message of the thread of a reply (`null` outside a thread). The `code` of an error is a core code or a module code (`attachments.too_large`, `forum.space_misconfigured`): core codes are in `json-schema/error-code` of core, the module codes in the same schema of their package, and `docs/reference/contracts/error-codes.json` is the composed index.

Resources serialize immutable read projections. Timestamps are ISO-8601 strings (or `null`). Actor roles use `{ "type": "user", "id": "42" }` references; actor types can reuse the same id. See [REST wire contract](/reference/rest-wire) for schemas, response headers, revision checks, and recovery.

### Channel resource

```json
{
  "id": "01J...",
  "type": "messaging",
  "name": "Launch",
  "title": null,
  "frozen": false,
  "revision": 1,
  "member_count": 3,
  "settings": { },
  "extra_data": { },
  "last_message_at": "2026-06-30T10:11:12+00:00",
  "archived_at": null,
  "locked_at": null,
  "created_at": "2026-06-01T09:00:00+00:00",
  "updated_at": "2026-06-30T10:11:12+00:00"
}
```

### Member resource

```json
{
  "channel_id": "01J...",
  "member": { "type": "user", "id": "7" },
  "role": "member",
  "notifications": true,
  "joined_at": "2026-06-01T09:00:00+00:00",
  "left_at": null,
  "muted_until": null,
  "last_read_at": "2026-06-30T10:00:00+00:00",
  "last_read_message_id": "01J..."
}
```

### Message resource

```json
{
  "id": "01J...",
  "channel_id": "01J...",
  "sender": { "type": "user", "id": "42" },
  "sender_kind": "human",
  "type": "regular",
  "status": "sent",
  "content": { "schemaVersion": 1, "type": "doc", "content": [{ "type": "paragraph", "content": [{ "type": "text", "text": "Hi team" }] }] },
  "attachments": [],
  "nodes": [],
  "position": 1,
  "revision": 1,
  "body": "Hi team",
  "silent": false,
  "reply_to_id": null,
  "parent_id": null,
  "thread_root_id": null,
  "reaction_summary": { "👍": 2 },
  "client_message_id": "c-1001",
  "extra_data": { },
  "edited_at": null,
  "created_at": "2026-06-30T10:11:12+00:00",
  "updated_at": "2026-06-30T10:11:12+00:00",
  "viewer_state": null,
  "extra": null
}
```

`extra` is `null` unless a package adds fields to the representation (the forum package does, for accepted answers and votes). `viewer_state` is `null` unless the read path computed a per-viewer overlay for the acting viewer (own reactions, a read bit, edit/delete capabilities, per-extension state) — see [Per-viewer projection](/concepts/per-viewer-projection).

### Reaction resource

```json
{ "id": "01J...", "message_id": "01J...", "reactor": { "type": "user", "id": "42" }, "emoji": "👍", "created_at": "2026-06-30T10:12:00+00:00" }
```

### Pin resource

```json
{
  "id": "01J...",
  "channel_id": "01J...",
  "message_id": "01J...",
  "message": { },
  "pinned_by": { "type": "user", "id": "42" },
  "pinned_at": "2026-06-30T10:13:00+00:00"
}
```

`message` is present only when eager-loaded (list reads); a bare pin write omits it.

### Mention resource

```json
{
  "id": "01J...",
  "message_id": "01J...",
  "message": { },
  "created_at": "2026-06-30T10:11:12+00:00"
}
```

### Attachment resource

```json
{
  "type": "image",
  "url": "https://cdn.example/abc.jpg",
  "size_bytes": 84211,
  "name": "photo.jpg",
  "meta": { "width": 1280, "height": 720 }
}
```

## Error contract

Registered Chatom routes return RFC 9457 Problem Details with `Content-Type: application/problem+json`. Consumers branch on the stable `code` and HTTP status; `detail` is for people.

```json
{
  "type": "urn:chatom:problem:channel_not_found",
  "title": "Not Found",
  "status": 404,
  "detail": "Unknown chatom channel [01J...].",
  "code": "channel_not_found",
  "instance": "/api/v1/chatom/channels/01J..."
}
```

The renderer recognizes registered `chatom.*` routes even at a custom prefix and regardless of `Accept`. It also recognizes method mismatches on registered paths. Foreign Laravel routes keep their own renderer. Validation is a `422 validation_failed` problem with an `errors` array of `{ "pointer": "#/body", "detail": "The body field is required." }` entries. Server errors hide internal details when `app.debug` is disabled. See [REST wire contract](/reference/rest-wire) for the complete contract.

### Exception → status table {#exception-status-table}

Exceptions declare a transport-neutral category and `errorCode()`; HTTP status follows that category. Codes need not equal the exception class name.

| Exception | Status | `code` | When |
| --- | --- | --- | --- |
| `ChannelNotFoundException` | `404` | `channel_not_found` | Unknown / inaccessible channel id. |
| `MessageNotFoundException` | `404` | `message_not_found` | Unknown message id. |
| `NotAMemberException` | `403` | `not_a_member` | Membership / `view` denial. |
| `ActionNotAllowedException` | `403` | `action_not_allowed` | Member lacks the action grant. |
| `ReactionNotAllowedException` | `403` | `reaction_not_allowed` | Reaction not permitted. |
| `RateLimitExceededException` | `429` | `rate_limit_exceeded` | Slow-mode / rate cap. Adds a `Retry-After` header (seconds). |
| `AttachmentTooLargeException` | `413` | `attachments.too_large` | File exceeds the per-type size limit. |
| `MessageRejectedException` | `422` | `message_rejected` | Vetoed or content-filtered in the send pipeline. |
| `AttachmentsDisabledException` | `422` | `attachments.disabled` | Space has attachments turned off. |
| `InvalidChannelTypeException` | `422` | `invalid_channel_type` | Unknown channel type on create. |
| `DirectChannelsUnsupportedException` | `422` | `direct_channels_unsupported` | Direct channels not supported here. |
| `InvalidCommandException` | `422` | `invalid_command` | Command or query constructor invariant. |
| `UnknownEventException` | `422` | `unknown_event` | Unknown event wire key. |
| `MediaProbeUnavailableException` | `503` | `voice_message.probe_unavailable` | Voice duration probe unavailable. |
| `ForumSpaceMisconfiguredException` | `500` | `forum.space_misconfigured` | Invalid forum storage configuration. |
| other `ChatomException` | category mapping | declared `errorCode()` string | Each exception carries its own identity and transport-neutral category. |

Plus the auth short-circuit (not a `ChatomException`, emitted by the middleware):

| Condition | Status | `code` |
| --- | --- | --- |
| No actor resolved | `401` | `unauthenticated` |

A `429` carries `Retry-After`:

```http
HTTP/1.1 429 Too Many Requests
Retry-After: 30
Content-Type: application/problem+json

{ "type": "urn:chatom:problem:rate_limit_exceeded", "title": "Too Many Requests", "status": 429, "detail": "Rate limit exceeded, retry after 30s.", "code": "rate_limit_exceeded", "instance": "/api/v1/chatom/channels/01J.../messages" }
```

## Cursor pagination {#cursor-pagination}

List endpoints (`channels.index`, `messages.index`, `channels.pins`, `mentions.index`) use Laravel **cursor** pagination — opaque, stable under inserts, and efficient at scale (no `OFFSET`). They accept the same two parameters:

| Param | Type | Notes |
| --- | --- | --- |
| `cursor` | string | The opaque cursor from a previous page's `meta.next_cursor`. Omit for the first page. |
| `limit` | int | Page size. Capped at `chatom.pagination.max_limit` (default 100); defaults to `chatom.pagination.default_limit` (50). |

The response is a standard Laravel cursor-paginated resource collection — `data`, `links` and `meta`:

```json
{
  "data": [ { } ],
  "links": {
    "first": null,
    "last": null,
    "prev": "https://app.test/api/v1/chatom/channels?cursor=...",
    "next": "https://app.test/api/v1/chatom/channels?cursor=eyJ..."
  },
  "meta": {
    "path": "https://app.test/api/v1/chatom/channels",
    "per_page": 50,
    "next_cursor": "eyJ...",
    "prev_cursor": null
  }
}
```

To page forward, pass `meta.next_cursor` back as `cursor`. A `null` `next_cursor` marks the last page. History (`messages.index`) and pins/mentions are ordered newest-first. `meta` also repeats the applied value as `cursor`.

::: tip Non-paginated lists
`channels.search` returns a flat collection of message hits (driver-limited by `limit`), and `presence.online` / `reads.unread` return plain JSON objects — none of these use cursor pagination.
:::

## See also

- [Channels & messages](/concepts/channels-and-messages) — the domain model and the send pipeline behind these endpoints.
- [Members, roles & grants](/concepts/members-and-grants) — `Actor`, roles and the grant matrix the **Auth** columns reference.
- [Spaces](/concepts/spaces) — per-space tables, features, policies and drivers selected via the `space` parameter.
- [Drivers reference](/reference/drivers) — the search, storage and presence drivers behind search/attachments/presence.
- [Events & console commands](/reference/events-and-commands) — the domain events these mutations emit.
