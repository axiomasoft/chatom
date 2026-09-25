# P08 companion lifecycle contract

D23 rows for ownership, absence, content, and media. Source of truth is the
named store. Write, cascade, repair, and retention each have one owner.
Capability absence is fail-closed: no query, route, or boot listener may
require a missing package or table.

Compatibility mode is `migration/deprecation`. This file does not rename a
public field or rewrite a published migration.

## Companions

| ID | Companion | Install / boot | Public seam | Absence |
|:--|:--|:--|:--|:--|
| COMP-CORE | `axioma-studio/chatom` | Boots with no forum, poll, or voice package (P08-S03) | Operation context, send pipeline, extension registry, document validator, attachment contract | Core is not optional |
| COMP-FORUM | `chatom/forum` | Requires core only. Must not be required by core composer or imports | Channel id, message id, extension actions, P04 receipt families | Missing package: no forum routes, listeners, or `chatom_forum_*` queries |
| COMP-POLL | `chatom/poll` | Requires core only | Extension instance on a message; votes in the poll table | Missing package: no poll handler. Core must not query `chatom_poll_votes` |
| COMP-VOICE | `chatom/voice` | Requires core only. No own table (P08-S07) | `AttachmentProbe` over a core attachment | Missing package: `NullAttachmentProbe`. A voice node without the probe stays unfinalized (`MEDIA-PROBE`) |
| COMP-ATTACH | Attachments capability inside core | Compiled capability, not a package | Staging contract below. Live upload still returns url/type/size (P08-S08) | Disabled or table absent: read issues no attachment query (P03 CAP-002). Write fails `attachments_disabled` (CAP-003) |

Forum, poll, and voice write only their own tables, through core public
contracts. They do not write core-owned tables. The poll instance row is the
core extension table; poll-owned bytes are the vote rows.

## Extension lifecycle

| ID | Rule | Absent / unknown |
|:--|:--|:--|
| COMP-DEF | An extension definition names schema version, validation, supported actions, persistence owner, viewer projection, and lifecycle. Version is not the entity revision and not the event `version` (D22) | An id that is not registered is not a core key and is not silently executed |
| COMP-NODE | Unknown document nodes already stored round-trip as inert bounded data on read. A write that introduces an unknown node type fails closed (P08-S09) | No handler, no HTML, no executable attribute |
| COMP-ACT | An unknown or unregistered action fails closed. A repeat of a natural-key action (vote) is `unchanged` and does not write a second audit row (D08, D14, `P01→P08-ACT`) | Cache claim is not completion (N03). The P04 receipt is the outcome |
| COMP-VIEW | Shared event `data` omits viewer fields. Forum and poll viewer fields stay off that object (P07 downstream) | A forum HTTP resource is not the broadcast body |

## Data ownership

Relationship columns are DB-agnostic. Dialect constraints are P08.2.

| ID | Entity | Identity | Owner | Parent | Cardinality | Deletion | Repair | Retention | Absence |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| DATA-CHANNEL | Channel | channel id | core | panel storage boundary | 1 panel namespace : N channels | core | P10 rebuild of denormalized counters only | row until channel delete | core always present |
| DATA-MESSAGE | Message | message id | core | channel | 1 channel : N messages | core soft-delete, then purge | receipt stays (D19) | body until purge; receipt kept | core always present |
| DATA-TOPIC | Forum topic sidecar | **channel id** | forum | channel | 1:1 | cascade with channel | sidecar rebuilt only from the channel row | dies with channel | no row and no query when forum is absent |
| DATA-POST | Forum Post | **message id** | core message; forum names it | channel of the topic | public name of one message | same as message | no second store | same as message | the word Post is not a table |
| DATA-ACTOR | Accepted-answer actor | Actor `(namespace, id)` | forum column, core actor namespace | topic | 0..1 | cleared when the pointer is cleared | must match the `Chatable` key | with the topic row | column `accepted_by_member_id` remains the live spelling |
| DATA-TAXON | Category / tag | own id | forum | nullable self | tree | parent delete nulls the child FK | service rejects self-parent and cycles | with the forum table set | no taxonomy queries when forum is absent |
| DATA-POLL | Poll vote | vote id | poll | core extension instance | N ballots : 1 instance | cascade with the instance | tally recomputed from vote rows | dies with the instance | no vote query when poll is absent |
| DATA-BLOB | Attachment blob | attachment id once staged; live body is still url/type/size | core | message after finalize; none while staging | N blobs : 0..1 message | see `MEDIA-STATE` | orphan sweep, not DB rollback | see `MEDIA-PURGE` | no blob query when attachments are off |
| DATA-VOICE | Voice probe result | the attachment id | voice writes meta; core owns the blob | attachment | 1 probe : 1 audio blob | follows the blob | failed probe is not a valid duration | follows the blob | null probe when voice is absent |
| DATA-ATTEMPT | Delivery attempt | `event_id` × destination revision | core (P06) | committed intent | N attempts : 1 event | not a blob delete | sweep, not a second identity | see `MEDIA-PURGE` | no attempt when durable delivery is off |
| DATA-RECEIPT | Operation receipt | D19 key | core | panel connection | 1 key : 1 attempt | never deleted by prune | key kept after purge | no TTL (D19) | receipts exist for receipt-backed families only |

## Panel, slug, JSON, rank

