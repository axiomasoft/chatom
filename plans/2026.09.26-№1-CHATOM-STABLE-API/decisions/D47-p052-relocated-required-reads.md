---
id: D47
date: 2026-09-29
status: accepted
item: P05.2
items: [P05.2]
supersedes: []
superseded_by: null
---

# D47 — current paths of existing channel and extension definition data

Routine deterministic successor-input repair during P05.1 closure, under the continuing technical-choice delegation in `artifacts/P03.1-execution/owner-authorization.md` and Task continue-first rule. P05.2 product execution is not admitted.

## Решение

Replace only two Required Reads references in P05.2: `Channels/ChannelTypeDefinition.php` → `Channels/Data/ChannelTypeDefinition.php`, and `Documents/Internal/Services/ExtensionTypeDefinition.php` → `Documents/Data/ExtensionTypeDefinition.php`. Both refer to the same already relocated classes after P03/P04. Scope, implementation rules and validation are unchanged.

## Почему

Preserve and rebind existing finished-design/GREEN audit lineage to this path-only delta. `artifacts/P05.1-execution/successor-input-repair.json` records both fingerprints, original audit lineage and the exact restoration proof. This is bookkeeping, not a new independent design audit. The P05.1 product candidate and its independent GREEN review are unchanged.
