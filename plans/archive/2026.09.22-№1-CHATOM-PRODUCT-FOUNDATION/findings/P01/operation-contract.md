# P01.3 operation contract

Transport-neutral application operations. This file defines the command and query census,
the immutable operation context, the closed outcome algebra, authorization timing, and
the concurrency preconditions a mutation must declare. Idempotency keys, receipt states,
and replay traces live in `idempotency-replay.md`. No PHP signature, HTTP status, wire
body, receipt table, lock, or savepoint is chosen here.

Evidence: `RAG:—` P01.1 `findings/P01/evidence-matrix.md` Q-P01-010, Q-P01-011, Q-P01-014,
Q-P01-016a, Q-P01-023, Q-P01-027; `foundation.md` F03–F06, F12, UX02, UX05, UX06;
`decisions.md` D07–D09 and the operation rows of D12 and D14; `findings/P01/product-language.md`;
`findings/P01/domain-boundary.md`. External: `RAG:✅` P01-S03 Laravel 12 container, checked
2026-09-23 (`scoped` ends at the request or job, not at nested `make()`). Repository facts
below are static reads of the product tree at baseline `f87659ffcadb869dc8770ea1045f39c535e3c05c`
plus the current worktree sources named in the item. They are not runtime proof. N01 and N03
stay `confirmed-static`.

The execution-blueprint sketch lists four success and conflict tags. This canon adds a closed
rejection family so a failure cannot sit beside a success boolean. That addition is the item
contract. It does not add a second outcome channel.

## Outcome algebra

An operation returns exactly one tag. No combination of these tags is representable.

```text
OperationOutcome = Committed(kind, receipt, resource)
                 | Rejected(kind, code)

Committed.kind = created | replayed | unchanged
Rejected.kind  = business | not_found | conflict | in_flight
```

| Tag | Meaning | Durable mutation in this attempt |
|:--|:--|:--|
| `created` | First commit of this intent. | Yes. One transition. |
| `replayed` | The same intent is already committed. | No. |
| `unchanged` | The requested durable state is already the current state. | No. |
| `business` | The command is refused. | No. |
| `not_found` | The caller is allowed to learn that the target is absent. | No. |
| `conflict` | The same key names a different intent, or the expected revision lost. | No. |
| `in_flight` | The same intent has an attempt that is not yet committed or rolled back. | No second attempt. |

`rolled_back` is a receipt state in `idempotency-replay.md`, not a success tag. A caller
does not observe `created`, `replayed`, or `unchanged` for an attempt that rolled back.

Impossible combinations, all forbidden:

| Combination | Why it cannot occur |
|:--|:--|
| `created` and `replayed` | One attempt either commits the first transition or finds it already committed. |
| `created` and `conflict` | Conflict writes nothing. |
| `replayed` and a new child, domain fact, counter, or delivery intent | Replay is visibility of the old commit. |
| `unchanged` and a new domain fact | No transition happened. |
| `not_found` and a payload that proves a foreign object | Disclosure follows authorization. |
| `in_flight` and `created` | The attempt has not committed. |
| any success tag and `rolled_back` | Rollback removed the attempt's writes. |

Stable semantic codes are the tag names above, plus the closed subcodes in the next table.
They are not exception class names, not HTTP statuses, and not a wire schema. P07 maps them.

| Code | When |
|:--|:--|
| `created` | First commit. |
| `replayed` | Same committed intent, current projection. |
| `unchanged` | Already in the requested state. |
| `unauthorized` | Business refusal that must not reveal a foreign object. |
| `invalid_intent` | Normalized intent fails a product rule. |
| `capability_absent` | The operation needs a capability that is absent or disabled. |
| `frozen` | The channel or compiled definition refuses the mutation. |
| `unknown_action` | The extension or operation name is not in the frozen registry. |
| `not_found` | Authorized caller, target absent in this storage boundary. |
| `conflict` | See subcode. |
| `fingerprint_mismatch` | Same idempotency key, different normalized intent. |
| `stale_revision` | Expected revision is not the current revision. |
| `fingerprint_version` | Same key, fingerprint algorithm version differs. |
| `in_flight` | Same key and same fingerprint, attempt still open. |

