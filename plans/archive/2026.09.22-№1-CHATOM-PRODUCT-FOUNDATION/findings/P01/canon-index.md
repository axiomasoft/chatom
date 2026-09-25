# P01 canon index

Navigation and reconciliation for P01.1–P01.5. This file does not own product semantics.
Each `CANON-*` row names one owning artifact. Aliases and later phases link here; they
do not restate the rule.

Bindings, not new facts: product HEAD `f87659ffcadb869dc8770ea1045f39c535e3c05c`;
compatibility `migration/deprecation` (`findings/P00/compatibility-mode.md`); P00 index
`findings/P00/baseline-register.md`; P00 handoff `findings/P00/downstream-inputs.md`.

Question ledger: `findings/P01/evidence-matrix.md` (`Q-P01-*`). Source ledger:
`research/P01-source-register.md`. Design-default registry, not an accepted record:
`decisions.md`. Accepted records: `decisions/Dnn.md`. Generated view: `decisions/_current.md`.

## Artifact index

| ID | Owns | Does not own |
|:--|:--|:--|
| `CANON-ART-LEDGER` | `findings/P01/evidence-matrix.md` — which question was open and which evidence was enough to choose | The choice itself |
| `CANON-ART-LANG` | `findings/P01/product-language.md` — glossary, CH-201, CH-204, CH-202 handoff | Storage isolation, outcomes, wire |
| `CANON-ART-BOUND` | `findings/P01/domain-boundary.md` — core / capability / companion / adapter and storage modes | How freeze is coded |
| `CANON-ART-OP` | `findings/P01/operation-contract.md` — outcome algebra, context fields, family census | Receipt tables, HTTP status |
| `CANON-ART-IDEM` | `findings/P01/idempotency-replay.md` — key, fingerprint, receipt states, replay visibility | Savepoints, TTL numbers |
| `CANON-ART-ORDER` | `findings/P01/ordering-read-recovery.md` — four positions | Sequence, lock, index, page size |
| `CANON-ART-DELIV` | `findings/P01/delivery-visibility.md` — tiers, revocation, event identity | Broker, outbox schema, lease |
| `CANON-ART-SURF` | `findings/P01/surface-contract-matrix.md` — one meaning per exposed family, `SURF-*` | Route renames, OpenAPI file |
| `CANON-ART-UX` | `findings/P01/reference-scenarios.md` — UX01–UX07 traces | A passing runtime receipt |
| `CANON-ART-SK` | `findings/P01/api-sketches.md` — illustrative `SK-*` shapes | A second wire contract |
| `CANON-ART-DOWN` | `findings/P01/downstream-contract.md` — P02–P08 obligations | Phase design |

## Decision disposition

Status is one of `affirmed`, `refined`, `superseded`, `deferred to named phase`,
`owner decision required`. Evidence is the owning row, not a copy of it.

| ID | Disposition | Owning artifact | Evidence | Consequence |
|:--|:--|:--|:--|:--|
| `CANON-D01` | affirmed | `decisions/D01.md` | `CANON-ART-BOUND` boundary rows; Q-P01-005, Q-P01-009 | Core target stays the core-boundary document. Bytes still in `packages/core` do not move the boundary. Move is P09. |
| `CANON-D02` | deferred to named phase | `findings/P00/compatibility-mode.md` | Q-P01-025; `decisions.md` D02 row | Mode is `migration/deprecation`. P01 does not reopen it. `zero-legacy` needs the P00.3 reopen set. No new `decisions/D02.md` in P01. |
| `CANON-D03` | deferred to named phase | `findings/P00/downstream-inputs.md` P01 row D03 | Q-P01-030; `decisions.md` D03 row | PostgreSQL is the correctness DB. SQLite is the simple/test profile. Library floor stays `php ^8.2`. MySQL is not a support promise. P02.1 records cells. Pest 4 must not raise the floor. No new `decisions/D03.md` in P01. |
| `CANON-D04` | affirmed | `decisions/D04.md` | `CANON-ART-LANG` CH-201, CH-204; Q-P01-001–004 | Panel, Actor, Membership, Viewer, Forum Topic, Forum Post have one meaning each. |
| `CANON-D05` | affirmed | `decisions/D05.md` | `CANON-ART-BOUND` registration section; Q-P01-008 | Registration, validation, freeze, use. Closed extension enums are forbidden. |
| `CANON-D06` | affirmed | `decisions/D06.md` | `CANON-ART-BOUND` storage modes; Q-P01-006, Q-P01-007 | Dedicated storage or a named alias. Shared isolation is unsupported and fails closed. |
| `CANON-D07` | affirmed | `decisions/D07.md` | `CANON-ART-OP` context and stages; Q-P01-010, Q-P01-011 | One immutable Operation Context. Marker interface is not a ran stage. |
| `CANON-D08` | affirmed | `decisions/D08.md` | `CANON-ART-IDEM`; Q-P01-012, Q-P01-015 | Completion is the committed receipt. A cache claim is not completion. |
| `CANON-D09` | affirmed | `decisions/D09.md` | `CANON-ART-IDEM` replay visibility; Q-P01-013 | Replay returns the current allowed projection, not a second mutation. |
| `CANON-D10` | affirmed | `decisions/D10.md` | `CANON-ART-ORDER` Positions; Q-P01-016–019 | History, seek, private read, and recovery are four positions. Strict no-false-read is not claimed. |
| `CANON-D11` | affirmed | `decisions/D11.md` | `CANON-ART-DELIV` Tiers; Q-P01-020–022 | `core-only`, `best-effort-realtime`, `durable-delivery`. External exactly-once is not promised. |
| `CANON-D12` | affirmed | `decisions/D12.md` | `CANON-ART-DELIV` Revocation; Q-P01-023, Q-P01-024 | Command-time authorization stands. Later reads use current Viewer rights. Already-sent bytes are not recalled. |
| `CANON-D13` | affirmed | `decisions/D13.md` | `CANON-ART-SURF`; Q-P01-026, Q-P01-032 | One meaning per exposed family. Existing envelopes stay until P07 proves a change. OpenAPI 3.1 is not adopted here. |
| `CANON-D14` | refined | `decisions/D14.md` | `CANON-ART-SURF` `SURF-DELTA-04`; Q-P01-027 | Expected revision is required for the named families. `decisions.md` still lists LWW as a possible later alternative. The accepted record does not accept LWW for any of those families. |
| `CANON-D15` | deferred to named phase | `findings/P01/surface-contract-matrix.md` `SURF-D15` | Q-P01-028; `decisions.md` D15 row | Not an accepted record. Constrained default: shared event data and the Viewer projection are different audiences. Owners: P07.4, P08.1, P07.1. |

