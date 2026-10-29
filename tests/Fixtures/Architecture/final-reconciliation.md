# Prepared conformance reconciliation

Preparation only: final qualification, the independent final phase review and coordinator closure have not run here.

The canonical 138-row map is `invariants.json`: T01–T56, A1–A25 and Q1–Q57. Each row preserves its audit line range, selected guarantee, disposition, current code sources, exact positive/negative proof references, implementation owners, proof owner and phase gate. Q rows link to the corresponding answer in ADR-0011. Owner assignments follow the supplied audit-disposition/proof-ownership contract, including P5.3 for T06 and P6.4 final assurance for T54–T56. Historical statuses and receipt prose are retained; adding owner metadata does not assert a new run.

Semantic registry diff in this preparation:

- Add the exact implementation/proof/gate map for every ID; preserve all 138 IDs, selected contracts and dispositions.
- Replace placeholder T54–T56 proof selectors with selected-contract and raw/correction cases that actually exist. Keep them planned pending real P6.2 proofs. P6.4 remains `phase_gate`/`final_assurance_owner`, outside `remaining_owners`; qualification does not depend on the future review.
- Bind A25 to the frozen-baseline regression in PackageGraphTest and the shared ArchitectureConformanceTest controls. Its focused legal/shrinking and widened-snapshot cases pass; mark A25 verified.
- Add required qualification environment categories and the five historical phase-envelope inputs. P6.4 provides the sixth envelope after qualification; no placeholder receipt is substituted.
- Recompute the registry digest with the established `--update-digest` command after these semantic changes.

There are 128 verified rows and 10 planned rows. A verified row records its owned implementation/proof state; final qualification still requires actual immutable raw runs on the frozen SHA. The remaining planned rows are:

| IDs | Remaining proof or limitation |
| --- | --- |
| T28 | Existing selected dependency cases remain named; the inherited P5.4 proof/status reconciliation is still outstanding. |
| T38 | Cross-cutting final conformance/phase assurance remains outstanding. |
| T42, T43, T44, T46 | Final consumer, environment and delivery qualification on the frozen source SHA. Historical receipts retain their original SHA. |
| T48 | Matched Forum query/latency/lag/rerank/backlog observations remain inconclusive; no invented measurements or limits. |
| T54, T55, T56 | Prepared gates and concrete controls exist; final qualification and independent phase assurance are still required. |

The selected product is a protocol/safety kernel plus the measured base chat domain. Reactions/Pins/Mentions and dependency-free drivers remain in core. Prepare/Validate normalization and real actor-API route groups are deliberate audit adaptations. The retained public ORM compatibility is host-only, explicitly deprecated, and subject to the existing release policy. First-party code uses the bounded typed seams.

Required integrations have durable local intent and at-least-once delivery with stable identity; remote effects are eventual, not cross-database atomic or exactly once. Presence/typing/UI hints remain best effort. Kernel-only distribution, arbitrary policy-to-SQL translation, automatic populated-space identity migration, speculative route scopes, a Forum React adapter and a new calendar SLA are outside the selected guarantees. ADR-0011 and core-boundary explain these limits without reducing a guarantee to a green row.

Closure protocol is ready for real evidence: v1 direct approval remains exact-SHA/exact-bundle; v2 preserves the immutable raw verdict and reviewed bindings separately from accepted bindings. A single correction packet must account for every changed path, confirmed finding, native author, fresh positive/negative proof and unchanged dependency fingerprint. Every required final receipt must observe the accepted SHA. A fresh Sonnet/high final session differs from all historical/correction writer sessions; matching the historical P1 model family alone is permitted. Preparation does not claim that reviewer has approved a future candidate.

The correction of reproduced findings F1–F5 strengthens the evidence input: canonical committed twin manifests plus structured detector/JUnit results replace arbitrary PASS substrings; required jobs name actual commands, full native suite inventories, PHPStan JSON and applicable server scenarios; historical corrected phases require a preserved raw review and bounded correction receipt. Git HEAD and clean source are mandatory, including when `--source-sha` is supplied. No production proof receipt or historical observed SHA is invented or reassigned by these synthetic protocol tests.