## Operation context

Every mutating operation and every nested operation it calls receives one immutable
Operation Context. A job that re-enters the application contract carries the same context
explicitly. Fields:

| Field | Glossary term | Trust |
|:--|:--|:--|
| Actor | Actor `(namespace, id)` | Host-resolved, or an explicit system Actor |
| Panel | Panel | Registry-resolved storage boundary |
| Connection | Connection | Compiled name of that boundary's consistency connection |
| Capabilities | Capability set relevant to this operation | Compiled |
| Policy inputs | What authorization must read (channel, target, action) | Server-owned; a client role is not an input |

A panel id, actor id, role, permission, or sender override on the wire is untrusted until
resolution. Trusted/system execution is an explicit system Actor plus its own policy
contract. A missing Actor is not a system call.

Laravel `scoped` bindings are flushed when the request or job ends. They are not flushed
on a nested `make()`. A mutable send bag in the container, a static cache, or a
current-panel helper is not this context. P03.2 proves the explicit passing. This item
only requires the fields and the rule that nested work receives them.

The context does not contain an "already authorized" bit that later stages may trust
instead of checking.

## Authorization timing

Command authorization answers whether this Actor may apply this operation to this target
in this Panel. It runs before the operation discloses whether a foreign target exists,
and before the persistence boundary. Core orchestration calls that stage. A marker
interface, a pipe class name, or a companion handler's private check is not a substitute.

After authorization, the Actor and the target Channel in the context do not change.
A transformation may change content. It may not change who is acting or which channel
is the target. The final persistable intent is validated again after transformation.

Viewer authorization is a different fact. It answers what the current Viewer may see
at read time, including on replay. A later loss of Membership does not roll back a
committed mutation and does not rewrite the Sender. It does stop later disclosure.
Already-sent bytes are not promised back. Suppression of a later delivery is a delivery
outcome for P01.4 and P06, not a second command mutation. A stored replay payload is
not a permanent read grant.

Disclosure rule (F12): if the caller is not allowed to know that the target exists,
the outcome is `unauthorized`. `not_found` is only for a caller who has already passed
authorization for that scope and the target is absent inside it. The current extension
action path already refuses before it resolves the instance. That order is the canon
for every mutating family, not only extensions.

## Mandatory stages

Core calls these stages for every mutating family, including companion actions:

1. Resolve the Operation Context.
2. Normalize the intent, then validate the final persistable payload.
3. Authorize, with the disclosure rule above.
4. One persistence boundary on the context Connection.
5. The transactional policy: the mutation, its atomic children, the idempotency receipt,
   and the required delivery intent (when that capability is enabled) commit together
   on that connection. A separate global outbox does not share that commit (D06).

Extension slots are one of: transformation, validation, atomic local write, post-commit
effect. Their order is deterministic. A slot that is a post-commit effect does not run
inside the repeatable transaction. Network I/O, irreversible byte storage, and enqueue
are not the only durable record of the mutation.

A compiled pipeline may add named companion anchors around those stages. It may not
drop validation, authorization, or the single persistence boundary. The current send
configuration can replace the whole base pipe list per panel (`SendMessagePipeline`
uses `pipelineOverride()`). That replacement is evidence for P03.2, not permission to
ship a path without the mandatory stages. Full replacement without those checks is
rejected (D07, Q-P01-011).

## Optimistic preconditions

These families require an expected revision so a stale writer cannot replace a newer
intent. The revision is a domain precondition. How it is stored is P05. How HTTP
If-Match maps onto it is P07. Both must name this same precondition (D14). A missing
expected revision on a family that requires one is `invalid_intent`, not a silent write.

