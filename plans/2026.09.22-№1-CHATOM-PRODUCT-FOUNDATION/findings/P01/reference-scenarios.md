# P01.5 reference scenarios

Executable-quality traces for UX01–UX07. Each scenario has a caller view and an implementer view, then a happy path, a material negative path, and a recovery or compatibility path. Semantics stay in the P01 canon. Surface rows are `SURF-FAM-*` and `SURF-DELTA-*` in `findings/P01/surface-contract-matrix.md`. Sketches are `SK-*` in `findings/P01/api-sketches.md`.

These traces are specifications. They are not test runs. Future evidence owners must still produce the proof named here.

## UX01 — core-only comments

Initial state: one Panel, one Channel bound to a host entity, no Redis, no queue, no WebSocket, forum and poll not installed. Actor A is a member. The word "comment" means a Message (`product-language.md`).

Actors and surfaces: caller PHP `messages()` and HTTP `chatom.messages.store` / `chatom.messages.index`. Implementer: the send pipeline and the host identity resolver. Events and presence are absent, which is success for this install, not a failure.

Caller view: send and list through the facade or HTTP. Do not call a repository.

Implementer view: a host resolver supplies the Actor. No companion class is imported by core. Search, presence, and forum routes answer as capability absence or are not registered. They are not required for the comment to exist.

### Happy

1. A sends a comment with no client key.
2. Outcome `created`. One message id, string. One channel.
3. A lists history. The comment is on the page. `meta.cursor` is a seek cursor or `null`.
4. No socket traffic is required. The next HTTP read is the snapshot (`core-only`, D11).

### Negative

A sends on a channel they cannot read. Outcome `unauthorized` or the documented non-disclosing refusal. No row. The error body uses a product or registry code, not an exception class name (`SURF-ERR-PRODUCT`).

### Recovery / compatibility

The process dies after commit and before the HTTP response. Retry without a client key creates a second comment. That is the contract (`SURF-ID-OP`). Compatibility: UX01 must keep working when optional packages are absent. Adding a forum table requirement to this path is `breaking` for the L0 install (D01).

Invariants: no broker; comment id is a message id; Viewer projection does not require a companion.

Future evidence owner: P03.5 for capability absence; P02.1 for a packed core-only install.

Weak model checklist:

| | |
|:--|:--|
| Setup | Core package only. Panel configured. Actor resolved by the host. Channel attached to a host id |
| Observable | One message row after send. History returns it. No queue job and no socket |
| Forbidden | Treating a missing WebSocket as a failed send. Importing forum. Using the seek cursor as a read mark |
| Evidence file | `findings/P01/surface-contract-matrix.md` `SURF-FAM-10`, `SURF-FAM-20`; `domain-boundary.md` UX01 row |

## UX02 — retry, two devices, reconnect

Initial state: one Channel, messages 10 and 40 already committed, A's read mark at 10. Device 1 and device 2 are the same Actor. Realtime may drop. Durable delivery is off unless a later step says it is on.

Caller view: `messages.send` with `client_message_id`, `messages.edit` with an expected revision, `reads.mark`, history, then a scoped snapshot on reconnect.

Implementer view: the pipeline runs once per committed intent. A replay does not run it again. The implementer does not invent a second send entry point.

### Happy

1. Device 1 sends `client_message_id=retry-1`, body `hello`.
2. Outcome `created`, message id `M`, revision `1`.
3. The response is lost. Device 1 sends the same key and the same body.
4. Outcome `replayed`. Still one message `M`. No second child and no second delivery intent.
5. Device 1 marks read up to `M`. The mark advances. `message.read` may be missed.
6. Device 2 loads a snapshot and sees the mark at `M`.

### Negative

1. Concurrent edit. Device 1 read revision `1`. Device 2 commits revision `2`. Device 1 edits with expected revision `1`.
2. Outcome `conflict` / `stale_revision`. Body stays at revision `2`. No fact for the rejected edit (`SK-EDIT`, D14).
3. A second send uses `retry-1` with a different body. Outcome `conflict` / `fingerprint_mismatch`. No write.
4. Device 2 then sends a mark for message 10. The stored mark stays at `M`. No second read fact (D10).

### Recovery / compatibility

