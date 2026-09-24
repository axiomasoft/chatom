# P08 feature matrix

Risk-relevant pairs only. A full cartesian product is out of scope (F14, P08
phase). Each row names the failure that makes the pair worth a test.

| ID | Pair | Risk if untested | Expected | Proof owner |
|:--|:--|:--|:--|:--|
| FEAT-01 | Core only; forum, poll, voice absent; attachments off | N11: nonempty history queries a missing attachment table | Boot and history issue no optional-table query | P08.3 |
| FEAT-02 | Core + attachments on; forum/poll/voice absent | Staging upload treated as message acceptance | Upload leaves no message; orphan staging is not a public blob | P08.3 |
| FEAT-03 | Forum present; poll absent | Core or forum queries `chatom_poll_votes` | Topic/post flow runs; no poll table query | P08.2 |
| FEAT-04 | Poll present; forum absent | Poll invents a topic id or a second message | Vote targets the message id; no `chatom_forum_*` query | P08.2 |
| FEAT-05 | Voice present; attachments off | Probe runs and marks media valid without a blob store | Write fails `attachments_disabled`; probe does not finalize | P08.3 |
| FEAT-06 | Forum + poll | Poll post and forum post diverge into two message ids | Both use the message id; topic stays the channel id | P08.2 |
| FEAT-07 | Voice + attachments | Probe failure still finalizes the blob | Failure stays `failed`; no public url | P08.3 |
| FEAT-08 | Two dedicated panels, overlapping channel ids, forum installed | Shared `chatom_forum_*` or slug namespace crosses the storage boundary | Same table name on one connection fails closed; distinct connections do not share rows | P08.2 |
| FEAT-09 | Forum vote or accept replayed | Second audit row or a toggled vote | Repeat is `unchanged` (D14) | P08.2 |
| FEAT-10 | Message purged while a delivery is `pending` or `leased` | Blob disappears before the attempt can send, or a `suppressed` row is treated as recall | Purge waits on pending/leased only; `suppressed` does not send and does not block purge; `delivered` prune does not unsend | P08.3 |

Pairs not listed (search engine, antivirus, a second object store, every
Laravel version times every companion) are excluded, not silently passed.

## Threats

Asset, actor, entry, control, and the negative test. No size or retention
number is a control.

| ID | Asset | Actor | Entry | Control | Negative test |
|:--|:--|:--|:--|:--|:--|
| THREAT-SPOOF | Attachment type and actor identity | Uploader or companion | HTTP upload, PHP send, voice probe | Server-derived type; Actor from the operation context, never from the body. `DATA-ACTOR` is the `Chatable` key | Client MIME `image/*` on non-image bytes is rejected. A body field `accepted_by` is ignored |
| THREAT-TAMPER | Document tree, slug, topic pointer | Member or moderator | Message write, taxonomy write, accept-answer | `CONTENT-NODE`, `CONTENT-URL`, `DATA-TAXON`. Accept stays inside the topic channel | Unknown node, `javascript:` link, category cycle, and a foreign message id fail closed |
| THREAT-DISCLOSE | Blob bytes, viewer fields, other panel rows | Viewer, webhook recipient, other panel | Read, broadcast, snapshot, attachment url | `COMP-VIEW`. `MEDIA-STATE` is public only when `finalized` and authorized. D12 suppression | Staging url is not readable. Shared event `data` has no forum viewer field. Another panel id returns nothing |
| THREAT-DOS | Process, parser, probe | Anonymous uploader | Document write, upload, voice probe | Existing validator ceilings stay. Probe failure is `MEDIA-PROBE`. No new numeric quota | A deep document and a probe that errors do not finalize a public blob |
| THREAT-PRIV | Moderation and accept pointer | Member calling a forum action | HTTP and PHP extension action | Same authorization as the core command. Unknown action is `COMP-ACT`. Receipt, not cache | Direct PHP of an unknown action writes nothing. A non-member accept is rejected |

`THREAT-TAMPER` taxonomy and accept cases are P08.2. The other rows are P08.3.