| Family | Expected revision | If it does not match |
|:--|:--|:--|
| `message.edit` | The message revision the caller read | `conflict` / `stale_revision` |
| `message.delete` | The message revision the caller read | `conflict` / `stale_revision` |
| `channel.update` | The channel revision the caller read | `conflict` / `stale_revision` |
| `channel.archive`, `channel.unarchive`, `channel.delete` | The channel revision | `conflict` / `stale_revision` |
| `membership.role` | The membership revision | `conflict` / `stale_revision` |
| `forum.hide`, `forum.restore` | The message revision, because the action overwrites message status | `conflict` / `stale_revision` |

Last-write-wins is not the default for those rows. A later item may accept it for one
named operation only together with a UX trace and a test. This item does not accept it
for edit, delete, role change, or forum hide/restore.

Natural-key families do not use a revision to decide overwrite. Their identity is the
row they set: reaction, pin, membership add, mark-read, vote ballot. The outcome is
`created` on a real transition and `unchanged` when the requested state is already
current. A second event is not emitted for `unchanged`.

## Command and query census

Queries build a Viewer projection. They have no idempotency receipt and no `created`
outcome. The disclosure rule still applies.

| Query family | Viewer scope | Absence |
|:--|:--|:--|
| `channel.find`, `channel.query` | Actor's visible channels in the Panel | `not_found` or an empty page only after authorization |
| `message.history` | Channel the Actor may read | Same disclosure rule |
| `read.unread`, `read.by` | The Actor's own read state, or a receipt the Actor may see | Private read state is not a public receipt |
| `reaction.summary`, `pin.list` | Channel the Actor may read | No mutation |
| `mention.inbox` | The Actor's own mentions | No cross-actor inbox |
| `search` | Channel the Actor may read, and only when search is enabled | `capability_absent` when disabled |
| `presence.read`, `typing.read` | Ephemeral projection | Not a durable command. Durability tier is P01.4 |

Mutating families in scope: channel, membership, message, read, reaction, pin,
extension action, and the forum vote and hide/restore representatives. Presence and
typing writes are ephemeral and are not D08 completions. Attachment upload is a staging
operation. It does not by itself commit a message. Orphan bytes and finalize/cleanup
belong to P08. The send intent names attachment references; the message commit is
`message.send`.

## Mutation matrix

Actor is the resolved Actor. Viewer is whoever later reads the projection, and may
differ. Scope is the Panel storage boundary. Trusted inputs are the context plus the
normalized intent. Client text, keys, and revisions are untrusted until normalization
and authorization. In this matrix, `rejected` means a business refusal
(`unauthorized`, `invalid_intent`, `capability_absent`, `frozen`, or `unknown_action`).
`not_found` is not listed per row: the disclosure rule applies to every family.

