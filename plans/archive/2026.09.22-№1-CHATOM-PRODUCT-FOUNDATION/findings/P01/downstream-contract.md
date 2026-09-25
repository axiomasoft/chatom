# P01 downstream contract

Finite inputs for P02–P08. Row text lives in the owning artifact named by
`findings/P01/canon-index.md`. This file lists the row IDs a phase must consume,
what it must not assume, what proof closes the obligation, and what mechanism it
may still choose.

Change control: a phase that needs a different meaning opens a new decision and
lists the consumer delta here. It does not reinterpret a row in place.

P00 inputs in `findings/P00/downstream-inputs.md` still apply. This file does not
replace them.

## P02 — evidence harness

Required rows: `CANON-D02`, `CANON-D03`, `CANON-F14`, `CANON-UX07`, Q-P01-029,
Q-P01-030, `SURF-DELTA-06`.

| ID | Obligation | Forbidden assumption | Expected proof | Mechanism freedom |
|:--|:--|:--|:--|:--|
| `P01→P02-FLOOR` | Library floor stays `php ^8.2`. PostgreSQL is the correctness DB. SQLite is the simple/test profile. MySQL is not a support promise | Pest 4 lock raises the floor. A MySQL comment is a tested platform. A missing cell is a pass | Packed-consumer support rows with absence recorded as absence | How the matrix is printed |
| `P01→P02-STATIC` | N01–N04 and the CH-001–CH-008 paths that need a reproducer stay `confirmed-static` until a commit-bound run says otherwise | Source inspection is `confirmed-runtime`. P02 fixes product code | Known-red ledger, owner, and promotion rule on HEAD `f87659f` | Barrier and fixture layout |
| `P01→P02-SNAP` | SemVer policy exists. The public-surface snapshot gate does not | `api-snapshot.md` is an implemented check. OpenAPI is that gate | P02.4 generator, golden file, and CI, plus a negative control | Generator choice |

## P03 — context, compile, isolation

Required rows: `CANON-D01`, `CANON-D05`, `CANON-D06`, `CANON-D07`, `CANON-F01`,
`CANON-F02`, `CANON-F04`, `CANON-UX01`, `CANON-UX03`, `CANON-UX05`.

| ID | Obligation | Forbidden assumption | Expected proof | Mechanism freedom |
|:--|:--|:--|:--|:--|
| `P01→P03-CTX` | Every mutation, nested call, and re-entering job gets one immutable Operation Context: Actor, Panel, Connection name, required capabilities, policy inputs. System execution is an explicit system Actor | Container `scoped` or a marker interface isolates nested send | A nested send cannot see another operation's mutable state. A job is authorized again at execution | How the context object is passed |
| `P01→P03-FREEZE` | Definitions follow registration, validation, freeze, use. Core keys are typed. Extension ids stay namespaced and open. Config cache does not need a live database | A closed enum of future extensions. A generic map left unchecked at runtime | Unknown core key fails closed. Freeze survives config cache without a database | Compiler internals |
| `P01→P03-STORE` | Supported isolation is dedicated storage or a named alias of one boundary. Shared isolation fails closed. A delivery intent, when enabled, commits on that connection | A discriminator column isolates. A global outbox is ACID with the panel database. Missing `where(panel)` on dedicated tables proves a leak | Two Panels with equal channel ids do not share a row. A shared-table configuration fails before work | Table prefix and connection name |

## P04 — command receipt

Required rows: `CANON-D08`, `CANON-D09`, `CANON-ART-OP`, `CANON-ART-IDEM`,
`CANON-UX02`, `CANON-UX06`.

