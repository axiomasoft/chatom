# P01.5 cross-surface contract matrix

Maps the P01 operation census onto the caller API, the implementer seam, HTTP, events, and the TypeScript clients. This file owns the mapping and the public deltas. It does not own the outcome algebra, the glossary, ordering, or delivery tiers.

Owning semantics stay in `findings/P01/operation-contract.md`, `findings/P01/idempotency-replay.md`, `findings/P01/ordering-read-recovery.md`, `findings/P01/delivery-visibility.md`, `findings/P01/product-language.md`, and `findings/P01/domain-boundary.md`. Wire bytes that already exist stay in `docs/reference/rest-wire.md` and `docs/reference/events-wire.md` until P07 proves a change. No serializer, OpenAPI document, or client type is the source of truth.

Evidence: `RAG:—` Q-P01-025, Q-P01-026, Q-P01-027, Q-P01-028, Q-P01-029, Q-P01-031, Q-P01-032; `foundation.md` F09–F14 and UX01–UX07; `findings/P00/compatibility-mode.md` (`migration/deprecation`); `findings/P00/public-surface-inventory.md`; `findings/P00/promise-drift.md`. Repository reads below are static. They are not runtime proof. N02, N04, N08, and N10 stay `confirmed-static`.

Compatibility mode for every delta in this file is `migration/deprecation` (`findings/P00/compatibility-mode.md`). Classes used below: `additive` (new optional surface), `behavioural` (same name, different outcome), `migration/deprecation` (incompatible change needs a window), `breaking` (incompatible now). A missing route is not removed by this item. A documented target that the code does not meet is a delta, not an implemented fix.

## Surface ownership

| ID | Surface | Who calls it | Source-of-truth candidate | Not canonical |
|:--|:--|:--|:--|:--|
| `SURF-OWN-CALLER` | PHP caller | A consumer application | `Chatom\Facades\Chatom` proxies that docs and code agree on: channels, messages, reactions, read receipts, panel, panels | Concrete service classes, repositories, Eloquent models (`docs/reference/public-surface.md`) |
| `SURF-OWN-IMPL` | PHP implementer | A companion or host integration | Contracts, config, panel providers, channel types, policies, drivers, send-pipeline anchors, extension registration (`docs/reference/extension-points.md`) | Replacing `MessageService` or calling a repository to skip the pipeline |
| `SURF-OWN-HTTP` | HTTP JSON | Any HTTP client, including the TS SDK | Route name plus relative path, `{data, meta}` success envelope, declared `error` envelope (`PS-ROUTES-CORE`, `PS-CURSOR`, `PS-ERRORS`, `docs/reference/rest-wire.md`) | Mount prefix, human `message`, exception FQCN |
| `SURF-OWN-EVENT` | Events | Broadcast and webhook consumers | Existing envelope `event`, `event_id`, `version`, `occurred_at`, `panel`, `actor_id`, `origin`, `data` (`PS-ENVELOPE`, `docs/reference/events-wire.md`) | PHP event class name, CloudEvents |
| `SURF-OWN-TS` | TypeScript | App UI | `@chatom/client` for core families; `@chatom/forum` for forum families | A generated duplicate of PHP resources; local store as a second authority |

`PD-FACADE-LIST`: the facade docblock proxies `typing()` and `presence()` and does not proxy `pins()`, while `docs/reference/public-surface.md` says the opposite about typing, presence, and pins. Both observations stand. This item does not drop or add a proxy. P07.1 classifies keep, rename, or drop under the P00 mode. Until then a reader must not treat the doc or the docblock as already reconciled.

## Audiences

| ID | Audience | What it may contain | What it must not contain |
|:--|:--|:--|:--|
| `SURF-AUD-HTTP` | Current Viewer on HTTP and PHP return | The projection that Viewer may see now (D09) | Another viewer's private read mark or ballot |
| `SURF-AUD-SHARED` | Shared event `data` | The committed fact common to every authorized recipient | Viewer-only fields (`voted`, private unread, moderation note) |
| `SURF-AUD-VIEWER` | `viewer.read`, `viewer.extension_state` | One viewer's projection | A webhook body. Webhooks have no viewer |
| `SURF-AUD-INTEG` | Trusted integration endpoint | The scope P06.4 names | The viewer's membership as if it were that audience (D12) |