| Family | Target | Preconditions | Normalized intent | Allowed outcomes | Durable effects on `created` | Emitted on `created` only | Replay |
|:--|:--|:--|:--|:--|:--|:--|:--|
| `channel.create` | New channel in the Panel | Actor may create; type key is compiled | Type, name, host binding, settings | `created`, `rejected` | One channel row | Channel-created fact | Same key and same intent returns the same channel id |
| `channel.direct` | The canonical direct channel for the sorted Actor pair | Both Actors resolved; direct type allowed | The participant set | `created` or `unchanged` | One channel on first success | Fact only on `created` | A second call is `unchanged`, not a second channel |
| `channel.update` | Channel id | Revision matches; Actor may update | The patch, with omitted and null distinct | `created` (state changed), `unchanged`, `conflict`, `rejected` | The patched columns and a new revision | Fact only when columns change | Same intent does not write again |
| `channel.archive` / `unarchive` | Channel id | Revision matches; Actor may archive | Desired archived flag | `created`, `unchanged`, `conflict`, `rejected` | The flag | Fact only on change | Repeat of the same flag is `unchanged` |
| `channel.delete` | Channel id | Revision matches; Actor may delete | Delete that channel | `created`, `conflict`, `rejected` | The deletion marker the family defines | Fact once | A later retry does not delete a different channel under a reused key |
| `membership.add` | `(channel, actor)` | Caller may add; target Actor resolved | Role | `created`, `unchanged`, `rejected` | One seat | Member-added fact only when the seat is new | Re-add of the same role is `unchanged` |
| `membership.remove` | `(channel, actor)` | Caller may remove | The seat ends | `created`, `unchanged`, `rejected` | Participation ends | Fact only on a real leave | Repeat is `unchanged` |
| `membership.role` | `(channel, actor)` | Revision matches; caller may change role | The new role | `created`, `unchanged`, `conflict`, `rejected` | The role | Fact only on change | Same role is `unchanged` |
| `membership.mute` / `unmute` | `(channel, actor)` | Caller may mute | Desired mute bound | `created`, `unchanged`, `rejected` | The mute bound | Fact only on change | Same bound is `unchanged` |
| `message.send` | New message in a channel | Context resolved; sender may send; final document valid | See send intent below | `created`, `replayed`, `conflict`, `in_flight`, `rejected` | Message, atomic children, receipt, delivery intent if enabled | Message fact and one delivery intent | Same key and fingerprint does not run children or facts again |
| `message.edit` | Message id | Revision matches; Actor may edit | The next document | `created`, `unchanged`, `replayed`, `conflict`, `rejected` | Content, derived text, revision, extension-child reconcile | Edit fact once | Replay does not reconcile children again |
| `message.delete` | Message id | Revision matches; Actor may delete at that scope | Delete scope (self or everyone) | `created`, `unchanged`, `replayed`, `conflict`, `rejected` | Deletion marker for that scope | Delete fact once | Replay does not delete again and does not resurrect body |
| `read.mark` | Channel, for this Actor | Actor may read; target message is in the channel when one is named | The read target | `created` when the mark advances, otherwise `unchanged`, plus `rejected` | The Actor's read mark, only when it advances | Read fact only on advance | A repeat or a stale target does not move the mark and does not emit a fact. The watermark rule is P01.4. N04 is not fixed here |
| `reaction.add` / `remove` | `(message, actor, emoji)` | Actor may react | Desired presence of that emoji | `created`, `unchanged`, `rejected` | One reaction row or its removal, and the summary | Reaction fact only on change | Re-add and re-remove are `unchanged` |
| `pin.pin` / `unpin` | `(channel, message)` | Actor may pin | Desired pin | `created`, `unchanged`, `rejected` | One pin row or its removal | Pin fact only on change | Repeat is `unchanged` |
| `extension.act` | `(message, instance, action)` | Actor may interact; action is registered; capability enabled | Action id, value, and the instance identity | `created`, `unchanged`, `replayed`, `conflict`, `in_flight`, `rejected` | The extension child transition and receipt | Extension fact only on a real transition | Same key and fingerprint does not run the handler again |
| `forum.vote` | `(message, voter membership)` | Voter may vote; forum capability enabled | Desired ballot: `up`, `down`, or `clear` | `created`, `unchanged`, `rejected` | The ballot and the recomputed tally | Vote fact only when the ballot changes | The same desired ballot is `unchanged`. It does not clear the ballot |
| `forum.hide` / `forum.restore` | Message id | Revision matches; Actor is a moderator or system Actor | Desired hidden or restored status, plus reason | `created`, `unchanged`, `conflict`, `rejected` | Status, one audit row, flag resolution on hide | Moderation fact once | A second hide of an already hidden post is `unchanged` and writes no second audit row |

`message.send` normalized intent is the versioned fingerprint of: channel, sender Actor,
message type, canonical content document (a plain string is wrapped before the fingerprint),
derived text, omitted-versus-null fields, order-sensitive attachments, mentions, extension
nodes, reply target, parent, silent flag, and extra data. The client key is the retry
identity, not a substitute for that fingerprint. Two different keys with the same text
are two messages. A send with no client key is not a retryable operation: a second call
is a second message. UX02 retry therefore supplies a client key.

