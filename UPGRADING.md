# Upgrading

## 1.0.0-rc.1 (unreleased)

### Hybrid message delivery

- `message.created` and `message.updated` events may carry two new optional fields: `content` (the canonical message document) and `partial` (`true` when `content`, then `body`, were dropped to fit the byte budget). Existing consumers keep working because both fields are additive; consumers that validate payloads strictly must allow them.
- New `GET /messages/{message}` (`chatom.messages.show`) returns the same resource and `viewer_state` as a history element, with the history read authorization (non-members get the `not_a_member` problem+json, pending, hidden and deleted messages are `404`). Clients that hand-write REST calls can use it to complete a `partial` event; `ChatomClient` gains `messages.get(messageId, options)` and `ChatomChat` hydrates automatically. Extension documents are hydrated for companion resources and viewer projection; plain text documents are rendered without an extra read. Responses after disconnect are ignored, and an authoritative 404 removes the stale placeholder.
- New config file `config/chatom-broadcasting.php` (`max_payload_bytes`, default `8192`, range `1024`–`1048576`, env `CHATOM_BROADCAST_MAX_PAYLOAD_BYTES`); publishing it is optional. Hosts that raised broker limits (Reverb `REVERB_APP_MAX_MESSAGE_SIZE` and `REVERB_MAX_REQUEST_SIZE`) can raise the budget with them. An envelope above the budget with nothing left to drop is still published and logged as `chatom.broadcasting.payload_over_budget`.
- A custom SDK client that applies `message.created` without a document should request `GET /messages/{message}` for it, as `ChatomChat` now does.

### History cursors are signed-only

History endpoints (`cursor` query parameter) accept only the opaque value returned in `meta.next_cursor` / `meta.prev_cursor`. A raw Laravel cursor, a cursor issued for another list, or a tampered value now returns `422` `application/problem+json` with `errors[].pointer = "#/cursor"`; previously a raw cursor was accepted and could fail with a server error. Clients must echo the cursor strings from the previous response unchanged; the bundled TypeScript client already does.

Forum topic, flag-queue and search feeds previously returned raw Laravel cursors; they now return the same signed, list-scoped cursor, so persisted forum `next_cursor` values from an older build stop working. Custom resources that serve a cursor-paginated list should `use Chatom\Http\Resources\Concerns\CollectsCursorPages` (moved from `Chatom\Http\Internal\Resources\Concerns`) so their collections are signed.

### Attachment storage key

`chatom_attachments.storage_key` now holds the disk-relative key
(`chatom/<space>/<channel>/<id>`) that upload passes to `AddressableStorageDriver::storeAt()`,
not the public url. The `url` of a finalized attachment is still the driver's public
address, so the REST and client wire format does not change. The built-in Flysystem
driver still accepts a url locator, but only when it round-trips: the key taken from
exactly one safe `chatom/…` suffix must produce that same url on the configured disk.
Bases containing one or more `chatom/` segments are supported; the resolver checks
all segment boundaries and refuses foreign, unsafe or ambiguous locators.

Custom `StorageDriver` implementations must accept the persisted key in `delete()` and
`temporaryUrl()` (the value given to `storeAt()`, or the value returned by `store()`),
and `locator()` must stay the public address of a key. No data migration ships: rows
written before this change keep working through the url round-trip check.

### Attachment uploads and voice-message probing

Uploads now require `SendMessage` through the public Authorizer in both HTTP and
direct PHP entry points. A view-only or muted member receives `action_not_allowed`
(HTTP 403) before staging or storing bytes.

Voice probing accepts regular audio files only inside PHP’s upload temporary
directory or the system temporary directory, rejects symlinks, and defaults to a
25 MiB input limit (`chatom-voice-message.probe.max_bytes`). Direct PHP integrations
using permanent file paths must stage an upload in a permitted temporary directory.
Storage deletion and URL generation reject locators outside the `chatom/` namespace.
Run `chatom:doctor` to check both media binaries and signed attachment URLs.

### Webhook private egress profiles

Webhook egress denies the complete NAT64 prefixes `64:ff9b::/96` and
`64:ff9b:1::/48`, and the 6to4 prefix `2002::/16`, even when the embedded IPv4
is public. These translation prefixes cannot be granted by a profile; use direct
IPv4 or native IPv6 destinations.