D02, D03, and D15 have no `decisions/Dnn.md`. That absence is the disposition above, not an
unresolved fork. Generated `decisions/_current.md` lists D01 and D04–D14 as `accepted`.
Generated `open-questions.md` has no decision-log rows.

## Foundation and scenario trace

Owning semantics stay in `foundation.md` and the artifact named here. P01 does not rewrite
the foundation.

| ID | Owning P01 artifact | Disposition |
|:--|:--|:--|
| `CANON-F01` | `CANON-ART-LANG` trust boundaries; `CANON-ART-OP` context | affirmed by D04, D07 |
| `CANON-F02` | `CANON-ART-BOUND` registration, validation, freeze, use | affirmed by D05 |
| `CANON-F03` | `CANON-ART-OP` command census; `CANON-ART-SURF` family matrix | affirmed by D13. One operation identity. Incidental JSON is not that identity |
| `CANON-F04` | `CANON-ART-OP` mandatory stages | affirmed by D07 |
| `CANON-F05` | `CANON-ART-BOUND` storage modes; `CANON-ART-DELIV` | affirmed by D06, D11 |
| `CANON-F06` | `CANON-ART-IDEM` | affirmed by D08, D09. N01 and N03 stay `confirmed-static` |
| `CANON-F07` | `CANON-ART-ORDER` | affirmed by D10. N10 stays a hypothesis until P05 |
| `CANON-F08` | `CANON-ART-DELIV` | affirmed by D11, D12. N02 and N08 stay open until their proof rows |
| `CANON-F09` | `CANON-ART-SURF`; `CANON-ART-SK` is illustrative only | affirmed by D13, D14. D15 stays deferred |
| `CANON-F10` | `CANON-ART-LANG` | affirmed by D04. CH-202 rename is P09, not a second glossary |
| `CANON-F11` | `CANON-ART-BOUND` | affirmed by D01 |
| `CANON-F12` | `CANON-ART-OP` authorization timing; `CANON-ART-DELIV` revocation | affirmed by D12. Webhook/SSRF proof is not closed in P01 |
| `CANON-F13` | none in P01 | deferred to named phase P10. This index invents no metric |
| `CANON-F14` | `findings/P00/compatibility-mode.md`; `CANON-ART-SURF` `SURF-DELTA-06` | D02 and D03 stay deferred as above. The snapshot gate is P02.4, not a missing SemVer policy |
| `CANON-UX01` | `CANON-ART-UX` UX01; `CANON-ART-BOUND` UX01 row | core-only, no Redis/queue/WebSocket required |
| `CANON-UX02` | `CANON-ART-UX` UX02; `CANON-ART-ORDER` UX02; `CANON-ART-DELIV` UX02 | retry identity is D08, not the history tuple |
| `CANON-UX03` | `CANON-ART-UX` UX03; `CANON-ART-BOUND` UX03 row | two Panels, dedicated storage. Not tenants |
| `CANON-UX04` | `CANON-ART-UX` UX04; `CANON-ART-LANG` CH-204 | forum commands stay companion-owned |
| `CANON-UX05` | `CANON-ART-UX` UX05; `CANON-ART-LANG` CH-201 | implementer API uses the frozen nouns |
| `CANON-UX06` | `CANON-ART-UX` UX06; `CANON-ART-DELIV` UX06 | committed receipt survives a lost caller response |
| `CANON-UX07` | `CANON-ART-UX` UX07; `CANON-D02` | upgrade stays under `migration/deprecation` |

