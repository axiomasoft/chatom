---
id: D14
date: 2026-09-23
status: accepted
item: P01.5
items: [P01.5, P01.6, P05.3, P07.3]
supersedes: []
superseded_by: null
---
# D14 — Expected revision, not silent overwrite

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-027; `foundation.md` F09; `findings/P01/operation-contract.md` optimistic preconditions; `findings/P01/surface-contract-matrix.md`; `findings/P01/reference-scenarios.md` UX02 and UX04. S18 RFC 9110 is the comparison for HTTP preconditions. It is not a copied status table.

## Решение

`message.edit`, `message.delete`, `channel.update`, `channel.archive`, `channel.unarchive`, `channel.delete`, `membership.role`, `forum.hide`, and `forum.restore` require the entity revision the caller read. A missing revision is `invalid_intent` and writes nothing. A revision that is not current is `conflict` / `stale_revision` and writes nothing. Last-write-wins is not the default for those families. A later item may accept last-write-wins for one named operation only together with a UX trace and a test. This record does not accept it for any of them. HTTP `If-Match` and the domain expected revision are the same precondition. They are not two different clocks. The HTTP status that reports a failed precondition is P07.3's mapping and is not adopted here. Natural-key families do not use a revision to decide overwrite: reaction, pin, membership add, mark-read, and vote name the desired state. Their outcomes stay `created` or `unchanged` as in the operation contract.

## Почему

A silent overwrite drops the other actor's intent. Concurrent edit and conflicting moderation are the cases F09 names. P01.3 already required the precondition and left the HTTP mapping to P07. The current edit body (`EditMessageInput`) has `body` and `extra_data` and no revision, so today's client can look like last-write-wins. That gap is not an acceptance of last-write-wins. Copying RFC 9110's 412 into this record would freeze a status before P07 maps the existing error registry. A 412 and a 409 that meant different preconditions would split one domain rule across two clocks. Natural-key families already converge by desired state; adding a revision there would turn a repeat into a false conflict.

## Consequences

P05.3 stores the revision the precondition reads. It does not define history order or the read mark as that revision. P07.3 carries the same precondition on HTTP and on the TypeScript edit body, maps one failure status, and does not treat a missing header as permission to overwrite. P01.6 treats last-write-wins on the families named above, or two different preconditions for `If-Match` and the domain revision, as drift against this record. P08 aligns forum hide and restore with `unchanged` when the status is already the requested one. The revision check still applies when the status would change.