The V2 webhook schema step adds nullable `egress_profile` and drops
`allow_private_network`. Existing private-network grants are discarded: every endpoint
becomes public-only until a configured profile is assigned. V1 steps remain unchanged.
Run `chatom:schema:sync` and forward migrations for every space after updating.
Rollback restores a false boolean on every endpoint; it does not restore prior grants.

Define `chatom-webhooks.egress.profiles` with explicit private CIDRs and optional exact
hosts, retain `trusted_global` plus a finite scope allowlist on the endpoint, then run
`php artisan chatom:webhooks:egress-profile ENDPOINT_ID PROFILE --space=default`.
Use `--clear` to return to public-only. Each assignment is audited and increments the
destination revision, suppressing deliveries queued under the old revision. The removed
`allowPrivateNetwork` argument and `allow_private_network` update key no longer grant
private egress. See [Private egress profiles](docs/realtime/webhooks.md#private-egress-profiles).

### Schema baseline V1 (from any 0.x install)

The 1.0 line replaces every earlier migration with the schema baseline V1. There is
no in-place upgrade from `0.1.0` or `0.5.0` databases.

1. Install 1.0 into a new database. The previous migration files are gone: core ships
   ten default-space files, attachments one, webhooks three and poll two, all named
   `<timestamp>_chatom_default_*`. Forum and every non-default space get their thin
   migrations from `php artisan chatom:schema:sync`.
2. Run `php artisan chatom:install` (or `chatom:schema:sync` followed by `migrate`).
   `chatom:schema:status` lists the steps per space; `chatom:schema:doctor` checks the
   live tables against them. See [Schema lifecycle](docs/advanced/schema.md).
3. Move data from a 0.x database with your own export and import. Chatom does not ship
   a 0.x → V1 data migration.
4. Choose the id strategy, table prefix and table map before the first migration. They are
   recorded per space; changing them later is rejected as definition drift.
5. Publish configuration again (`chatom-config` and `chatom-<package>-config` tags). Model
   maps now list only the models you replace; the built-in models are not named in your
   configuration.
6. After every package update, run `php artisan optimize` (or `chatom:optimize`). A
   cache written by other package versions is ignored and recompiled on each boot until you do.

### Wire contracts and TypeScript clients

Realtime and webhook JSON bodies now use CloudEvents 1.0: `event` becomes
`type` (`chatom.message.created`), `event_id` becomes `id`, `occurred_at` becomes
`time`, `space` becomes `chatomspace`, and ordering fields become
`chatomrevision` / `chatomposition`. `dataschema` identifies the event data major
version, independently of entity revision. Realtime listeners must subscribe to
the CloudEvents type; private viewer channels use `chatom.user.<type>:<id>`. There are no legacy aliases or parallel publications.

Event data actor roles (`sender`, `reactor`, `member`, `reader`, `actor`,
`created_by`, `pinned_by`) contain `{type, id}`. Envelope `chatomactor` contains
`type:id`; `chatomorigin` is derived server-side as `human`, `agent`, or `system`.
System events omit `chatomactor`. Set `chatom.wire.app_id` to a stable lowercase
application slug to keep the source URI stable when renaming the host app.

Plugins must declare an event family's `owner` as their manifest id, prefix its
wire key with that id, and ship `resources/contracts/events/<wire-key>.json` in
their Composer package. Core owns the generic extension family, including poll
updates; plugin-specific families belong to the registering package. Event data
schemas are open to additive consumer fields; producer tests remain strict.
The unused `message.sending` registry entry is removed. Presence transitions now
publish `chatom.presence.changed` to the actor's active channel presence audiences.
REST actor resources now use the same typed identities: messages expose `sender`,
members `member`, reactions `reactor`, and pins an object `pinned_by`. Replace reads
of primitive actor fields with the corresponding `{type, id}` role and compare both
parts of the identity. Message history and recovery add optional nullable
`sender_kind` (`human`, `agent`, or `null`). It identifies the author category;
`chatomorigin` identifies the acting actor. Do not infer either category from a
provider alias. Missing or retired author providers remain readable with a null
category, and older producers may omit `sender_kind`.

Webhook receivers must replace `X-Chatom-*` delivery/signature headers with
`webhook-id`, `webhook-timestamp`, and `webhook-signature`. The body content type
is `application/cloudevents+json; charset=utf-8`. Signatures are Standard Webhooks
v1 (`v1,<base64>`), over `{id}.{timestamp}.{raw-body}` with the decoded signing key.
Provision `whsec_` secrets whose base64 remainder decodes to 24–64 bytes; arbitrary
old secret strings are rejected. Omitted secrets generate a random 32-byte key.
Verify raw bytes using a Standard Webhooks reference library before deduplicating
`webhook-id`; current and previous signatures coexist during rotation grace.
`chatom-delivery-id`, `chatom-endpoint-revision`, and `chatom-key-version` are
informational unsigned headers. See [Webhooks](docs/realtime/webhooks.md).

HTTP failures on registered `chatom.*` routes now use `application/problem+json`:
`{type, title, status, detail, code, instance, errors?}`, with code-specific optional
extra fields such as `reason`. Replace wire `error` reads with `code` and `message`
reads with `detail`. Validation `errors` changes from Laravel's field map to an array
of `{pointer, detail}` entries; dotted fields become `#/a/0/b` JSON Pointers.
This also covers framework authentication, authorization, validation, missing-resource,
method and throttling errors on package routes, independently of Accept or mount prefix.

TypeScript wire types are generated from the owning schemas and re-exported through
the existing package entry points. Rebuild consumers against those exported types;
do not maintain a second hand-written envelope or resource definition. The public
`ChatomApiError.error` and `message` properties remain available and map from problem
`code` and `detail`; its validation map is keyed by pointer. Echo uses `listenToAll`
when available and otherwise the generated list of known types. Unknown received CE
types are recorded without advancing channel position; malformed frames are reported.

CloudEvents `id` is opaque. A shared fact keeps the same ID in its outbox and realtime publication; distinct actor transitions and poll votes have distinct IDs. Node `data.version` is its schema version and is not published as `chatomrevision` without an actual resource revision.

Deduplicate publications by `(source, id)` and optimistic message echoes by
`client_message_id`. Follow `chatomposition` gaps with snapshot recovery. Additive wire
fields keep the same `type` and `dataschema`; breaking event representations use a new
`.v<N>` type and schema identifier. The current release has no dual-publish switch;
one must accompany the first v2 while retaining old publication through 1.x. See
[Wire versioning](docs/reference/wire-versioning.md) and the generated
[OpenAPI](docs/reference/contracts/openapi.json) / [AsyncAPI](docs/reference/contracts/asyncapi.json) contracts.

### Counter correction

Member REST resources and recovery members no longer expose `unread_count`, and `MemberView` no longer takes `unreadCount`. Read exact unread through the reads endpoints or the viewer-specific `viewer.read` event. The SDK stores those values in `store.state.unreadCounts[channelId][actorKey]`; member roster data is not an unread source. A member read event only advances the watermark and never assumes that a partial read leaves zero unread.

Message REST resources and recovery messages no longer expose `reply_count`, and `MessageView` no longer takes `replyCount`. The new `2026_10_07_000001_drop_reply_count` schema step removes the unmaintained message column in each space; run the normal schema sync/migrate workflow. Compute application thread counts explicitly when needed. Released V1 migrations remain unchanged. The internal member counter remains available to the existing unread repair projection.

## 0.5.0 candidate (historical)

Tagged as `v0.5.0`, without a Packagist/npm publication. Superseded by the 1.0 baseline above; kept for the frozen
`dist/p12.1` archives named in `findings/P12/candidate-manifest.md`.

1. Install the same `0.5.0` generation for every package you enable. Mixed `0.5.0` engine with `0.1.0` forum is rejected.
2. Run forward migrations. Do not use `migrate:down()` as a restore.
3. Rehearse restore with `php artisan chatom:restore-rehearse --database=<disposable>`. The command refuses the space's live connection. It does not cut production over.
4. `chatom:doctor` expects `chatom_attachments` only after `axiomasoft/chatom-attachments` is installed, or after the space sets `attachments` on. Core alone does not require that table.
5. `chatom:redrive` is on the delivery package, not the engine zip. A core-only app will not register it.
6. Rollback of the extraction is not established. Recovery is forward migrate plus a disposable restore inventory.

## Earlier notes

Version-anchored package extraction and naming retain live in the docs:

- [P09 naming](docs/upgrade/p09-naming.md) — spellings that stay (`ChannelMember`,
  `axiomasoft/chatom`, `axiomasoft/chatom-forum`).
- Forum connection and attachment staging notes:
  [p08-forum-connection](docs/upgrade/p08-forum-connection.md),
  [p08-attachment-staging](docs/upgrade/p08-attachment-staging.md).

These notes apply to 0.x only. `migrate:down()` is never a restore.

Release notes and git tags are not this file.