| ID | Obligation | Forbidden assumption | Expected proof | Mechanism freedom |
|:--|:--|:--|:--|:--|
| `P01→P04-RECEIPT` | Same key and same fingerprint is one attempt (`in_flight`, `committed`, `rolled_back`). Same key and a different fingerprint is `conflict` and writes nothing. Replay does not create children, counters, or a second delivery intent | A cache claim is completion. The original HTTP body is the default replay. `25P02` is success | Retry after a committed send returns one message. A fingerprint mismatch writes nothing. N01 stays `confirmed-static` until the savepoint path passes | Receipt table, TTL, serializer |
| `P01→P04-N03` | N03: extension actions use the same receipt rules as send. Rollback of a cache claim is not a domain rollback. Viewer replay follows current rights (D08, D09, D12) | Only `message.send` is idempotent. A replay walks post-persist pipes again (`OB-P01.3-REPLAY-PIPES`) | P04.4 extension action: collision, rollback, and replay projection. N03 stays open until that passes | Extension payload shape |
| `P01→P04-KEY` | The idempotency scope includes the Actor. A channel-wide client key is not isolation between two Actors (`OB-P01.3-SEND-KEY-SCOPE`) | The current `(channel_id, client_message_id)` index is the finished key | The recorded key contains the Actor namespace and id | Migration shape |

## P05 — positions and transitions

Required rows: `CANON-D10`, `CANON-D14`, `CANON-ART-ORDER`, `CANON-UX02`,
`CANON-U-NOFALSE`.

| ID | Obligation | Forbidden assumption | Expected proof | Mechanism freedom |
|:--|:--|:--|:--|:--|
| `P01→P05-N10` | N10: history display, seek cursor, private read position, and recovery checkpoint stay four positions. Timestamps, sequences, and UUIDv7 are not commit order | A stable `(created_at, id)` tuple is strict no-false-read. One stored field is all four positions | `OB-P01.4-LATE-COMMIT`: later commit, earlier tuple, history shows it, the read mark does not treat it as read. Contention is measured before any no-false-read claim | Sequence, lock order, index |
| `P01→P05-READ` | The private mark moves only forward, only for that Viewer, only in that channel. Unknown, foreign, deleted, or expired target does not move it and is not the latest message | An unknown `up_to` jumps to the latest message | `OB-P01.4-READ-MONOTONIC`. N04 stays open until it passes | Watermark column |
| `P01→P05-REV` | The D14 families require the revision the caller read. Missing revision is `invalid_intent`. A stale revision is `conflict` / `stale_revision`. Natural-key families (reaction, pin, membership add, mark-read, vote) do not use a revision to decide overwrite | Last-write-wins is the default. If-Match is a second clock | Stale edit writes nothing. A repeat reaction is `unchanged` | Where the revision integer lives |

## P06 — delivery and recovery

Required rows: `CANON-D06`, `CANON-D11`, `CANON-D12`, `CANON-ART-DELIV`,
`CANON-UX02`, `CANON-UX06`.

| ID | Obligation | Forbidden assumption | Expected proof | Mechanism freedom |
|:--|:--|:--|:--|:--|
| `P01→P06-TIER` | `core-only` needs no broker. `best-effort-realtime` is valid only with scoped snapshot recovery. `durable-delivery` stores one intent with the mutation and is at-least-once. Presence and typing are ephemeral | A broker is an L0 dependency. External exactly-once. A broadcast accepts the command | `OB-P01.4-CORE-WITHOUT-REALTIME`. `OB-P01.4-REALTIME-NEEDS-RECOVERY` | Adapter and wake-up queue |
| `P01→P06-N02` | N02: a crash after the domain commit must not lose the intent, and a crash during fan-out must not create a second domain mutation. Finding the work does not depend on a queue row that was never written | One domain event is one fan-out. A queue enqueue is the liveness owner | `OB-P01.4-CLAIM-WINDOW`. N02 stays open until it passes | Lease and destination-row shape |
| `P01→P06-SUPPRESS` | Later loss of rights does not roll back the mutation. Delivery ends as `suppressed`, distinguishable from success and from transport failure. A stale snapshot or late notice must not restore the body. Bytes that already left are not recalled | Revocation unsends the network. A trusted integration endpoint is the Viewer projection | `OB-P01.4-SUPPRESS` | Reason code literal |

## P07 — one public contract

Required rows: `CANON-D12`, `CANON-D13`, `CANON-D14`, `CANON-D15` as deferred,
`CANON-ART-SURF`, `CANON-F03`, `CANON-F09`, `CANON-UX05`, `CANON-UX07`,
Q-P01-026, Q-P01-031, Q-P01-032.

