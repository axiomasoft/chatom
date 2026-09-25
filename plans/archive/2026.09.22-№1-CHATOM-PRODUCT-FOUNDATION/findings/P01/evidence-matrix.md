# P01.1 evidence matrix

Finite question census for P01. This file does not decide Chatom semantics. Later items
choose using these rows. Chat history is not a source.

Bindings: product HEAD `f87659ffcadb869dc8770ea1045f39c535e3c05c`; compatibility
`migration/deprecation`; P00 index `findings/P00/baseline-register.md`.

Status of claims: **fact** (repository or verified primary), **product choice** (D-default
still open for P01.2+), **hypothesis** (P00 static, no runtime), **implementation option**
(later phase). External used claims are `RAG:✅` with official URL; repository claims `RAG:—`.

Sufficiency: `choose` = enough to pick the D-default or a documented alternative;
`bounded-unknown` = choose only after named evidence; `consume-P00` = P00 already closed
the fact, P01 must not reopen it as a free variable.

## A — language / identity

| ID | Question | Local evidence `RAG:—` | External | Alternatives | Constraint | Owner | Sufficiency | Confidence |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| Q-P01-001 | What is `Panel` in public language? | D04; `docs/architecture/core-boundary.md` panels as extension point; `B-FINDING-F01`; CH-201 | none required | Keep Panel as storage/isolation definition; rename for DX; ChatTenant | ChatTenant rejected without a real tenant contract (D04). C06 forbids infering shared-table tenancy from missing `where(panel)`. | P01.2 | choose | high |
| Q-P01-002 | Actor vs Membership vs Viewer vs User? | D04; philosophy “generic thread-and-message engine”; F01/F02; mixed_participants is a later morph option in schema notes, not a P00 runtime fact | none required | Canonical Actor/Membership/Viewer; collapse Viewer into Actor; morph participants now | Do not invent mixed morph as default. People vs bots stay separate tables per archived D10 unless P01.2 records otherwise. | P01.2 | choose | high |
| Q-P01-003 | Channel vs Forum Topic vs Post vs Message? | D04 Forum Post is a Message projection; CH-204; `B-PKG-php-forum`; UX04 | none required | 1:1 Channel sidecar; new Topic identity | New Topic identity not needed if sidecar is 1:1 (D04). | P01.2 | choose | high |
| Q-P01-004 | Which glossary terms freeze before code? | CH-201; UX05; `B-FINDING-CH-201` | none | Freeze Panel/Actor/Membership/Viewer/Channel/Message/capability now; delay until P09 rename | Migration/deprecation (C05) applies to public names. | P01.2 | choose | high |

## B — domain / capability boundaries

| ID | Question | Local evidence `RAG:—` | External | Alternatives | Constraint | Owner | Sufficiency | Confidence |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| Q-P01-005 | Compact core vs current `packages/core` bytes? | D01; C03; N06; PD-CORE-SPLIT; core-boundary module map (attachments/presence/search/outbox still in core) | none | Bring code to the document; rewrite the document to match code; postpone split | “Already written” is not an argument (D01). F11. | P01.2 | choose | high |
| Q-P01-006 | Dedicated tables vs shared isolation? | D06; C06; CH-006; `B-FINDING-C06` | S26 constraints `D` (composite FK as *possible* shared-scope mechanism, not a requirement); S33 remains `P` unused | Dedicated fail-fast; comprehensive shared scoping; named aliases of one storage boundary | Missing `where(panel)` ≠ leak on dedicated tables. Next proof P03.3. | P01.2 | choose | high |
| Q-P01-007 | Connection identity vs global outbox? | D06; N07 hypothesis; A05; F05; `B-FINDING-N07` | S06 outbox `D` (atomic intent, consumer idempotency) | Same-connection delivery intent; trusted global integration bus | Global outbox does not promise ACID with panel DB (D06). N07 is hypothesis. | P01.2 / P06.1 | choose default; runtime P06 | medium |
| Q-P01-008 | Typed core keys vs open extension names? | D05; CH-205; F02; config `packages/core/config/chatom.php` | S05 Octane `D` (lifecycle hazards) | Typed core + namespaced extensions; fully closed enums; generic map at runtime | Closed enums for extensions forbidden (D05). Config cache must not need live DB. | P01.2 / P03.1 | choose | high |
| Q-P01-009 | What stays a companion domain (forum/poll/voice)? | D01; F11; `B-PKG-php-forum/poll/voice`; poll/voice have no HTTP routes (`PS-ROUTES-POLL/VOICE`) | none | Keep companions optional; fold poll/voice into core | L0 consumer must not pay companion infrastructure (philosophy compactness). | P01.2 | choose | high |