Reconnect loads a scoped snapshot. It does not resume from `meta.cursor` and call that sync (`SK-CURSORS`). A late commit that sorts behind `M` appears in history and is not marked read by the old watermark. No-false-read is not claimed (`OB-P01.4-LATE-COMMIT`). A thin `message.created` must not null fields the snapshot already has (`SURF-DELTA-05`, N08). Compatibility: the current edit body has no revision field. That gap is not permission to overwrite.

Invariants: one client key plus one fingerprint is one attempt; read mark is private and monotonic; seek cursor, read mark, and recovery checkpoint stay distinct.

Future evidence owner: P04.3 for the receipt; P05.3 and P05.5 for order and the mark; P07.3 for `If-Match`; P07.5 for the merge. N01, N04, N08, N10 stay open until those proofs.

Weak model checklist:

| | |
|:--|:--|
| Setup | Two devices, one Actor. One channel. Client key on the retried send. Expected revision on the edit |
| Observable | One message row for the retried key. Stale edit writes nothing. Older mark does not rewind. Snapshot restores the missed event |
| Forbidden | Matching a retry by body text. Using the history cursor as the read mark. Last-write-wins on edit. Claiming no-false-read |
| Evidence file | `operation-contract.md` send and edit diagrams; `ordering-read-recovery.md` UX02; `api-sketches.md` `SK-SEND`, `SK-EDIT`, `SK-CURSORS` |

## UX03 — two panels, overlapping ids

Initial state: Panel `support` and Panel `billing` on dedicated storage (D06). Each has a channel whose id string is `01CH` and an extension registered as `acme.poll`. Actor ids may also overlap. Those strings are not one row and not one registration.

Caller view: every call carries the resolved Panel. HTTP `panel` is untrusted until the registry resolves it. The client passes the panel. It does not choose the connection.

Implementer view: compiled definitions are frozen per configuration generation (D05). The connection name is the storage boundary in the operation context (D07). A job re-enters with that context. A `panel` column on a shared table is not isolation.

### Happy

1. Send in `support` creates message `01MSG` in the support tables.
2. Send in `billing` creates message `01MSG` in the billing tables.
3. History in each panel returns only its own row.
4. `acme.poll` in each panel is a namespaced registration. Actions do not cross.

### Negative

A caller passes `billing` while the resolved context is `support`. The server uses the context, not the client string. A write into the other panel's tables is `unauthorized` or does not happen. Unknown panel is a refusal, not a new boundary.

### Recovery / compatibility

A configuration that claims isolation through one shared table fails closed (D06). That refusal is compatibility with the canon, not a silent fallback. Overlapping extension short names stay namespaced. A closed enum of extensions is forbidden (D05).

Invariants: equal ids in two panels are two rows; jobs carry the connection; no cross-panel history page.

Future evidence owner: P03.3 and P03.4.

Weak model checklist:

| | |
|:--|:--|
| Setup | Two panels, two connections, overlapping channel and message id strings, two extensions with the same short name |
| Observable | Each history page returns one panel's message. An action in one panel does not change the other tally |
| Forbidden | Isolating with only a discriminator column. Trusting the client panel id. One global extension enum |
| Evidence file | `domain-boundary.md` UX03 row; `decisions/D05.md`; `decisions/D06.md` |

## UX04 — forum topic, vote, moderation

Initial state: forum companion installed. One topic is a channel sidecar. Posts are messages (D04). Actor A is a member. Actor M is a moderator. Core-only UX01 still runs in another panel without this package.

Caller view: topic and post commands go through `@chatom/forum` and the forum routes. Core `messages.send` remains the message write. Vote and hide are not core facade methods (`SURF-FAM-17`, `SURF-FAM-18`).

Implementer view: the companion uses the declared extension and message seams. It does not write a second message table. It does not import an unpublished core class as its API.

### Happy

1. A creates a topic. The channel id is the topic id.
2. A posts. The message id is the post id.
3. A votes `up`. Outcome `created`. Tally moves once.
4. A votes `up` again. Outcome `unchanged`. The ballot stays `up`. No second tally write.
5. A votes `clear`. Outcome `created` relative to `up`. The ballot is empty.
6. M hides the post with the revision M read. Outcome `created`. One audit row. The body leaves the member projection.

### Negative

1. A and M hide together. M's revision wins. A's stale revision is `conflict` / `stale_revision`. One audit row (`SK-EDIT` rule applied to hide, D14).
2. A second hide of the already hidden post is `unchanged` and writes no second audit row.
3. The current PHP action and the Vue helper that clear a ballot when the same value is sent again fail this trace (`SURF-DELTA-09`). That behaviour is the negative observation, not the expected outcome.
4. A viewer who cannot see the hidden post does not receive the body on a later snapshot.

