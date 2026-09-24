# P08 source register

Primary-source check for the claims D23 relies on. Discovery is not evidence.
Checked 2026-09-24. Rows marked `[UNVERIFIED]` were not executed here.

## Query

No Perplexity query. Adopted external rows were fetched or read from the
installed tree in this item.

| ID | Source | Status | What was checked | Use in D23 |
|:--|:--|:--|:--|:--|
| P08-S01 | PostgreSQL 16 [JSON Types](https://www.postgresql.org/docs/16/datatype-json.html) §8.14 | RAG:✅ 2026-09-24 | `json` stores the input text. `jsonb` does not preserve whitespace, object-key order, or duplicate keys (last value kept). Containment and indexing are `jsonb` features. The manual prefers `jsonb` unless key order is a legacy assumption. | `DATA-JSON` refuses a blanket `json`→`jsonb` rewrite. A later `jsonb` column needs a named containment/index query and an explicit fidelity note. |
| P08-S02 | Installed Laravel `v13.32.0` `PostgresGrammar::typeJson` / `typeJsonb` | RAG:— local | `typeJson` returns `json`. `typeJsonb` returns `jsonb`. | N09: `docs/guide/installation.md` claiming `$table->json()` maps to `jsonb` is false for this grammar. |
| P08-S03 | `packages/core/composer.json`, `packages/forum/composer.json`, `packages/poll/composer.json`, `packages/voice/composer.json` | RAG:— local | Core does not require forum, poll, or voice. Each companion requires `axioma-studio/chatom`. | `COMP-BOOT`. Absence of a companion is a supported install. |
| P08-S04 | `packages/forum/src/Schema/ForumTables.php`, `ForumTopic::TABLE` | RAG:— local | Topic primary key is `channel_id` with cascade FK to the panel channels table. Slug is `unique()` on the fixed table `chatom_forum_topics`. `accepted_by_member_id` is an actor column. Scores are `double`. | `COMP-TOPIC`, `DATA-SLUG`, `DATA-ACTOR`, `DATA-RANK`. |
| P08-S05 | `AcceptAnswerCommand` | RAG:— local | Acceptor is a `Chatable`. The stored value is that actor key, under the column name `accepted_by_member_id`. | `DATA-ACTOR`. The column is not a membership-row id. Renaming the public field is `migration/deprecation`. |
| P08-S06 | `packages/poll/src/Schema/PollTables.php` | RAG:— local | Votes live in poll-owned `chatom_poll_votes`. Unique `(poll_instance_id, user_id, option_id)`. Cascade FK to the core extension instance table. | `DATA-POLL`. The instance table stays core-owned. |
| P08-S07 | `packages/voice/` | RAG:— local | No `Schema::create` and no `TABLE` constant. Voice binds a probe over core attachments. | `COMP-VOICE`. Voice does not own a second media store. |
| P08-S08 | `AttachmentService::upload` | RAG:— local | Upload stores bytes immediately and returns url/type/size. It persists no staging entity. MIME comes from the client file. | `MEDIA-STATE` is the target machine. Today's body stays until a deprecation window (`P01→P08-MEDIA`). |
| P08-S09 | `DocumentValidator` / `ChatomDocument` | RAG:— local | Unknown node types are rejected on write and preserved on read. Link schemes are `http`, `https`, `mailto`. | `CONTENT-NODE`. Round-trip is read-only and inert. |
| P08-S10 | `PruneCommand` | RAG:— local | `--days` deletes outbox `dispatched` and deliveries `delivered`/`dead`. It does not delete `suppressed`, pending, or leased rows. Receipt rows are counted and kept. | `MEDIA-PURGE` reconciles blob purge with P04 receipts and P06 attempt states. No new day count. |
| P08-S11 | `findings/P00/compatibility-mode.md` via P07-S08 | RAG:— local | Mode is `migration/deprecation`. | No silent rename of `accepted_by_member_id`, forum table names, or the attachment url body. |

## Rejected (with one concrete cost)

| ID | Candidate | Cost |
|:--|:--|:--|
| P08-R01 | Blanket `json`→`jsonb` migration | PostgreSQL `jsonb` drops key order and duplicate keys (P08-S01). No product query in core/forum/poll uses `jsonb` containment. Forum search already uses `tsvector` + GIN, not `jsonb`. |
| P08-R02 | A second Topic id or a Forum Post table | `ForumTopic` is already 1:1 with `channel_id` (D04, P08-S04). A second store splits the message identity P01 froze. |
| P08-R03 | Treating `accepted_by_member_id` as a membership-row id | The writer passes a `Chatable` key (P08-S05). A membership id would be a second identity. |
| P08-R04 | Multi-forum layouts or per-panel topic ids in this record | Phase scope excludes them. Two dedicated panels that would share one forum table name fail closed (`DATA-PANEL`). |
| P08-R05 | Numeric size, duration, or retention budgets | P00/P06/P08.3 exclude invented quotas. D23 names states and owners only. |
| P08-R06 | Revoking bytes already delivered | D12 and P06: suppression stops a later send. It does not unsend. |

`[UNVERIFIED]`: exploitability of the live upload path, and whether a second panel's `Schema::create` hits the default connection. Those are P08.2/P08.3 proofs, not this record.
