# P09 naming and migration matrix

Every row has one verdict. P09.3 implements only rows whose verdict is rename. None are. P09.4 implements NAME-REACTIONS only.

| ID | Surface | Actual spelling | Verdict | Caller BC | Implementer BC | Data | Order and recovery | Item |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| NAME-PANEL | PHP, config, docs | `Panel` | retain | unchanged | unchanged | none | n/a | none |
| NAME-MEMBER | PHP class, table, config key | `ChannelMember`, `chatom_members`, `members` | retain | unchanged | unchanged | none | glossary may say Membership; that word is not a type | none |
| NAME-FORUM-POST | public language | Message is the stored row | retain storage; say Forum Post in docs | no second wire field | companions keep using the message id | none | no new table | P11 docs only |
| NAME-ACTOR | column | `accepted_by_member_id` | retain | wire spelling stays | readers keep treating the value as an Actor key | none | D23 window does not open here | none |
| NAME-SCHEMA | PHP | `PanelTablesBuilder` in the engine | retain | unchanged | companions keep their own schema classes | none | n/a | none |
| NAME-A14 | columns | current boolean, timestamp, metadata, and state names | retain all | unchanged | unchanged | none | a later rename needs a new decision | none |
| NAME-VENDOR | Composer | `chatom/forum`, `chatom/poll`, `chatom/voice` | retain | require names stay | namespaces stay | none | n/a | P09.2 constraint only |
| NAME-CORE | Composer | `axioma-studio/chatom` | retain as the engine | install name stays | `Chatom\` stays | none | n/a | none |
| NAME-LAYOUT | directories | technical-first under `packages/core/src` | retain except NAME-REACTIONS | n/a | n/a | none | repository-wide feature-first is rejected | none |
| NAME-REACTIONS | directory | reaction types spread across Contracts, Models, Services, and the rest | move into `packages/core/src/Reactions/` | old caller-public FQCN stays loadable for the deprecation window | new internal types may use `Chatom\Reactions\` | tables, routes, payloads unchanged | code deploy only; no migration; rollback is the previous engine tree | P09.4 |
| MIG-EXTRACT | package bytes | delivery, attachments, presence, search, push live in the engine | move code; retain table names | URIs, event keys, and config keys stay | companions use public seams | same primary keys | see below | P09.2 |
| MIG-CONSTRAINT | Composer | forum/poll/voice require `axioma-studio/chatom: *` | change to `^0.1` | a consumer pinned only by `*` now gets the 0.1 line | same | none | manifest-only; rollback is restoring `*` | P09.2 |
| ADR-POLICY | comments versus ADR | invariants sometimes live only in comments | new structural notes go to `docs/adr/ADR-*` | n/a | n/a | none | P11.4 moves old comments; P09 does not | P11.4 |

## MIG-EXTRACT order

1. Ship the new package with a forward migration that creates the owned table only when it is missing. Old engine code still creates nothing new and still reads the existing table.
2. Point writers and routes at the new package. Keep URI, route name, event key, and column names.
3. Remove those writers from the engine. The engine keeps the driver contract and the null default where D24 says so.
4. Do not edit a migration that already shipped. Do not add a `down()` that drops the table.

Overlap: an old engine and a new companion may run together only in that window, because both use the same table name and primary key. A new companion must not require a column the old engine does not write.

Rollback of code: redeploy the previous engine. The table remains. Recovery of bad data: restore a backup. Rerunning the create is safe because it no-ops when the table exists. There is no destructive undo.

## What P09.3 and P09.4 must not reopen

P09.3 does not pick a new spelling for NAME-MEMBER, NAME-ACTOR, NAME-A14, or NAME-PANEL. P09.4 does not rename a route, a table, or a caller-public FQCN, and it does not use `class_alias` as the only bridge. The bridge is a real class that still has the old name and delegates, and it is deleted only in a later major after the deprecation minor.