## C — operation / outcome / replay

| ID | Question | Local evidence `RAG:—` | External | Alternatives | Constraint | Owner | Sufficiency | Confidence |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| Q-P01-010 | Is request/job `scoped` enough for nested send? | C07; CH-001; F01/F02; D07 | **RAG:✅** P01-S03 Laravel 12 container 2026-09-23: `scoped` flushed on new request/job lifecycle, not on nested `make()` | Explicit OperationContext; container `instance` mutation; ambient helper | Marker interface / scoped binding is not nested isolation (C07). P03.2 owns proof. | P01.3 | choose | high |
| Q-P01-011 | Which pipeline stages are mandatory? | D07; F04; CH-004; core-boundary nine core pipes | none | Fixed core order with named companion anchors; fully replaceable pipeline | Full replacement without mandatory-stage checks rejected (D07). | P01.3 | choose | high |
| Q-P01-012 | Idempotency: intent receipt vs cache claim? | D08; N03 confirmed-static; F06; A04 | **RAG:✅** P01-S04 Matrix v1.16 txnId 2026-09-23 (retry identity comparison only); S08 Stripe `D`; S07 remains `P` unused as sole ground | Durable scoped key + fingerprint; cache-only claim; copy Stripe TTL | Cache claim is coordination, not completion (D08). Matrix protocol is not required. | P01.3 | choose | high |
| Q-P01-013 | Replay: current projection vs original response? | D09; F06 | S08 Stripe `D` (example only) | Current allowed projection; exact response snapshot | Exact snapshot has retention/privacy cost (D09). Visibility change ≠ new mutation. | P01.3 | choose | high |
| Q-P01-014 | Unique-violation path after PG abort? | N01 confirmed-static; F06; CH-002 | S01 `D`; S03 Laravel createOrFirst `D` | Savepoint + named constraint; treat 25P02 as success | Hypothesis until P02.3. P01 must not call it `confirmed-runtime`. | P01.3 / P04.2 | choose constraint | high |
| Q-P01-015 | Same-key different-intent conflict? | CH-003; D08 fingerprint; F03/F06 | S08 parameter mismatch `D` | Conflict outcome; last-write; silent ignore | Outcome tagged union in execution-blueprints P01.3. | P01.3 | choose | medium |
| Q-P01-016a | Command identity vs HTTP/event identity? | F03; CH-101; A03 | none | One operation identity mapped to transports in P07 | Do not freeze incidental JSON as the identity. | P01.3 / P07.1 | choose | medium |

## D — ordering / read / recovery