One HTTP resource class is not the shared-event serializer. That rejection is the D15 constraint below, not an accepted D15 record.

## Identifier roles

These fields stay distinct. Reusing one as another is a semantic break even when the JSON type is `string`.

| ID | Role | Identity | Not this field |
|:--|:--|:--|:--|
| `SURF-ID-OP` | Operation id | D08 scope: storage boundary, Actor, operation, target, client key | Entity id, event id, cursor |
| `SURF-ID-ENTITY` | Entity id | JSON string. Channel, message, and actor ids (`PS-CURSOR` data rule, Q-P01-032) | A JSON number, a counter, a revision |
| `SURF-ID-REV` | Entity revision | The precondition D14 reads for edit, delete, channel update, archive, role, forum hide/restore | History tuple, read mark, seek cursor, event `version` |
| `SURF-ID-EVENT` | Event id | `event_id`. Dedup of one domain fact across broadcast and webhook | A second mutation, a delivery attempt id |
| `SURF-ID-SCHEMA` | Event schema version | Envelope `version` for that event key's `data` | Entity revision, extension schema version |
| `SURF-ID-EXT` | Extension schema version | The registered definition's schema generation (D05, D15 constraint) | Instance state revision, message revision |
| `SURF-ID-SEEK` | History seek cursor | Opaque `meta.cursor` for one channel, sort, and filter (D10) | Read watermark, recovery checkpoint, sync cursor |
| `SURF-ID-READ` | Private read mark | One Viewer, one channel, forward only | A public receipt, `message.delivered` |
| `SURF-ID-RECOVERY` | Recovery checkpoint | Scoped snapshot generation for one Viewer | The seek cursor the client last echoed |
| `SURF-ID-DELIVERY` | Delivery intent | Event id × destination, only when durable delivery is enabled (D11) | Acceptance of the command, exactly-once fan-out |

`client_message_id` on send is the client key inside `SURF-ID-OP` for `message.send`. It is not `SURF-ID-ENTITY`. A send with no client key is a new message, not a retry.

## Outcomes and errors

Transport-neutral outcomes stay the P01.3 tags: `created`, `replayed`, `unchanged`, `unauthorized`, `invalid_intent`, `capability_absent`, `frozen`, `unknown_action`, `not_found`, `conflict`, `fingerprint_mismatch`, `stale_revision`, `fingerprint_version`, `in_flight`.

| ID | Layer | Rule | Current observation | Class |
|:--|:--|:--|:--|:--|
| `SURF-ERR-PRODUCT` | Product code | Branching uses the codes above, or a declared wire code that P07 maps onto them. Never an exception class name. Human `message` is not a branch | `ChatomServiceProvider::errorCode` still snake-cases `class_basename` (`PS-ERRORS`) | `behavioural` defect. D13 rejects it. P07.3 replaces the derivation. The envelope stays |
| `SURF-ERR-HTTP` | HTTP `error` | One body `{error, message, reason?, errors?}`. The documented registry in `docs/reference/rest-wire.md` is the vocabulary to keep. Adding a code is `additive`. Renaming one is `breaking` | Docs say codes are frozen literals. The renderer derives them. Both are true until P07 | `migration/deprecation` if a derived string and the documented literal differ. No second body |
| `SURF-ERR-STD` | External formats | RFC 9457 and CloudEvents are not required | S17 and S20 are discovery (`research/sources.md`). Not adopted | Adopting either as a second required form is `breaking` under the P00 mode |
| `SURF-ERR-OAS` | Description | OpenAPI 3.1 may describe the kept contract after a toolchain check | S19 is a reference version, not "latest", and not a generator in this tree (`PS-SNAPSHOT`, `PD-SNAPSHOT`) | `none` until P07.1. Not proven |

HTTP status numbers, including 412 versus 409, are P07.3. This matrix does not assign them. F09's hint is input to that item, not a result of this one.

## Family matrix

`none` means that surface does not expose the family. It is justified in the gap column. Implementer tokens: `registry`, `pipeline`, `policy`, `extension`, `driver`, `companion`, or `none`.

Caller PHP names are the methods a consumer reaches. Where the facade docblock and `docs/reference/public-surface.md` disagree, the cell says so (`PD-FACADE-LIST`).

