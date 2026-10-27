---
title: Forum audit matrix
description: For each of the ten forum operations, where the durable record is written, which copy goes to the audit trail, which event it announces and which telemetry it leaves; and which forum stages run after commit and how they are restored.
outline: [2, 3]
---
<!-- Generated from packages/forum/docs/audit.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Forum audit matrix

Every forum write is a [plugin operation](/packages/forum/#operations) that runs in one space transaction. What must survive a crash is written inside that transaction, in the **Persist** phase and in **Project** for the rerank mark, default database search projection and configured external search intent. External search delivery runs after commit; the rebuilder repairs projections from authoritative rows.

## What each record is

| Record | Where | Atomic with the write | If it is lost |
| --- | --- | --- | --- |
| Durable record | A forum table of the forum space (`chatom_forum_*`), written in Persist or Project | Yes, same transaction | Cannot be lost: the operation rolls back with it |
| Audit copy | `chatom_audit_records` of the **default** space, written by `forum.record-audit` after commit | No: another connection | Not recovered; the durable record in the forum space is the source of truth |
| Event | The outbox of the forum space, written in the transaction (`message.hidden`, `message.restored`, and the events of the core operations a forum operation runs) | Yes, same transaction | Cannot be lost: the outbox row commits with the write |
| Telemetry | `SIG-CORR` after every completed operation; `SIG-AFTER-COMMIT-FAIL` when an after-commit stage fails | No | Not recovered; it describes, it does not decide |

The audit copy goes to the default space because `AuditRecorder` writes on the connection of the default space, which can differ from the connection of the forum space. One transaction cannot cover both, so the copy is best effort by design. The forum keeps its own durable trail: `chatom_forum_moderation` (hide, restore, resolve a flag) is written in Persist.

## The ten operations

| Operation | Durable record (table, phase) | Audit copy in `audit_records` (best effort) | Event | Telemetry |
| --- | --- | --- | --- | --- |
| `forum.create-topic` | `chatom_forum_topics` row, `chatom_forum_topic_tags` rows, the channel and its first post through the core operations; Persist | none | outbox `channel.created`, `member.added` and `message.created` of the nested core operations | `SIG-CORR`; the nested send also counts `SIG-SEND-OUTCOME` |
| `forum.accept-answer` | `chatom_forum_topics` accepted pointer (`accepted_message_id`, `accepted_at`, `accepted_by_member_id`) and `needs_rerank`; Persist | `AUD-MODERATE`, target `action=accept` | none | `SIG-CORR`; `SIG-AFTER-COMMIT-FAIL` if the audit copy fails |
| `forum.cast-vote` | `chatom_forum_message_votes` ballot, `chatom_forum_message_vote_stats` tally and `needs_rerank` of the topic; Persist | none | none | `SIG-CORR` |
| `forum.flag-post` | `chatom_forum_flags` row; Persist | none | none | `SIG-CORR` |
| `forum.hide-post` | `chatom_forum_moderation` row (`hide`, previous and new status, reason code), message status `Hidden`, open flags of the post resolved, topic rescored; Persist | `AUD-MODERATE`, target `action=hide` with `reason_code` | outbox `message.hidden` (only when the post was in the stream) | `SIG-CORR`; `SIG-AFTER-COMMIT-FAIL` if the audit copy fails |
| `forum.restore-post` | `chatom_forum_moderation` row (`restore`), message status restored, topic rescored; Persist | `AUD-MODERATE`, target `action=restore` | outbox `message.restored` | `SIG-CORR`; `SIG-AFTER-COMMIT-FAIL` if the audit copy fails |
| `forum.resolve-flag` | `chatom_forum_flags` row stamped resolved, `chatom_forum_moderation` row (`resolve_flag`); Persist | none | none | `SIG-CORR` |
| `forum.set-subscription` | `chatom_forum_subscriptions` upsert; Persist | none | none | `SIG-CORR` |
| `forum.delete-subscription` | `chatom_forum_subscriptions` delete; Persist | none | none | `SIG-CORR` |
| `forum.mark-read` | `chatom_forum_topic_user_state` watermark; Persist | none | none | `SIG-CORR` |

`forum.record-audit` runs only for `forum.accept-answer`, `forum.hide-post` and `forum.restore-post`. `forum.resolve-flag` leaves its trail in `chatom_forum_moderation` only.

## Stages around the posts of a topic

The posts of a topic are core messages, so the forum adds stages to `message.send`, `message.edit` and `message.delete` of the `forum_topic` channel type.

| Stage | Operation | Phase | In the transaction | If it fails | Restore |
| --- | --- | --- | --- | --- | --- |
| `forum.mark-rerank` | `message.send` | Project | Yes | The send rolls back | not needed |
| `forum.mark-rerank-deleted` | `message.delete` | Project | Yes | The delete rolls back | not needed |
| `forum.rescore-deleted` | `message.delete` | AfterCommit | No | Reported (`SIG-AFTER-COMMIT-FAIL`); the topic stays marked | The mark set in Project is picked up by `chatom:forum:rerank` |
| `forum.project-search` | `message.send`, `message.edit`, `message.delete` | Project | Yes, owning space connection | The operation, database search write and external intent roll back together | `ForumSearchRebuilder` repairs existing drift from authoritative rows through `chatom:repair PRJ-FORUM-SEARCH` |
| `forum.project-owned-search` | accept, vote, hide, restore | Project | Yes, owning space connection | The operation and search projection changes roll back together | The same rebuilder repairs the projection; unchanged repair creates no additional delivery |
| `forum.retract-private-search` | `channel.update` | Project | Yes, owning space connection | The channel settings and all external tombstone intents roll back together | Relay delivers the committed tombstones; unchanged updates create no additional delivery |
| `forum.record-audit` | accept, hide, restore | AfterCommit | No | Reported; the audit copy is missing | none; the durable record exists |

The default database search upsert/delete and dirty ranking mark share the post's owning connection and transaction. A failed database search write rolls back the post. The expensive rerank remains recoverably asynchronous through the committed dirty mark.

An explicitly configured external `SearchProjectionSink` receives a durable `core.search` delivery intent in that same transaction; no network call runs in Project. Delivery after commit retries the stable document identity and monotonic projection revision. The sink atomically compares generation/revision and retains delete tombstones, so a delayed upsert cannot overwrite a newer delete. The rebuilder is a repair path, rather than a required step after each successful post.

Cancellation of an unsafe pending upsert does not remove a copy already accepted by the external sink. A channel update to `settings.private=true` automatically stages higher-revision, body-free tombstones for its retained external upserts before commit. The destination can retain its old copy until relay delivery. Repair inspection also detects visibility-only drift; direct SQL/model changes bypassing the channel operation still need explicit repair. See the [search privacy repair procedure](/packages/forum/#search) for recovery commands and the external visibility window.
