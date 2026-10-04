---
id: D24
date: 2026-10-04
status: accepted
item: P10.5
items: [P10.5, P10.6]
supersedes: []
superseded_by: null
---

# D24 — Sender category on message projections

## Solution

Implementation choice within the authorized P10.5 agent-rendering repair. Grok's completed review found one major issue: provider aliases such as bot lose the agent badge on recovery and never receive it in initial history. ActorRef.type identifies a provider; it is not ActorKind. The acting CE origin and the message author category are distinct facts.

Expose optional nullable `sender_kind: human|agent|null` on core REST Message and recovery message rows. Compute it on the PHP projection side via the existing ActorDirectory::kindOf; MessageResource only serializes its immutable view and performs no reads. A missing/retired provider yields null so existing history remains readable. No client guesses provider aliases or sends actor origin/category. No new table, migration, provider SPI method or cross-package ownership is introduced.

MessageView gains one trailing optional senderKind constructor property (default null). The wire schemas add an optional field without changing type, schema identifier or required fields. This is additive public-contract evolution, compatible with old producers/consumers; under D19 wire policy it is a MINOR change after release. Managed schemas/types/API inventories are regenerated from their owning sources.

Vue/React use explicit sender_kind ahead of acting chatomorigin. For legacy snapshots without category, preserve previously received CE identity metadata only when message id and sender ActorRef still match. New authoritative category may override old acting origin; changed authors never inherit previous origin. No literal type=agent inference remains.

## Why

Preserving live origin alone cannot fix initial REST history. Hardcoded bot/agent aliases misclassify registered human providers and violate server-authoritative actor identity. The existing ActorDirectory is the shared model used by both normal MessageView mapping and recovery projection; no runtime database query moves into the resource.

## Consequences

Affected product closure includes core PHP MessageView/mapper/resource/recovery reader, owned message/recovery schemas, generated contract/type/API carriers, store snapshot replacement and both MessageItem renderers. P10.6 documentation reconciliation must describe the additive sender_kind field. Tests cover alias agent through REST history/recovery, retired providers, normalized history/snapshot metadata, legacy origin retention with matching identity, identity changes and explicit human kind ahead of agent acting origin. All original failed transports and the authentic Grok FINDINGS remain unchanged evidence.

The requested resumed independent audit is complete with its authentic FINDINGS verdict. Apply the existing D22 owner cadence: repair the finding, run affected checks, then close implementation without another independent audit. D23 authorizes the missed audit and does not supersede D22 or authorize automatic re-review. Archive the completed request with its hash; retain the original verdict and prior diagnostics. No independent GREEN is claimed.