| ID | Question | Local evidence `RAG:—` | External | Alternatives | Constraint | Owner | Sufficiency | Confidence |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| Q-P01-016 | Display order vs commit visibility? | D10; N10 hypothesis; F07; `B-FINDING-N10` | **RAG:✅** P01-S01 PG16 isolation; **RAG:✅** P01-S02 sequences not commit order; S02 `current` superseded for version by P01-S01; S13 UUIDv7 `D` is generation time not commit | Separate axes; tuple `(created_at,id)` as total order; sequence as watermark | Tuple-only is a limited semantics that must be scored against UX02, not accepted silently (D10). Mechanism remains P05. | P01.4 | choose | high |
| Q-P01-017 | Private read watermark monotonicity? | D10; N04 confirmed-static; CH-008; A10; UX02 | S12 Laravel cursor pagination `D` (unique order, not incremental sync) | Monotonic private watermark; allow backward cursor; unknown `up_to` → latest | Unknown target must fail, not jump to latest, if F07/UX02 require no false-read. Proof P05.5. | P01.4 | choose | high |
| Q-P01-018 | Recovery cursor vs history pagination? | D10; F07; F08; N08 | S14 Matrix sync `D` comparison; S15/S16 Zulip `P` unused as sole ground | Distinct recovery snapshot/checkpoint; one cursor for all | Incremental log is not required for L0; correct reconciliation is (research synthesis). | P01.4 | choose | high |
| Q-P01-019 | Late-commit / no-false-read? | D10; UX02; F07 | P01-S01 Repeatable Read snapshot ≠ serial history | Commit-compatible per-channel order; documented limited tuple semantics | P05 owns mechanism with contention evidence. | P01.4 / P05.1 | choose default | medium |

## E — delivery / visibility

| ID | Question | Local evidence `RAG:—` | External | Alternatives | Constraint | Owner | Sufficiency | Confidence |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| Q-P01-020 | Durable intent vs exactly-once fan-out? | D11; C08; CH-106; N02; F05/F08; UX06 | S06 `D`; S11 Stripe webhooks `D` (duplicates expected) | No duplicate delivery intent + retry/dedup; exactly-once network | Exactly-once external delivery is forbidden as a promise (D11, C08). Proof P06.1–P06.2. | P01.4 | choose | high |
| Q-P01-021 | Best-effort realtime without recovery? | D11; N08; F08; UX02 | none | Realtime only with working recovery; durable broker as L0 | Broker must not be an L0 dependency (D11). | P01.4 | choose | high |
| Q-P01-022 | Presence / typing durability? | D11; core-boundary presence as companion; F08 | none | Ephemeral; durable presence | Presence/typing stay ephemeral (D11). | P01.4 | choose | high |
| Q-P01-023 | Mutation authz vs later viewer content? | D12; F12; A08; F08 | S21 OWASP authz `D` | Command authz + current-rights projection; rollback mutation on later revoke | Mutation does not roll back because of later revocation (D12). | P01.4 / P01.5 | choose | high |
| Q-P01-024 | Revocation vs already-sent bytes? | D12; F08 | S11 `D` | Suppressed delivery as observable outcome; promise to unsend network bytes | Do not promise to undo already-sent bytes (D12). Stale snapshot must not resurrect revoked data. | P01.4 | choose | high |

## F — public-surface compatibility