| ID | Rule |
|:--|:--|
| DATA-PANEL | Forum tables follow the panel connection. Slug uniqueness is the unique constraint of that table on that connection. Two panels that are an alias of one storage namespace share the table and are not two isolations (D06). Two panels that claim dedicated isolation and would create the same `chatom_forum_*` name on one connection fail closed. A second topic identity is rejected (P08-R02, P08-R04). |
| DATA-SLUG | A slug is unique inside its owning table. It is not a global name across panels or packages. |
| DATA-JSON | `$table->json()` stays PostgreSQL `json` (P08-S02). Do not rewrite published migrations to `jsonb`. A new `jsonb` column is allowed only for a named containment or index workload, and the decision records the fidelity loss (P08-S01, P08-R01). Forum full-text stays `tsvector` + GIN. N09 is a documentation lie, fixed by P11 against this row, not by a mass migration. |
| DATA-RANK | `hot_score` / `top_score` are ranking feeds, not history (D10). The cursor stores the exact returned key plus immutable `channel_id`. Float re-encoding is not that key. Order may change between pages (live feed). A snapshot feed is a separate mode and is not the default. No latency budget. |

## Content

| ID | Rule |
|:--|:--|
| CONTENT-NODE | Write allowlist is the registered node and mark set. Stored unknown nodes round-trip inert and bounded. They are not rendered as HTML and not dispatched to a handler. |
| CONTENT-URL | Link schemes on write are `http`, `https`, and `mailto` (P08-S09). Other schemes fail closed. |
| CONTENT-ASSIGN | Mass assignment and morph/source values outside the registered allowlist fail closed. User-controlled origin, role, or sender is not an Actor (F10). |

## Media

Target machine for P08.3. The live upload that returns url/type/size remains
accepted until that item classifies the deprecation window (P08-S08, P08-R05).

| State | Meaning | Who may read |
|:--|:--|:--|
| `staging` | Private bytes stored, no message reference | nobody except the staging owner |
| `validated` | Server-derived type and parse succeeded; still no message reference | nobody public |
| `finalized` | Message or voice node references the id | viewers authorized for that message and panel |
| `failed` | Validation or probe failed | nobody public |
| `deleted` | Reference removed | nobody |

Transitions: `staging` → `validated` → `finalized`, and any non-final state →
`failed` or `deleted`. A message-visible reference exists only in `finalized`.
Client MIME and client filenames are not the type and not the storage key.

| ID | Rule |
|:--|:--|
| MEDIA-STATE | Crash after the byte write and before the database reference leaves an orphan `staging` or `failed` object. Cleanup is an idempotent sweep. Database rollback does not delete bytes. Retry of a finalized id is `unchanged`. |
| MEDIA-PROBE | Voice probe failure leaves the blob `failed`. Unprobed media is not valid. The null probe (voice absent) does not invent a duration. |
| MEDIA-PURGE | Physical blob delete waits until the message is `resource_purged` or the blob is an unreferenced `staging`/`failed` orphan, and no attempt is `pending` or `leased`. `suppressed` does not send and does not block purge; the row stays (P08-S10). `delivered` and `dead` rows may be removed by the existing prune window; that delete does not unsend bytes (D12, P08-R06). Receipts are never pruned. This record adds no day count. Search documents follow the message visibility: hidden or purged messages are not returned. |

## Coverage map

| Coverage | D23 rule | Owning item | Negative / upgrade proof |
|:--|:--|:--|:--|
| CH-203 | DATA-ACTOR | P08.2 | Forward column still stores the Actor key; a membership-row id is rejected |
| CH-204 | DATA-TOPIC, DATA-POST | P08.2 | Companion tests use channel id and message id; core boots without forum |
| CH-208 / N09 | DATA-JSON | P08.2 schema, P11 docs | Fresh install is `json`; a `jsonb` rewrite of old columns is absent |
| A11 | DATA-PANEL, DATA-SLUG | P08.2 | Second dedicated panel on the same forum table name fails before write |
| A12 | DATA-TAXON | P08.2 | Self-parent and a cycle fail; parent delete nulls the child |
| A13 | DATA-RANK | P08.2 | Cursor bytes match the returned key; no float re-encode |
| A17 | MEDIA-STATE, MEDIA-PROBE | P08.3 | Spoofed MIME, bomb, traversal, wrong panel, probe failure leave no public blob |
| A19 | CONTENT-NODE, CONTENT-URL, CONTENT-ASSIGN | P08.3 | Unknown node write, `javascript:` URL, and mass-assigned origin fail |
| N03 | COMP-ACT | P08.2 with the P04 receipt | Rollback is not a cache claim; replay does not run the handler again |
| N11 | COMP-ATTACH | P08.3 | Core-only nonempty history does not query a missing attachment table |
| F11 | COMP-* | P08.2 / P08.4 | Install, boot, and absence rows above |
| F12 (P08) | THREAT-* | P08.2 / P08.3 | Threat rows in `feature-matrix.md` |
| UX03 | DATA-PANEL | P08.2 | Overlapping ids on two dedicated core panels stay isolated; forum does not share one table across them |
| UX04 | DATA-TOPIC, DATA-POST, COMP-ACT | P08.2 | Topic, post, vote, moderation, accepted answer, category on the shared ids |
| `P01→P08-MEDIA` | MEDIA-STATE | P08.3 | Upload without send leaves no message; cleanup does not delete a referenced blob |
| `P01→P08-D15` | COMP-VIEW | P08.3 | Companion payload used on the shared event omits viewer fields |
