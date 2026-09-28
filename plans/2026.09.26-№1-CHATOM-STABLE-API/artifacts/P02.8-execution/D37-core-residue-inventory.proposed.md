# D37 — Proposed correction to the P02 residue inventory

Status: proposed; awaiting owner authorization. This proposal does not expand the active inventory.

The P02.4 producer left four attachment lines in three paths omitted from its design inventory. The P02.8 live gate detects exactly these lines (`residue-initial.log`). They preserve existing behavior rather than introduce new companion imports:

| Path under packages/core/src | Existing responsibility | Maximum matching lines | Removal owner |
| --- | --- | --- | --- |
| Capabilities/CapabilityCompiler.php | Compile the attachment capability through the generic evaluator | 1 | PLAN3.P08.1 |
| Http/Contract/ErrorStatus.php | Map the existing attachment-too-large error to HTTP 413 | 1 | P04.3 |
| Http/Requests/SendMessageRequest.php | Reject attachment input when its contribution is absent | 2 | PLAN3.P08.3 |

Proposed decision: authorize these three exact-pattern entries in the initial shrink-only inventory. No production PHP or wire behavior changes. `residue-additions.proposed.json` contains the concrete entries. Future new entries or increased limits still require a new decision.

Rejected local workaround: broaden existing file/pattern allowances to hide these paths; that would weaken the declared acceptance. Removing these branches is beyond the mechanical P02.8 scope and needs behavior/API design.