### Recovery / compatibility

Replay of the successful hide returns the current projection, not a second audit row (D09). A late shared event must not put the body back for a viewer who may no longer see it (D12). Removing the forum package must leave UX01 comments working. Changing the vote from toggle to desired state is `behavioural` and belongs to P08, with this trace as the test.

Invariants: one message store; vote desired state; hide uses the message revision; companion absence does not break core comments.

Future evidence owner: P08.1 and P08.2. P03.5 for core-only absence.

Weak model checklist:

| | |
|:--|:--|
| Setup | Forum installed beside a core-only panel. Two actors. Known revision on hide. Vote values `up`, `down`, and `clear` |
| Observable | Repeat `up` does not clear. Stale hide writes nothing. Hidden body absent from the member projection. Core panel still sends |
| Forbidden | A second post table. Toggle-on-repeat as the contract. Last-write-wins on hide. Requiring forum for UX01 |
| Evidence file | `operation-contract.md` `forum.vote` and `forum.hide` rows; `SURF-FAM-17`, `SURF-FAM-18`, `SURF-DELTA-09` |

## UX05 — replace identity, policy, driver, and add an extension

Initial state: a consumer host that is not the package's own user model. One custom policy, one storage driver, one namespaced extension.

Caller view: the application still calls the facade or HTTP. It does not receive repositories or `MessageService` as a seam to reimplement.

Implementer view: identity comes from the user resolver. Policy is the compiled policy map. The driver is selected by config. The extension registers a namespaced id, a schema version, validation, and a viewer projection (`extension-points.md`). Unknown actions fail closed (`unknown_action`).

### Happy

1. A request resolves Actor `(namespace, id)` from the host. A numeric host id is still a string on JSON (`SURF-ID-ENTITY`).
2. Send runs the pipeline. The custom policy allows it. Outcome `created`.
3. The extension action `acme.counter/increment` commits once. Shared tally is on `extension.updated`. The actor's own projection is on `viewer.extension_state` (`SK-EVENT`).

### Negative

1. The client sends `origin`, a role, or a sender id and expects them to be trusted. They are not. The resolved Actor wins (F10, D07).
2. An unknown action id is `unknown_action`. No write.
3. A consumer that subclasses an internal service and skips authorization is outside the implementer API. That path is not a supported surface.

### Recovery / compatibility

A replay of the extension action with the same idempotency key does not run the handler again (`SURF-FAM-16`). The extension schema version is not the message revision (`SURF-ID-EXT`, `SURF-D15`). Compatibility: unpublished class names are not a contract. Renaming an internal class is not a breaking change. Renaming a contract method is `breaking` under `docs/reference/public-surface.md` and needs the P00 window.

Invariants: one caller entry; implementer seams are the documented ones; viewer state is not in the shared event.

Future evidence owner: P03.1 for compile; P07.2 for the implementer surface; P09.1 for moves that touch public names.

Weak model checklist:

| | |
|:--|:--|
| Setup | Host resolver, custom policy, driver binding, one namespaced extension with a viewer field |
| Observable | Send uses the host Actor. Shared event has the tally and not the viewer's private field. Unknown action writes nothing |
| Forbidden | Trusting client `origin` or role. Swapping `MessageService`. Putting `voted` on `extension.updated` |
| Evidence file | `domain-boundary.md` UX05 row; `docs/reference/public-surface.md`; `docs/reference/extension-points.md`; `SK-EVENT` |

## UX06 — worker crash and transport loss

Initial state: durable delivery enabled for this panel. One destination. The domain transaction can commit while the worker dies.

Caller view: the HTTP or PHP caller observes the command outcome. Silence on a socket is not a failed command (`delivery-visibility.md`).

Implementer view: the delivery intent commits on the panel connection with the mutation (D06, D11). The worker is not the acceptance path. A transport retry of that intent is not a second intent.

### Happy

1. A sends with a client key. The transaction commits the message and one delivery intent.
2. The caller is told `created` if the response is written. If the process dies first, a retry with the same key observes `replayed` and the same message id.
3. The worker delivers the intent once to the destination and records that attempt. A duplicate HTTP callback is the same event id.

### Negative

