# P09 package evolution contract

D24 dispositions for packages, edges, and tables. Actual means the tree on this date. Target means what P09.2 installs. `docs/architecture/structure.md` is target text until P09.2 rewrites it; it is not evidence that the metapackage exists.

## Packages

| ID | Actual | Target | Disposition | Downstream |
|:--|:--|:--|:--|:--|
| PKG-ENGINE | `axioma-studio/chatom` in `packages/core` | same name, bytes for delivery/attachments/presence/search/push removed | retain name; P09.2 moves bytes | P09.2 |
| PKG-META | absent | `axioma-studio/chatom-full`, `type: metapackage` | create | P09.2 |
| PKG-DELIVERY | code in core | `axioma-studio/chatom-delivery` | create and move | P09.2 |
| PKG-ATTACH | code in core | `axioma-studio/chatom-attachments` | create and move | P09.2 |
| PKG-PRESENCE | code in core | `axioma-studio/chatom-presence` | create and move | P09.2 |
| PKG-SEARCH | code in core | `axioma-studio/chatom-search` | create and move; not in PKG-META | P09.2 |
| PKG-PUSH | code in core | `axioma-studio/chatom-push` | create and move; not in PKG-META | P09.2 |
| PKG-FORUM | `chatom/forum` | same Composer name | retain name; tighten constraint | P09.2 |
| PKG-POLL | `chatom/poll` | same Composer name | retain name; tighten constraint | P09.2 |
| PKG-VOICE | `chatom/voice` | same Composer name | retain name; add attachments require after PKG-ATTACH exists | P09.2 |

Rejected names, not packages: `axioma-studio/chatom-core`, `axioma-studio/chatom-forum`, `axioma-studio/chatom-poll`, `axioma-studio/chatom-voice`.

## Edges

| ID | From | To | Rule | Downstream |
|:--|:--|:--|:--|:--|
| EDGE-META | PKG-META | engine, delivery, attachments, presence | `self.version`; no `replace` | P09.2 |
| EDGE-LAYER | each new companion | PKG-ENGINE | `^0.1`; no sibling require | P09.2 |
| EDGE-VOICE | PKG-VOICE | PKG-ATTACH | only after the attachments package exists; until then voice uses the engine's attachment slot | P09.2 |
| EDGE-DOMAIN | forum, poll | PKG-ENGINE | replace `*` with `^0.1` | P09.2 |
| EDGE-NONE | PKG-ENGINE | any companion | forbidden; core `require` stays illuminate-only | P09.2 |

Search and push are `suggest` on the engine, not `require` on PKG-META. Suggest text names the package. A missing suggest is a null driver, not a boot failure.

## Tables

One owner each. Names stay. P09.2 moves migration ownership with the code. Creates are skipped when the table is already present.

| ID | Table | Owner | Move |
|:--|:--|:--|:--|
| TBL-CHANNELS | `chatom_channels` | PKG-ENGINE | no |
| TBL-MEMBERS | `chatom_members` | PKG-ENGINE | no |
| TBL-MESSAGES | `chatom_messages` | PKG-ENGINE | no |
| TBL-REACTIONS | `chatom_reactions` | PKG-ENGINE | no |
| TBL-PINS | `chatom_pins` | PKG-ENGINE | no |
| TBL-MENTIONS | `chatom_mentions` | PKG-ENGINE | no |
| TBL-RECEIPTS | `chatom_receipts` | PKG-ENGINE | no |
| TBL-EXT | core extension-instance table | PKG-ENGINE | no; poll votes may FK it, poll does not own it |
| TBL-ATTACH | `chatom_attachments` | PKG-ATTACH | yes |
| TBL-OUTBOX | `chatom_outbox` | PKG-DELIVERY | yes |
| TBL-ENDPOINTS | `chatom_webhook_endpoints` | PKG-DELIVERY | yes |
| TBL-DELIVERIES | `chatom_webhook_deliveries` | PKG-DELIVERY | yes |
| TBL-FORUM | `chatom_forum_topics`, `chatom_forum_categories`, `chatom_forum_tags`, `chatom_forum_tag_groups`, `chatom_forum_tag_group_members`, `chatom_forum_topic_tags`, `chatom_forum_category_tag_rules`, `chatom_forum_search_document`, `chatom_forum_moderation`, `chatom_forum_member_trust`, `chatom_forum_flags`, `chatom_forum_subscriptions`, `chatom_forum_message_votes`, `chatom_forum_message_vote_stats`, `chatom_forum_topic_user_state` | PKG-FORUM | no |
| TBL-POLL-VOTES | `chatom_poll_votes` | PKG-POLL | no |
| TBL-POLL-EXT | `chatom_poll_extensions` | PKG-POLL | no |

Presence, search, push, and voice own no table. Forum does not write `chatom_outbox`. Poll does not write engine message rows except through the engine API.

## Consumed upstream rows

| Upstream | Joins |
|:--|:--|
| P00 `migration/deprecation`, PS-IDENTITY, EP-php-* | PKG-ENGINE, PKG-FORUM, PKG-POLL, PKG-VOICE retain names |
| P00 PD gap: core-boundary versus tree | PKG-DELIVERY, PKG-ATTACH, PKG-PRESENCE, PKG-SEARCH, PKG-PUSH |
| P02 `P02→P09-DIR` | EDGE-NONE |
| P03 `P09 ← CFG-*, CAP-*` | stay on PKG-ENGINE; extraction does not fork config |
| P05 must-not-infer rows (order, seek, read, projection, receipt, SQLite) | API-ORDER on PKG-ENGINE; no rename |
| P06 extraction note | PKG-DELIVERY; forum must not write the outbox |
| P07 schema path, `links`/`meta.path`, facade `typing()`/`presence()`, `capability_absent`, unused 501 | API-HTTP, API-FACADE, API-ABSENT on PKG-ENGINE |
| P08 packages note | PKG-FORUM/POLL/VOICE already depend on core; attachments move without a second id; `accepted_by_member_id` not renamed (NAME-ACTOR) |

## Migration

MIG-EXTRACT is the only schema-adjacent migration. Order: add the new package's migration that creates its table if absent; deploy the package; stop the engine from creating that table; do not edit published files. Overlap is safe only while the table name and primary key are unchanged. No `down()`. Recovery is rerun the idempotent create, or restore a backup if rows were corrupted. Rollback of code is redeploying the previous engine artifact, which still knows the same table names.