| ID | Family | Caller PHP | Implementer | HTTP | Event on `created` only | TypeScript | Gap |
|:--|:--|:--|:--|:--|:--|:--|:--|
| `SURF-FAM-01` | `channel.create` | `ChannelService::create` via `channels()` | `registry` | `POST channels` `chatom.channels.store` | `channel.created` | `@chatom/client` `channels.create` | none |
| `SURF-FAM-02` | `channel.direct` | `ChannelService::direct` | `registry` | `none` | `channel.created` only when a row is created; no second key | `none` on `@chatom/client` | No dedicated route. `channels.store` is not this family. A later route is `additive` |
| `SURF-FAM-03` | `channel.update` | `ChannelService::update` | `policy` | `PATCH channels/{channel}` `chatom.channels.update` | `channel.updated` | `channels.update` | Expected revision is absent on the current body (D14). Not last-write-wins |
| `SURF-FAM-04` | `channel.archive` / `unarchive` | `archive`, `unarchive` | `policy` | `POST .../archive`, `POST .../unarchive` | `channel.archived`, `channel.unarchived` | `archive`, `unarchive` | Action paths stay (D13). Revision required |
| `SURF-FAM-05` | `channel.delete` | `delete` | `policy` | `DELETE channels/{channel}` `chatom.channels.destroy` | `none` | `channels.delete` returns `void` | No `channel.deleted` key in `events-wire.md`. Adding one is `additive`. Client `void` versus a tombstone body is `SURF-DELTA-03` |
| `SURF-FAM-06` | `membership.add` | `addMember` | `policy` | `POST channels/{channel}/members` | `member.added` | `addMember` | Natural key `(channel, actor)`. Same role is `unchanged` |
| `SURF-FAM-07` | `membership.remove` | `removeMember` | `policy` | `DELETE .../members/{member}` | `member.removed` | `removeMember` | Repeat is `unchanged` |
| `SURF-FAM-08` | `membership.role` | `updateRole` | `policy` | `none` | `member.role_changed` is documented | `none` on `@chatom/client` | HTTP and TS `none`: no route. Event key exists in the doc. A route is `additive`. Revision required |
| `SURF-FAM-09` | `membership.mute` / `unmute` | `mute`, `unmute` | `policy` | `none` | `none` | `none` | PHP caller only. `message_rejected` reason `muted` is not this command. A route and event key are `additive` |
| `SURF-FAM-10` | `message.send` | `MessageService::send` via `messages()` | `pipeline`. Not a replacement `send` | `POST channels/{channel}/messages` `chatom.messages.store` | `message.created` | `messages.send` | `client_message_id` is `SURF-ID-OP`. Children and delivery intent only on `created` |
| `SURF-FAM-11` | `message.edit` | `edit` | `pipeline` | `PATCH messages/{message}` `chatom.messages.update` | `message.updated` | `messages.edit` | `EditMessageInput` is `body` plus `extra_data`. No revision field. D14. P07.3 adds the precondition. Not a route rename |
| `SURF-FAM-12` | `message.delete` | `delete` | `policy` | `DELETE messages/{message}` with `scope` | `message.deleted` | `messages.delete` | Scope stays `self` or everyone. Revision required. See `SURF-DELTA-03` for `204` versus a body |
| `SURF-FAM-13` | `read.mark` | `ReadReceiptService::markRead` | `none` for a swap seam. Policy still authorizes | `POST channels/{channel}/read` | `message.read` shared; `viewer.read` private | `reads.mark` | Two audiences. The mark is not the seek cursor (D10) |
| `SURF-FAM-14` | `reaction.add` / `remove` | `ReactionService` via `reactions()` | `policy` | `POST` / `DELETE messages/{message}/reactions` | `reaction.added` / `reaction.removed` | `reactions.add` / `remove` | Natural key `(message, actor, emoji)`. Summary in the event is recomputed, not a client increment |
| `SURF-FAM-15` | `pin.pin` / `unpin` | `PinService` exists. Facade docblock does not proxy it. Public-surface doc says `pins()` | `policy` | `POST` / `DELETE messages/{message}/pin` | `message.pinned` / `message.unpinned` | `pins.pin` / `unpin` | `PD-FACADE-LIST`. HTTP and TS expose the family. PHP facade exposure is unclassified until P07.1 |
| `SURF-FAM-16` | `extension.act` | `none` on the facade. `ExtensionActionService` is internal | `extension` | `POST messages/{message}/extensions/{instance}/actions` | `extension.updated` shared; `viewer.extension_state` private | `@chatom/client` `extensions.action` | Poll `vote` is this family, not `forum.vote`. `idempotencyKey` is `SURF-ID-OP` |
| `SURF-FAM-17` | `forum.vote` | `none` on the core facade | `companion` | `POST forum/messages/{id}/vote` `chatom.forum` route file | `none` in the core event table | `none` on `@chatom/client`. `@chatom/forum` `vote(messageId, value)` | Desired ballot `up`, `down`, or `clear`. Current PHP action and the Vue helper clear on a repeated value. That is not this contract (`operation-contract.md`). P08 changes it. `behavioural` |
| `SURF-FAM-18` | `forum.hide` / `restore` | `none` on the core facade | `companion` | `POST .../hide`, `POST .../restore` | `none` in the core event table | `@chatom/forum` `hide`, `restore` | Message id is the identity (D04). Revision required. Already-hidden is `unchanged`, not a second audit row. P08 aligns the action |
| `SURF-FAM-19` | `channel.find` / `query` | `find`, `query` | `none` | `GET channels/{channel}`, `GET channels` | `none` | `channels.get`, `channels.list` | Queries have no receipt and emit no fact. Disclosure rule applies |
| `SURF-FAM-20` | `message.history` | `history` | `none` | `GET channels/{channel}/messages` | `none` | `messages.list` | `meta.cursor` is `SURF-ID-SEEK` only |
| `SURF-FAM-21` | `read.unread` | `unreadCount`, `totalUnread` | `none` | `GET channels/{channel}/unread` | `none` | `reads.unread` | Private to the Actor. Not a public receipt |
| `SURF-FAM-22` | `read.by` | `readBy` | `none` | `none` | `none` | `none` | PHP caller only. A list of other readers is not implied by `message.read`. A later route is `additive` and must not publish another viewer's private mark |
| `SURF-FAM-23` | `reaction.summary` | `summary` | `none` | `none` as its own route | `none` as its own key. Summary rides `reaction.*` | `none` as its own method. Counts ride the message | The summary is a projection of the rows, not a second write |
| `SURF-FAM-24` | `pin.list` | `pinsFor` | `none` | `GET channels/{channel}/pins` | `none` | `pins.list` | Seek cursor for that list only |
| `SURF-FAM-25` | `mention.inbox` | `MentionService::forActor` | `none` | `GET mentions` | `none` | `mentions.inbox` | The Actor's own inbox. No cross-actor inbox |
| `SURF-FAM-26` | `search` | `SearchService::search` | `driver` | `GET channels/{channel}/search` | `none` | `channels.search` | `capability_absent` when search is disabled. Not a core-only dependency (UX01) |
| `SURF-FAM-27` | `presence.read` / `typing.read` | `onlineInChannel`, `typingIn`. Facade proxies the services; the public-surface doc says they are not core | `driver` | `GET .../online`. No typing-read route | `presence.changed`, `typing.started`, `typing.stopped` are ephemeral notices, not query results | `presence.online`. Typing is local store from events | `PD-FACADE-LIST`. Ephemeral. Not a D08 completion (D11) |
| `SURF-FAM-28` | `typing.start` / `stop` | `TypingService` | `driver` | `POST .../typing/start`, `POST .../typing/stop` | `typing.started`, `typing.stopped` | `typing.start`, `typing.stop` | Loss is allowed. No durable intent |
| `SURF-FAM-29` | `presence.heartbeat` | `PresenceService::heartbeat` | `driver` | `POST presence/heartbeat` | `presence.changed` may follow. It is not acceptance | `presence.heartbeat` | Ephemeral. Core-only UX01 does not require it |
| `SURF-FAM-30` | `attachment.upload` | `AttachmentService::upload` is not a facade proxy | `driver` | `POST channels/{channel}/attachments` | `none` | `attachments.upload` | Staging only. The message commit is `SURF-FAM-10`. Orphan cleanup is P08 |