1. The transaction rolls back. No message, no child, no delivery intent. The caller does not observe `created`.
2. Membership is revoked before the attempt is sent. The attempt ends `suppressed` with a reason distinct from success and from a transport failure (D12). The message row remains.
3. The destination receives the body and then the worker crashes before acknowledging. Retry may send again. Exactly-once external delivery is not promised.

### Recovery / compatibility

A destination the fan-out had not created is still recoverable (`OB` in `delivery-visibility.md`, N02). The caller does not create a second message to "repair" the worker. Compatibility: `core-only` panels do not require this worker. Presence and typing still have no durable intent. `MessageStatus` `delivered` is not this receipt (`SURF-DELTA-07`).

Invariants: commit is acceptance; worker loss does not drop the intent; suppression is not unsend; no second domain row on retry.

Future evidence owner: P06.2, P06.4, P06.5. N02 stays `confirmed-static` until P06.

Weak model checklist:

| | |
|:--|:--|
| Setup | Delivery capability on. One destination. A crash before the HTTP response and a crash after commit |
| Observable | One message. One intent. Retry is `replayed`. Suppressed attempt is distinguishable. No intent on rollback |
| Forbidden | Exactly-once fan-out. Rolling back the message because the worker died. Requiring a broker for UX01 |
| Evidence file | `delivery-visibility.md` UX06 and the worker row; `decisions/D11.md`; `decisions/D12.md` |

## UX07 — upgrade and rolling deploy

Initial state: an installed application on the current schema and the current client. A new package version is deploying. Two app instances overlap for a while. Private consumer use is unknown (`migration/deprecation`).

Caller view: old and new HTTP clients send the routes and envelopes this matrix kept (D13). They do not switch to a second error body mid-deploy.

Implementer view: published migrations are not rewritten. A new optional field is `additive`. A renamed route, a renamed error code, or a numeric id is `breaking` and needs the SemVer window in `docs/reference/semver-policy.md`.

### Happy

1. The new instance reads and writes the same channel and message ids as strings.
2. An additive event field is ignored by the old client. Envelope `version` may increase. Old required fields remain.
3. A snapshot from the new instance still lists the messages the old instance committed.

### Negative

1. The new code derives a new `error` string by renaming an exception class. Old clients branch on the old string and mis-handle the failure (`SURF-DELTA-02`). That deploy is not compatible.
2. The new code rejects an attachment object the current `SendMessageInput` sends, with no deprecation window (`SURF-DELTA-08`). That is `breaking`.
3. A seek cursor minted by the old instance is replayed against a different channel or panel. It is rejected (`OB-P01.4-SEEK-NOT-SYNC`). It is not an empty history.

### Recovery / compatibility

Rollback of the app process is safe only where the migration is reversible. An irreversible migration uses forward recovery, not a fictional `down()` that destroys data (F14, D16 is P08/P09 and is not decided here). The snapshot gate is still absent (`SURF-DELTA-06`). This scenario does not treat `api-snapshot.md` as a passing check. OpenAPI is not introduced in the overlapping window.

Invariants: one envelope during the roll; string ids; no silent route rename; unknown private consumers block `zero-legacy`.

Future evidence owner: P07.1 for the contract toolchain; P09.3 for fresh, populated, and mixed-version schema; P02.4 for the snapshot gate; P12 for the packed upgrade.

Weak model checklist:

| | |
|:--|:--|
| Setup | Two app versions overlapped. One installed schema. One old client and one new client. Compatibility mode `migration/deprecation` |
| Observable | Old client still sends and lists. Error codes the old client branches on still mean the same refusal. String ids survive |
| Forbidden | A second error media type in the same deploy. Rewriting a published migration. Treating missing registry tags as zero users. Claiming the snapshot CI ran |
| Evidence file | `findings/P00/compatibility-mode.md`; `SURF-DELTA-02`, `SURF-DELTA-06`, `SURF-DELTA-08`; `decisions/D13.md` |

## Coverage of the required situations

| Situation | Scenario |
|:--|:--|
| Optimistic create and retry | UX02 happy |
| Concurrent edit | UX02 negative |
| Conflicting moderation | UX04 negative |
| Two-device read and reconnect | UX02 happy and recovery |
| Two-panel overlap | UX03 |
| Core-only comments | UX01 |
| Companion forum flow | UX04 |
| Custom implementation | UX05 |
| Rolling upgrade | UX07 |
| Worker crash | UX06 |