## Named proof links

These are pointers. The obligation text lives in the cited row of
`findings/P01/downstream-contract.md`.

| Source | Downstream row |
|:--|:--|
| CH-201 | `P01→P07-CH201`, `P01→P09-CH202` |
| CH-204 | `P01→P08-CH204` |
| N02 | `P01→P06-N02` |
| N03 | `P01→P04-N03` |
| N08 | `P01→P07-N08` |
| N10 | `P01→P05-N10` |

## Contradiction scan

Checked pairs. Each one has a single owner. None is left as a silent second meaning.

| ID | Pair | Result | Owner |
|:--|:--|:--|:--|
| `CANON-X-ACTOR-VIEWER` | Actor versus Viewer | Different facts about one person. Viewer is not a stored identity. | `CANON-ART-LANG` CH-201-Actor, CH-201-Viewer; D04 |
| `CANON-X-ACCEPT-DELIVER` | Accepted versus delivered | A committed receipt accepts the mutation. A broadcast is not acceptance. `durable-delivery` is at-least-once and is not exactly-once. | D08; `CANON-ART-DELIV` Tiers; D11 |
| `CANON-X-PAGE-RECOVERY` | Pagination versus recovery | The history seek cursor is not the private read position and not the recovery checkpoint. | `CANON-ART-ORDER` Positions; D10 |
| `CANON-X-MESSAGE-POST` | Message versus Forum Post | Forum Post is the public name of a Message. Identity is the message id. No second message store. | `CANON-ART-LANG` CH-204-Post; D04 |
| `CANON-X-D12-TIMING` | P01.3 handoff said D12 was not yet a full record | Superseded as a status note by the accepted record. The operation constraints match that record. | `decisions/D12.md`. `operation-contract.md` is not a second disposition |
| `CANON-X-D14-LWW` | Registry alternative allows LWW with a UX trace and a test | Refined: no listed family accepts LWW in the accepted record. A later item may accept it only for one named operation, with a UX trace and a test. | `decisions/D14.md` |
| `CANON-X-BOT-TABLE` | Ledger note that people and bots stay in separate tables | Words: a bot is an Actor (`ChatAgent`); the adapter is not the Actor. Mixed participant morph is not the default. Table layout is not chosen here. | `CANON-ART-LANG` example 3; D04 |

Unresolved silent conflicts: none.

## Unknowns

Each row has a default, the missing evidence, whether it blocks, and an owner.
None of them is a second semantic owner.

| ID | Gap | Default | Evidence still missing | Blocks | Owner |
|:--|:--|:--|:--|:--|:--|
| `CANON-U-PRIVATE` | Private consumer installs | Keep `migration/deprecation`. Do not infer zero users. | Dated owner confirmation, authenticated empty release lists, continued registry not-found. Same set as `OQ-P00-01` | Does not block P01 close or P02. Blocks `zero-legacy` and a free public rename | P00.3 reopen |
| `CANON-U-GH` | Authenticated GitHub release and Packages lists | Treat 404/401 as `inaccessible` | Authenticated HTTP 200 lists. Same as `OQ-P00-02` | Does not block P01. Blocks “no GitHub package exists” | P00.3 reopen or P12 publication prep |
| `CANON-U-D15` | Shared event versus Viewer projection, and extension schema version versus entity revision | `SURF-D15` constrained default: they are different. One HTTP resource is not the broadcast serializer | P07.4 shared payload that omits viewer-only fields; P08.1 companion split; P07.1 TS generation only after a drift check | Does not block P02–P06. Blocks treating those pairs as one field | P07.4, P08.1, P07.1 |
| `CANON-U-NOFALSE` | Strict no-false-read under late commits | Not claimed. A stable tuple may order history. A late commit may appear behind messages already seen and is not marked read by that | Two-session measurement named `OB-P01.4-LATE-COMMIT` | Does not block P01 or P02. Blocks a no-false-read claim | P05.1, P05.3 |

N01, N03, N04, N02, and N08 are confirmed-static or open proofs. They are obligations in
the downstream contract, not open semantic choices.

## Change control

A later change to a `CANON-*` fact requires a new decision record and an enumerated
consumer delta in `findings/P01/downstream-contract.md`. A downstream phase must not
silently reinterpret a row. `decisions.md` is the design-default registry. Where an
accepted `decisions/Dnn.md` refines it, the accepted record is the owner.

## Must not infer

- Source inspection is not a runtime proof. `confirmed-static` stays that label until the named proof row passes.
- A history seek cursor is not sync and is not a read watermark.
- A committed receipt is not current visibility and is not a delivery receipt.
- An optional capability is not a core dependency. Forum, poll, voice, broker, and presence are not required for UX01.
- An external standard (Matrix, Stripe, OpenAPI, RFC 9457, CloudEvents) is not an automatic compatibility change.
- Empty tags, registry not-found, and inaccessible GitHub routes are not proof of zero users.
- Missing `where(panel)` on dedicated tables is not proof of a shared-table leak.
- A cache claim is not completion. A broadcast is not acceptance. Already-sent bytes are not recalled.
