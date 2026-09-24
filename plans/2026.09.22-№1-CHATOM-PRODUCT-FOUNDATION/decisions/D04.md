---
id: D04
date: 2026-09-23
status: accepted
item: P01.2
items: [P01.2, P01.6, P08.1, P09.1]
supersedes: []
superseded_by: null
---
# D04 — Panel, Actor, Membership, Viewer, and forum names

**Actor:** executor/frontier/high
**Evidence:** RAG:— 2026-09-23 `findings/P01/evidence-matrix.md` Q-P01-001, Q-P01-002, Q-P01-003; `findings/P01/product-language.md` CH-201 and CH-204; `foundation.md` F01 and F10; `packages/core/src/Panels/Panel.php`; `packages/core/src/Contracts/ChatAgent.php`; `packages/forum/src/Models/Topics/ForumTopic.php` (`channel_id` primary key). CH-202 is not decided here.

## Решение

`Panel` remains a storage and isolation definition. It is not a tenant, a site, or a UI panel, and ChatTenant is rejected. Actor, Membership, and Viewer are three different facts: Actor is the host-resolved subject `(namespace, id)`; Membership is that Actor's seat in one Channel; Viewer is the Actor a projection is built for. Participant is only the Actor-while-seated word, not a table. A bot is an Actor (`ChatAgent`) whose runtime lives in an adapter. Forum Topic is a 1:1 Channel sidecar owned by the forum companion, identified by the channel id. Forum Post is the public name of a Message, identified by the message id. No new topic identity and no second message store are introduced.

## Почему

Collapsing Viewer into Actor was rejected because moderation visibility would then look like a change of identity. Making mixed morph participants the default was rejected: people and bots stay separately addressable, and a morph is not evidenced as the default. A new Topic identity was rejected because the sidecar is already 1:1 with the Channel. Renaming Panel for DX, and renaming `ChannelMember`, are not done here: P00.3 is `migration/deprecation`, and CH-202 hands the public name Membership to P09.1 with that compatibility condition rather than an unconditional rename. This record affirms the pre-v2 D04 default.

## Consequences

P01.6 checks later canon against `product-language.md`. P08.1 uses Forum Topic and Forum Post as defined here and does not add a topic id. P09.1 may rename `ChannelMember` only as CH-202 specifies: semantic target Membership, and only with a SemVer-visible deprecation or migration step. Public docs that call Panel a tenant, or a forum post a second stored message, are drift against this record.