`forum.vote` names the desired ballot. The current `CastVoteAction` clears a ballot when
the same value arrives again. That behaviour turns a lost response into an undo. It is
not this contract. P08 changes the action to the desired-state rule. This item does not
edit that class.

`forum.hide` currently rejects an already hidden post so a second audit row cannot store
`prev=hidden`. The outcome canon is `unchanged` with no second audit row, which keeps a
restore target intact. P08 aligns the action. The current validation error is not the
outcome.

## State diagrams

`message.send` (create):

```text
receive
  → context → normalize → validate → authorize
  → receipt lookup by the idempotency scope
       no receipt
         → in_flight → persist message, children, delivery intent
         → commit → created
         → failure before commit → rolled_back, no children, no delivery intent
       in_flight, same fingerprint → in_flight, no second persist
       committed, same fingerprint → visibility check → replayed, or unauthorized
       committed, different fingerprint → conflict, no write
       rolled_back, same fingerprint → a new attempt, not replayed
```

`message.edit` and `message.delete` (update / delete):

```text
receive
  → context → normalize → validate → authorize
  → expected revision required
       missing → invalid_intent
       not current → conflict stale_revision, no write
       current, requested state already stored → unchanged, no fact
       current, requested state differs
         → one write, revision advances, one fact, one delivery intent if enabled
         → commit → created
       later retry of that same committed intent → replayed, no second write
```

## Side effects

| Effect | On `created` | On `replayed` or `unchanged` |
|:--|:--|:--|
| Domain fact ("a transition happened") | Once | Not emitted |
| Atomic children (mentions, attachments, extension rows, vote tally, moderation audit) | Written with the mutation | Not written again |
| Delivery intent, when delivery is enabled | One, on the context Connection | Not created again. A transport retry of that same intent is a P06 concern |
| Counters and summaries | Advanced with the transition | Not advanced again |
| Post-commit listener | May run after the commit | Does not run as if a new transition occurred |
| Viewer projection | Built for the caller after commit | Built again from current rights, and may differ |

`MessageService::send` currently continues into `MessageSent` after the pipeline, and
`PersistMessage` returns an existing row and still calls the next pipe. A duplicate
send can therefore walk post-persist pipes again. That observation is
`OB-P01.3-REPLAY-PIPES`. It is not fixed here. P04.3 proves that a replay does not
enter those stages.

## What this item hands off

| Topic | Owner | Constraint this canon already sets |
|:--|:--|:--|
| Explicit context passing, nested send, mandatory-stage enforcement | P03.2 | Fields and the ban on container-scoped mutable send state |
| Job re-authorization | P03.4 | A job carries the context and is authorized again at execution |
| Receipt schema, savepoints, named constraints, TTL, fingerprint serializer | P04.1 / D19 | No number and no table in this item. A cache claim is not completion |
| Unique-violation path | P04.2 | N01 stays `confirmed-static`. A loser is `replayed` or `conflict`, never a success made from PostgreSQL `25P02` |
| Send replay must not re-enter side-effect stages | P04.3 | `OB-P01.3-REPLAY-PIPES` |
| Extension action receipt | P04.4 / P08 | N03 stays `confirmed-static` |
| Replay visibility, deletion, mixed fingerprint versions | P04.5 | Rules in `idempotency-replay.md` |
| Revision storage and lock order | P05 | Which families require a revision is already listed |
| Read watermark monotonicity | P01.4 / P05 | A non-advancing mark is `unchanged`. N04 is not fixed |
| Delivery suppression and revocation of bytes | P01.4 / P06 | Command commit stands; later reads follow current rights |
| HTTP status and If-Match | P07 | Codes here are semantic |
| Vote toggle and second-hide audit | P08 | Desired ballot; `unchanged` hide writes no second audit row |
| Operation identity on the public surface | P07.1 | One operation identity. Incidental JSON is not that identity |

D12 and D14 are not accepted as full records in this item. Their operation constraints
above are binding on those later records: accept-time command authorization, current-rights
projection, no rollback on later revocation, no promise to unsend bytes, and one expected
revision for the families that require it.