| ID | Obligation | Forbidden assumption | Expected proof | Mechanism freedom |
|:--|:--|:--|:--|:--|
| `P01→P07-CH201` | Public surfaces use Actor, Membership, Viewer, and Participant only as CH-201. A surface that does not expose a family is `none`, not a second meaning. JSON identifiers are strings | Viewer collapsed into Actor. Exception class names as the machine error. A route must be a REST noun | Family matrix rows stay one meaning on PHP, HTTP, events, and TS. String ids on the wire | Envelope field names that P07 proves, until then the existing envelopes stay |
| `P01→P07-N08` | N08: a late thin event must not erase HTTP snapshot fields. Replay and reconnect use the recovery snapshot, not the history seek cursor (`OB-P01.4-SEEK-NOT-SYNC`) | Client merge `{...existing, ...message}` is correct when the event is null-filled. `MessageStatus.delivered` is exactly-once | `OB-P01.4-THIN-EVENT`. N08 stays open until it passes | Event field subset |
| `P01→P07-D15` | `SURF-D15` stands until an accepted D15. Shared event `data` omits viewer-only fields. Extension schema version is not the entity revision and not the event `version` | One HTTP resource class is the broadcast serializer. OpenAPI, RFC 9457, or CloudEvents is required because the standard exists | P07.4 split payload. P07.1 records TS generation only after the drift check, or keeps the handwritten client | Toolchain, once the check passes |
| `P01→P07-REV-HTTP` | Domain expected revision and HTTP `If-Match` are one precondition. The status used for a failed precondition is P07.3's mapping and was not adopted in D14 | Two clocks. Silent overwrite on the D14 families | Missing revision writes nothing. The chosen status is documented as that one precondition | Status number |

## P08 — companions and content

Required rows: `CANON-D01`, `CANON-D04`, `CANON-ART-LANG` CH-204, `CANON-UX04`,
`CANON-D15` as deferred, `SURF-DELTA-08`, `SURF-DELTA-09`.

| ID | Obligation | Forbidden assumption | Expected proof | Mechanism freedom |
|:--|:--|:--|:--|:--|
| `P01→P08-CH204` | Forum Topic is a 1:1 Channel sidecar. Identity is the channel id. Forum Post is the public name of a Message. Identity is the message id. Vote, moderation, accepted answer, and category point at those ids | A new Topic identity. A second message store. Forum required by core imports or composer | Companion tests use channel id and message id. Core still installs without the forum package | Overlay columns |
| `P01→P08-ACT` | Forum vote and the other natural-key companion actions name the desired state. A repeat is `unchanged` and does not write a second audit row. They use the P04 receipt rules | A second send of the same vote toggles it | Repeat vote is `unchanged` | Tally implementation |
| `P01→P08-MEDIA` | `attachment.upload` is staging. The message commit stays the send family. Orphan cleanup does not change send acceptance. Send references an attachment id; rejecting the current url/type/size body is a compatibility change under `migration/deprecation` | Staging upload is message acceptance. Core-only UX01 requires the attachment table | Upload without send leaves no message. Cleanup does not delete a referenced attachment | Storage driver |
| `P01→P08-D15` | Companion content uses the same shared-versus-viewer split as `SURF-D15` | A forum HTTP resource is the broadcast body | P08.1 shows a companion payload that omits viewer-only fields | Document schema |

## P09 pointer, not a P02–P08 section

P09 is outside this contract's phase list. Two rows are still binding so P07 and
P08 do not absorb them:

| ID | Obligation | Owner |
|:--|:--|:--|
| `P01→P09-CH202` | CH-202: public language is Membership. `ChannelMember` and `user_id` are legacy aliases. A rename needs a SemVer-visible deprecation under `migration/deprecation`. Empty tags do not authorize it | P09.1 |
| `P01→P09-BYTES` | Moving companion bytes out of `packages/core` follows D01. The boundary does not wait for the move, and the move is not claimed done | P09 |

## Must not infer

The boxes in `canon-index.md` apply to every section above. In particular: source
inspection is not runtime proof; pagination is not sync; a receipt is not current
visibility; an optional capability is not a core dependency; an external standard
is not an automatic compatibility change.