Forum topic create, accepted answer, and categories are companion commands on channel and message ids (D04). They are not new core entities. Their HTTP routes live in `packages/forum/routes/api.php`. Their TS methods live on `@chatom/forum`. Core surfaces are `none` for those commands, justified by D01: forum is not an L0 dependency.

## Public deltas

Each row cites the P00 inventory or drift id and the compatibility mode.

| ID | Delta | P00 cite | Mode | Disposition |
|:--|:--|:--|:--|:--|
| `SURF-DELTA-01` | Facade list versus `PinService` / typing / presence | `PS-SERVICES`, `PD-FACADE-LIST` | `migration/deprecation` | Do not drop or add a proxy here. P07.1 classifies. Q-P01-031 |
| `SURF-DELTA-02` | Error code derived from the exception base name | `PS-ERRORS` | `behavioural` until P07.3 declares literals; a rename of a string clients already branch on is `breaking` | D13. Keep one envelope. No RFC 9457 body |
| `SURF-DELTA-03` | Delete documented as a tombstone body; `@chatom/client` `messages.delete` returns `void` and its comment says `204` | `PS-ROUTES-CORE`, `PS-CURSOR`; `docs/reference/rest-wire.md` envelope section | `behavioural` | P07.3 chooses the status and body. This item does not change the route |
| `SURF-DELTA-04` | Edit and the other D14 families have no expected revision on HTTP or TS | `PS-CONTRACTS` data objects; Q-P01-027 | `behavioural` | D14. Missing revision becomes `invalid_intent`. Not silent overwrite |
| `SURF-DELTA-05` | Client merge `{...existing, ...message}` plus null-filled `message.created` | N08 in `delivery-visibility.md`. Not a P00 inventory row of its own; the wire field list is `PS-ENVELOPE` | `behavioural` | Stays `confirmed-static`. P07.5. A thin event must not null a snapshot field |
| `SURF-DELTA-06` | API snapshot gate described, not present | `PS-SNAPSHOT`, `PD-SNAPSHOT`, C02, CH-302 | `none` in this item | Spec exists. Gate is P02.4. Q-P01-029. OpenAPI is not that gate |
| `SURF-DELTA-07` | `MessageStatus` includes `delivered` and `read` | `PS-ENUMS` | `behavioural` if read as a delivery receipt | `message.delivered` is reserved and not emitted (`events-wire.md`). D11. Not exactly-once |
| `SURF-DELTA-08` | `SendMessageInput.attachments` carries `url`, `type`, and `size_bytes` | `docs/reference/rest-wire.md` media section; `PS-DTOS` | `breaking` to reject them without a window | Canon: send references an attachment id from `SURF-FAM-30`. P08/P07 prove the body. This item does not change the type |
| `SURF-DELTA-09` | Forum vote toggles when the same value is sent again | Companion surface, not a core `PS-*` row. Operation contract already rejects it | `behavioural` | P08. Desired state. Repeat is `unchanged` |
| `SURF-DELTA-10` | `channel.direct`, `membership.role`, `membership.mute`, `read.by` have no HTTP route | `PS-ROUTES-CORE` | `additive` to add; `breaking` to pretend `channels.store` is direct | Explicit `none` above. No path invented here |

## D15 downstream question

D15 is not accepted in this item. The matrix constrains it.

| Field | Value |
|:--|:--|
| ID | `SURF-D15` |
| Question | May one HTTP resource class serialize the shared broadcast, and may an extension schema version stand in for the entity revision or the event `version`? |
| Constrained default | No. Shared event `data` and the Viewer projection are different audiences (`SURF-AUD-SHARED`, `SURF-AUD-VIEWER`). Extension schema version is `SURF-ID-EXT`, not `SURF-ID-REV` or `SURF-ID-SCHEMA`. Handwritten versus generated TypeScript waits on a toolchain drift check |
| Acceptance | P07.4 shows a shared payload that omits viewer-only fields, a separate viewer projection, and a late event that does not restore a revoked body. P08.1 shows companion content using the same split. P07.1 records the TS generation choice only after the drift check passes or explicitly keeps the handwritten client |
| Owner | P07.4, P08.1, P07.1 |
| Not proven | OpenAPI, RFC 9457, CloudEvents, a generated SDK, a status table |

## What this item does not choose

No route or symbol rename. No OpenAPI file. No generated types. No controller change. No receipt table, cursor encoding, or outbox schema. No claim that the current tree already implements D13 or D14.