| ID | Question | Local evidence `RAG:—` | External | Alternatives | Constraint | Owner | Sufficiency | Confidence |
|:--|:--|:--|:--|:--|:--|:--|:--|:--|
| Q-P01-025 | Compatibility mode for P01 naming/API? | D02 closed; C05; CH-202; UX07; `P00-MODE` | none | Consume `migration/deprecation`; switch to `zero-legacy` | Empty tags ≠ zero users. Aliases not chosen from empty tag list. | P01.2 / P01.5 | consume-P00 | high |
| Q-P01-026 | OpenAPI / RFC 9457 / CloudEvents? | D13; F09; F10; PS-ERRORS / PS-ENVELOPE | S17 RFC 9457 `D`; S19 OpenAPI 3.1.1 `D`; S20 CloudEvents 1.0.2 `D`; S18 RFC 9110 `D` | Schema-first + keep envelope; mandatory Problem Details; mandatory CloudEvents | Two mandatory error/event forms “for the standard” rejected (D13). OpenAPI 3.1 is a candidate after toolchain check. | P01.5 / P07.1 | choose | high |
| Q-P01-027 | Optimistic concurrency vs LWW? | D14; F09 | S18 If-Match `D` | Optimistic for edits/moderation; LWW per operation with UX+test | HTTP If-Match and domain revision must mean one precondition (D14). | P01.5 / P07.3 | choose | high |
| Q-P01-028 | Shared event payload vs viewer projection? | D15; F08; F09; N08 | S20 `D` envelope vs data | Separate shared/viewer; one HTTP resource as broadcast serializer | One HTTP Resource as broadcast serializer rejected (D15). | P01.5 / P07.4 | choose | high |
| Q-P01-029 | SemVer policy vs missing snapshot gate? | C02; N06; CH-302; PS-SNAPSHOT; PD-SNAPSHOT; F10; F14 | S41 SemVer `P` (lead only) | Keep policy; P02.4 builds gate | Missing CI ≠ missing policy (C02). | P01.5 / P02.4 | choose | high |
| Q-P01-030 | PHP floor vs Pest 4 lock? | D03; N05; F14; `B-SUPPORT-php-8.2` | S29 Pest 4 `D/L` | Keep `^8.2` floor; raise floor | Pest 4 must not raise the library floor (D03). P02.1 evidences cells. | P01.6 consume / P02.1 | consume-P00 | high |
| Q-P01-031 | Facade list vs PinService / Typing / Presence? | PD-FACADE-LIST; PS-SERVICES; F10 | none | Classify keep/rename/drop under SemVer | Do not treat unmarked methods as `@api`. | P01.5 / P07.1 | choose | medium |
| Q-P01-032 | JSON number identity for IDs? | F10; resources exist | S34 MDN MAX_SAFE_INTEGER `D` | String IDs on the wire | JS number is not a safe id type. | P01.5 / P07.3 | choose | high |

## Coverage

| Required ID | Q rows |
|:--|:--|
| D01 | Q-P01-005, Q-P01-009 |
| D02 | Q-P01-025 |
| D03 | Q-P01-030 |
| D04 | Q-P01-001, Q-P01-002, Q-P01-003 |
| D05 | Q-P01-008 |
| D06 | Q-P01-006, Q-P01-007 |
| D07 | Q-P01-010, Q-P01-011 |
| D08 | Q-P01-012, Q-P01-015 |
| D09 | Q-P01-013 |
| D10 | Q-P01-016, Q-P01-017, Q-P01-018, Q-P01-019 |
| D11 | Q-P01-020, Q-P01-021, Q-P01-022 |
| D12 | Q-P01-023, Q-P01-024 |
| D13 | Q-P01-026 |
| D14 | Q-P01-027 |
| D15 | Q-P01-028 |
| F01 | Q-P01-001, Q-P01-002, Q-P01-006, Q-P01-010 |
| F02 | Q-P01-002, Q-P01-008, Q-P01-010 |
| F03 | Q-P01-015, Q-P01-016a |
| F04 | Q-P01-011 |
| F05 | Q-P01-007, Q-P01-020 |
| F06 | Q-P01-012, Q-P01-013, Q-P01-014, Q-P01-015 |
| F07 | Q-P01-016, Q-P01-017, Q-P01-018, Q-P01-019 |
| F08 | Q-P01-018, Q-P01-020, Q-P01-021, Q-P01-023, Q-P01-024, Q-P01-028 |
| F09 | Q-P01-004, Q-P01-026, Q-P01-027, Q-P01-028 |
| F10 | Q-P01-026, Q-P01-029, Q-P01-031, Q-P01-032 |
| F14 | Q-P01-025, Q-P01-029, Q-P01-030 |

F11–F13 and UX01–UX07 are not required for this item’s D/F census; they remain reachable from P00 `B-FINDING-*` and are owned by P01.2/P01.5.

## Contradictions with P00

None hidden. Documented residuals: N01–N04/N07/N10 are not `confirmed-runtime`; C06/C07/C08 keep P03.3/P03.2/P06.1–P06.2 owners; mode stays `migration/deprecation`.

## Stop rule

Every required D/F row has a Q with local evidence, bounded alternatives, owner and sufficiency. External claims actually used in this ledger are P01-S01–P01-S04 (`RAG:✅`) plus pre-verified S01/S03/S06/S08/S11–S14/S17–S21/S26/S29/S34. No source-count quota. No product code.
