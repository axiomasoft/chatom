# AgenTools–Chatom transcript plugin (candidate)

The single consumer integration lives here. It is not a core Chatom package and is not installed or activated by the
root/host manifests. The standalone Composer manifest describes its PSR-4 and provider discovery; component tests load
that same source mapping explicitly with the workspace's candidate Chatom. The adapter contributes one ref-only incoming
route and a stateless strict-send destination adapter. The base plugin has no required AgenTools SDK dependency,
generation or owner stores. Optional `Platform` adapters use actual PLAN2 PostgreSQL owner repositories.

The delivery owner remains AgenTools `plans/2026.10.30-№1-AGENTOOLS-PLATFORM/knowledge/eco.delivery.json`.
The route uses the existing Chatom relay. Semantic reply slots are not the strict-send boundary.

## Contracts

| Concept | Node slug | Current data |
| --- | --- | --- |
| `ai_citation` | `agentools.ai-citation` v3 | `{source: {owner: chatom, id, channel_id}, source_revision: positive int}` or `{source: {owner: knowledge, id}, source_revision: positive int}`; legacy unpinned refs remain readable |
| `artifact_ref` | `agentools.artifact-ref` v2 | `{source: {owner: files\|artifacts, id}}` |
| `action_ref` | `agentools.action-ref` v2 | `{source: {owner: actions, id}}` |
| Response identity | `agentools.response` v1 | `assistant_ref`, `session_ref`, `turn_ref`, positive `response_version`, terminal `state`, nullable `supersedes` Chatom ref |

Slugs use hyphens because Chatom's existing `vendor.kind` grammar does not accept underscores. The conceptual names
remain those in I1. Reference v1 is the exact `{ref: <owner ref>}` shape; its pure upgrader renames `ref` to `source`.
Current references use v2 and citations use v3. Unexpected fields at every level, private metadata, snapshots, bytes and URLs are rejected.
Reference fields are opaque identifiers, never credentials. Terminal states are `final`, `interrupted`, `failed`,
`cancelled`; none is a delivery state.

Use `TranscriptNodes::reference()` / `response()` to build canonical atoms. Each has a fixed fallback and
`disclosure: owner`. Unknown versions and unknown nodes are preserved in trusted snapshots and storage. Shared
content, resolved nodes, derived body, channel realtime and push contain only fixed placeholders, including after plugin
removal. Viewer state may contain a live owner ref only after current source and outer-message authorization. It never
contains assistant/session/turn execution refs. No source excerpt or arbitrary fallback snapshot is supported.

Canonical response identity is trusted only when a programmatic `ResponseBinding` contribution exactly matches it,
the actor is the mapped assistant, and `ResponseAuthority` attests the immutable response, content, space and destination.
There is deliberately no client deserializer for that contribution. Owned `agentools` / `agentools.*` extra-data slots
are reserved and rejected. Other Chatom metadata is not interpreted as execution authority.
New response versions create new visible messages; `supersedes` must reference a visible, same-channel earlier response
of the same actor, assistant, session and turn, with a smaller response version. Ordinary edits cannot add, remove or
modify owned nodes. Durable source edits/redaction/invalidation are I4 work, not implemented by this edit restriction.

Pinned knowledge refs also require `RevisionedOwnerVisibility`: the current owning
revision must match at send and display alongside its current viewer grant.
External IDs are never interpreted as native message IDs. A host that performs
remote preflight before Chatom's SQL transaction can implement
`ReferenceResponseAuthority` for that exact already-attested response, document,
source and revision. The preflight must cover the destination's whole current
audience. It supplies no general assistant grant and cannot survive another
operation. Hosts without either contract fail closed for unsupported pins.

## Consumer wiring and unavailable APIs

Register `TranscriptServiceProvider` before Chatom definitions compile. The provider installs the plugin and
fail-closed `UnavailableOwners` / `UnavailableBridge` defaults; human messages keep working. A future consumer must explicitly add
`AssistantProvider` to `chatom.actors.providers` and replace these **external contracts**:

- `AssistantDirectory`: current-tenant identity mapping only; supplies no grants or membership. Requests cannot
  authenticate an assistant through this provider.
- `ResponseAuthority`: current immutable owner response attestation, including exact visible content and destination.
  It must exclude private prompts, CoT, credentials, private tool args, raw retrieval and provider continuations. It
  neither generates nor delivers. `PostgresDeliveryOwner` implements this for the isolated private owner candidate below.
- `OwnerVisibility`: batch display grants for knowledge, Files, artifacts and Actions. Every omitted grant denies.

Edufy's optional `MessengerTranscriptServiceProvider` now consumes its published
`files.references.visibility` through the owning `FileReferenceVisibility` port.
This is a current-account Files viewer binding, with explicit activation and
deny for unsupported owners/actors/scopes. It does not bind an assistant or supply
PLAN2 HostBindings/HistorySource/runtime. The viewer projector checks native
citations after owner IO and rechecks the outer snapshot revision and visibility
before emitting refs. Its egress qualification uses a stored typed-node fixture;
the actual Files/community/Identity/School grants are exercised over owner HTTP.
See the current Chatom integration plan and Edufy profile README for exact proof
boundaries and the remaining typed owner/composition dependencies.
No URL or bytes are returned. The installed Edufy proof uses actual Files owner
HTTP and synthetic persisted objects; it does not qualify model-generated file
references or a live remote storage provider.

The optional native P10 publisher now produces an owning input citation before
its durable DeliveryIntent/hash/send. V3 stores the exact Chatom `source_revision`;
send and viewer projection check that revision alongside the current grant. The
authorized overlay includes the pin for owner hydration. Edit/hide/delete denies
or redacts the reference. V1/v2 read compatibility preserves unpinned semantics:
an upgrader never invents an original revision. Ordinary text remains available
without this explicit export option. See `agentools/platform-chatom` and the Edufy
profile for the real intake/response/send/source ACK restart qualification.

Chatom source refs use real public `ChannelAccess` and `ViewerMessageReader::visibilityOf`, separately from the outer
message's grant. File refs never use attachment uploads or `MessageFileSource`; the Files owner remains authoritative.
The existing `ProvidesViewerProjection` seam batches all four slugs through `TranscriptProjector`, with explicit actor
type and space, no cached grants. The extension handler rejects every action: an action reference does not execute it.
A client reads the viewer overlay and hydrates refs through their owner, subject to that owner's ACL.

This plugin requires the candidate core's additive `ProjectsPublicNode` and `MessageContentData` capabilities. It is not
compatible with Edufy's old installed Chatom merely because a broad Composer constraint accepts it. No pins or host
providers were changed. The tests exercise real candidate Chatom DB/write/receipt/read/projection/relay paths; external
owner doubles and transport spies are named explicitly in `tests/Fixtures/AgenToolsChatom/ContractDoubles.php` and the
component suite. This is component evidence, not installed consumer or host conformance.

## Durable text adapter (I3 component scope)

The Edufy host now offers an explicit, optional
`Messenger\Infrastructure\Chatom\TranscriptHostAuthorization` request adapter for
the current PLAN2 `HostAuthorization` port. It consumes actual principal, School,
AiCore and native channel authority and rechecks the local binding/revision after
owner IO. It creates no session, profile, invocation or grant. Its human actor
does not acquire an agent principal from an assistant instance or Files credential.
PLAN2's tenant grammar requires the host encoding `school-<uuid>`; existing native
Chatom/authority keys remain `school:<uuid>`. The optional PostgreSQL adapters now
accept an explicit trusted `TenantMapping`; their default remains exact literal
comparison. Edufy's `SchoolTranscriptTenantMapping` accepts only the current
school's two encodings. It rewrites no source key, envelope, session or response.

The consolidated AgenTools checkout supplies `agentools/platform-chatom`:
`NativeHistory::{recent,manifest,read}`, code-owned immutable profile pins,
`TextComposition`, and a checked `TextResponsePublisher` over the native
`AdvanceRun`/invocation journal. Edufy's explicit `TranscriptTextServiceProvider`
connects that owner to the existing `agentools.chatom.input` route and real
Commerce reservations. It requires typed settings and current request authority;
it supplies no background-job principal or managed profile publication. The
existing integration plan and Edufy profile README record exact installed proof
and the remaining knowledge/artifact/Actions, lifecycle and live voice contracts.

`IncomingConsumer` registers `agentools.chatom.input` through `outboxConsumerDefinition` and `DeliveryDefinition`.
It captures only `message.created` and `message.restored` for current, visible regular messages from non-AgenTools actors.
`IncomingSelection` is local commit-time routing configuration: it must do no network/queue/other-connection work.
Selected assistants and policy expectations are captured once in the existing Chatom delivery ledger. Retries never
expand that set. The envelope contains tenant, originating space, canonical storage space, event family/id,
message/channel/revision refs, assistant identity and audience/policy identifiers. No text or content snapshot is copied.

The source key hashes a versioned tenant/origin/event/assistant tuple. Null tenant is tagged separately from any string.
The envelope hash is separate. Chatom staging and the proposed owner inbox contract both reject changed payload under
the same identity. `IncomingDelivery` rechecks tenant, assistant mapping, channel membership, source visibility,
moderation and exact revision before passing refs to `IncomingInbox`. It acknowledges only a matching key/hash and
nonempty durable receipt/Turn reference returned after owner commit. Exceptions and invalid acknowledgements retry
under the stock relay budget. Poison work uses existing dead work diagnostics and audited bounded redrive.

The **translation contracts** `IncomingInbox::accept` and `OwnerDeliveryGate::assertCurrent` belong to this adapter;
the optional PostgreSQL implementations below translate them to the actual owning APIs. `BridgeOwnerContractDouble` in the test fixtures models their
acceptance, semantic initial-admission dedup, immutable response persistence, status, cancellation and fencing. Its
arrays are not durable persistence. Production defaults use empty selection and unavailable owner gates.

### Optional real PostgreSQL intake

`Platform/PostgresInbox` implements `IncomingInbox` using the actual
`AgenToolsPlatform\Postgres\Inbox\IntakeRepository::accept(TrustedInput, ContextSnapshot)` API from the private
`agentools/platform-postgres` candidate in the consolidated `/home/vostrikov/projects/packages/agentools` checkout. It translates the committed owner receipt
into `InboxAcceptance`. The owner atomically persists inbox, Turn, Run and wake outbox. No additional store or relay is added.

The constructor requires that repository, its `CanonicalHasher` and a trusted host closure
`Closure(IncomingInput): IntakeContext`. The closure supplies the current `ExecutionContext`, `ContextSnapshot`,
assistant `InstanceId` and ref-only `InputPayload`. The host must provision the immutable session binding and make
those refs resolvable under current source authorization; this adapter neither creates a session nor hydrates text.
The instance ID must equal the captured assistant ID, the concrete owner tenant must match the captured tenant through the explicit mapping (or exact literal comparison),
the execution policy revision must match the captured policy, and `InputPayload::contentHash` must be
`sha-256:` plus the exact incoming envelope hash. Here that hash binds refs/revision/policy, not message bytes.
Null Chatom tenant has no implicit platform mapping and is rejected. Snapshot scope/freshness and current host
authorization are checked by the real owner repository on every attempt, including replay.

The owner source namespace is `chatom.initial.v1`; its event ID is the original adapter input key. Payload conflict
maps to `INPUT_PAYLOAD_CONFLICT`. An unavailable or rejected owner leaves a bounded retry outcome; an uncertain
commit is retried with the same source identity. Host mapping errors never acknowledge work. Existing native admission
latches remain responsible for suppressing repeated initial release/restore events.

This optional backend is **not installed or enabled by default**. The core runtime requirement is now `^2.3`;
the workspace minimum lane keeps its existing 2.3.0 lock. A fresh mirrored Composer installation with PHP 8.5.11,
Laravel 13.35.0 and Opis 2.6.0 succeeds and runs real owner repositories and candidate Chatom from its own `vendor`.
These path package versions identify a private local candidate, not published releases or Edufy's installed pin.

`PlatformIntakeTest` requires an explicit platform source bootstrap and isolated PostgreSQL; ordinary runs without
that optional dependency report a skip. The dedicated PHP 8.5 lane exercises real Chatom commit/relay and owner
transactions, concurrent duplicate intake on independent backends, owner crash before ACK, rollback and ref/hash
conflict. Host identity/snapshot/ref resolution remain declared fixtures. The acceptance report in
`tasks/2026-10-31-chatom-ai-transcript-I5.3.md` records the source hashes, exact commands and these limits.
The additional installed lane is described below. Neither lane closes installed Edufy, MessengerPort or live voice gates.

### Optional real delivery, source fencing and encrypted storage

The compatible owner source is saved in AgenTools Git branch `integration/chatom-durable-delivery`, checked out at
`/home/vostrikov/projects/packages/agentools`. Baseline snapshot: `e993633ba3f670e15e74e3fa9b82696dcdcc2d0f`; integration commit:
`6fe2a2506e76b7543e3f7aee3deaa8b812ece4b6`. The former `agentools-chatom-integration` worktree has been removed after verifying preservation.
It adds migration `0006_delivery_claims.sql`, `DeliveryRepository`, optional `IntakeAdmission` / `SourceAdmission`
and `FileEncryptedPayloadStore`. The current source, including PLAN2 APIs and P10 composition, is consolidated in that checkout. Historical refs above are provenance, not reset targets. See AgenTools
`CHATOM-INTEGRATION-HANDOFF.md` and `docs/platform/chatom-delivery.md` for Git refs, composition and limits.

Compose all of the following explicitly in the trusted host:

- `PostgresAssistantDirectory(SessionRepository, TenantContext, current-context callback)` reads the actual bound
  instance each time. It provides no channel grants or authenticated request principal.
- `PostgresInbox(IntakeRepository(..., new SourceAdmission), hasher, prepare callback)`: the callback resolves fresh
  host authority, pinned snapshot and refs, then calls `DeliveryRepository::bindInput` for the exact input/source/session
  before acceptance. Source admission locks the persisted fence inside the same intake transaction. Historical inputs
  without a binding require reconciliation; they cannot be declared covered by enabling this hook.
- `PostgresDeliveryOwner(deliveries, payloads, fileStore, sessions, hasher, current-context callback)` implements
  `OwnerDeliveryGate` and `ResponseAuthority`. It binds the assistant to the actual owner Session before registering
  payloads. `persist` accepts only text/final visible exports, an explicit encrypted handle and expiry. It writes the
  encrypted export before the immutable response/intent transaction. Retry uses that saved export, with the same key
  and hash; no regeneration occurs. `DeliveryRepository::pending/claim` supplies durable scan/lease/epoch/CAS,
  and `deliver` performs real `OutgoingDelivery` then stores the native owner receipt. Claim commits unknown before
  any possible destination effect. The host scheduler owns invocation; this adapter adds no scheduling loop.
- `PostgresSourceInvalidator(deliveries, trusted-cleanup-context callback, tenants: null)` handles **only** the `source` dependency.
  The optional trusted `TenantMapping` uses the same exact native/platform school boundary as intake and delivery;
  its default is literal comparison and it does not rewrite source identities.
  Its receipt follows durable owner closure, invalidation key/hash dedup and cancellation/fencing of bound Runs and
  delivery claims. Other dependency types return unavailable and remain pending. Cleanup authority must work after
  source deletion; an opaque ID does not supply it.
- `PayloadRepository` requires current host `PayloadPolicy`. `FileEncryptedPayloadStore` requires an existing private
  directory and a per-operation key resolver. There is no default key, TTL, retention/hold policy or key backup policy.
  Expired bytes cannot be dereferenced or published. Physical purge follows the existing unresolved-dependency guard;
  an unresolved/unknown delivery requires owner reconciliation before purge. Source fencing alone does not erase
  orphan exports or other owners' summaries/caches. Numeric retention/redrive/tombstone horizons remain a host gate.

The final installed PostgreSQL lane passed 162 tests / 906 assertions, including 11 owner tests / 89 assertions with
the assistant/session binding check. These exercise actual owner SQL, encrypted disk storage, native Chatom
send/receipts, lost ACK replay, stale claims, process death and source invalidation. Host current identity, routing,
snapshot and payload policy are declared fixtures. Existing component tests still use named doubles for unsupported
owners and synthetic media. This is bounded installed owner evidence, not aggregate consumer/host qualification.
See `tasks/2026-10-31-chatom-ai-transcript-I5.3-continuation.md` for exact tuple, commands and remaining gates.

For initial input, a create/release starts at most one owner Turn per canonical message/assistant. Repeated release or
restore is suppressed by the durable admission latch even when moderation increments Chatom revision. Old events never
read new text under an old key. The I4 cancellation policy below closes changed sources without generating another Turn.
No historical source revision store is assumed.

`DeliveryIntent` accepts only an immutable visible owner response export and its source/policy expectations.
Its canonical client key is `ai:` plus SHA-256 of the versioned tenant/canonical-space/channel/assistant/turn/
response-version/kind/part tuple: 67 ASCII bytes. Payload hash is excluded from the key and covers the full proposal,
including response ref, canonical document, input envelope and policy revision. The text profile currently replies to
the source channel in its canonical space. Each new response version is a new message with the I2 `supersedes` relation.

`OutgoingDelivery` checks the owner claim and source, then calls real `Messages::send` with that strict client key.
`AuthorizeDelivery` repeats the fence/source checks inside Chatom Reauthorize.
Hosts with remote authorization must preflight before the space transaction and
use `PostgresDeliveryOwner::prepareCommit` for the same operation's SQL checks.
The returned closure is not serializable; it rechecks the persisted source,
export, payload, live claim and fencing token. The host must additionally check
its native revision, local binding and current request/credential expiry under
the destination lock. Edufy's scoped `TranscriptResponseAuthority` implements
this path and performs fresh remote preflight on every new operation.
Ordinary core grants, membership and
reference checks still apply. It returns only a content-free `DestinationReceipt` for the owner to persist. The owner
must persist response/intent before calling, retain delivery state separately from terminal response state, and retry
the same saved export without generation. No outgoing scheduler, DeliveryPort, relay or journal is added here.

After entering `send`, an exception can follow a commit: `DELIVERY_UNKNOWN` preserves that uncertainty. Receipt conflict
maps to `DELIVERY_PAYLOAD_CONFLICT`. A lost acknowledgement is reconciled by the same immutable send/key; a known message
ref may be checked through public `Messages::find`. Missing/revoked/purged destinations do not prove absence of an earlier
effect and do not authorize a new key or regeneration. Preflight denial must also preserve a prior unknown/delivered
owner outcome. Core incoming cancellation after dispatch records `cancel_requested_after_dispatch_possible`; that
transport state does not erase an already accepted owner inbox entry.

Owner fencing is checked at the adapter boundary and in the destination transaction, but cross-database atomic
cancellation is not promised. The production owner must supply durable claim/CAS/reconciliation, current policy and
expiry enforcement, visible-only response export, encrypted temporary payload retention and cleanup receipts.
The optional owner lane above proves response/delivery/cancellation for its explicitly configured profile. The component suite uses real Chatom transactions, scanner,
relay, receipts, read/unread and authorization; its PostgreSQL race uses two independent server backends and observed
lock waits. Owner persistence/cancellation in older component cases remains contract-double evidence. Exact installed Edufy,
Edufy MessengerPort/host qualification and live providers remain separate external gates.

`ResponseBinding` alone permits the separately attested typed transcript path from I2. It is not a delivery claim
and does not run `OwnerDeliveryGate`. Durable response scheduling must call `OutgoingDelivery` with the saved
`DeliveryIntent` and fence; a host must not substitute a bare `Messages::send` after rejection of that claim.
The trusted host owns programmatic transcript exports. Neither contribution has a client deserializer.


## Source lifecycle and cleanup (I4 component scope)

The explicit source policy is **cancel on change**. `message.updated` (including a redaction performed as an edit),
`message.hidden`, `message.deleted` and authorized purge close the captured input. Editing the same message does not
create a replacement Turn. A user must submit a new message for a new input. Initial release of an uncaptured held
message can admit it; restore never reopens a previously captured or closed source. Outgoing response versions still
create separate visible messages with `supersedes`; they cannot bypass source closure.

The adapter contributes the `agentools_chatom` schema component through the existing schema registry. Apply the
compiled plugin migrations before using this version. `agentools_sources` retains only a scoped SHA-256 source key,
max revision watermark, admission/closure flags and a purge latch. `agentools_cleanup_receipts` retains dispatch key,
proposal hash and opaque owner receipt ref. There is no body, response payload, inbox, generation journal or derived
store. Tombstones have no adapter TTL until an owner establishes the retry/retention policy. Missing admission state
fails closed: imported pre-I4 work requires explicit owner reconciliation, never regeneration or a new delivery key.

The one incoming outbox consumer also stages lifecycle work in the source transaction. Its static dependency graph
covers source fencing, context, summary, memory candidates, history/search, provider cache, context cache and temporary
payloads. Each intent carries tenant/origin/canonical-space/source refs, event identity, revision watermark, cause and
one dependency. Dispatch uses `DeliveryWriter`, the existing scanner/relay, bounded retries and operator redrive.
`MessagePurgeMemberV2` stages a separate ref-only cleanup fact and the same dependency intents before source deletion.
All purge vetoes run first. External cleanup begins after commit and does not require the deleted source to be readable.
Duplicate or reordered invalidations must preserve max watermarks and a closed latch at every receiver.

Edit/hide/delete cleanup companions now refer to a separate content-free cleanup fact in the same native outbox.
An unavailable cleanup owner can retain that ref-only fact without pinning the original text-bearing message event
past native pruning. Original invalidation keys/hashes and source event refs are unchanged. Previously staged work
bound directly to its original event remains readable and keeps its original identity; those existing payloads still
require their owner acknowledgement or authorized purge. Cleanup is not silently dropped when an owner is unavailable.

`SourceInvalidator::invalidate` and `InvalidationReceipt` are **proposed adapter translation contracts**, not confirmed
AgenTools signatures. A receipt must match key/hash, acknowledge a sufficient watermark and closed source, and confirm
completed policy-authorized invalidation/erasure for that dependency. A queued request alone is not completion.
The adapter persists that receipt in its real database before native settlement; lost owner acknowledgement retries
the same intent, while a local receipt surviving a settlement crash suppresses another owner call. This is coordination
across separate commits, not a distributed transaction. The unavailable default retries instead of pretending cleanup.
`IncomingInbox` and `OwnerDeliveryGate` remain proposed external seams as well.

`BridgeAccess` checks the admission/closure latch before disclosure and inside destination Reauthorize. The final
transaction locks the source watermark to serialize with committed invalidation. Current membership, visibility,
moderation and source revision checks remain mandatory. Owner claim/hydration/response-persist/publication fencing
must also use real owner CAS when available. `ExternalLifecycleContractDouble` models that external obligation only;
adapter tables, Chatom commit/rollback, leases, scanner, relay and strict message receipts are real in the tests.
PostgreSQL proofs use independent backends and observed lock waits; SQLite replay is not a race proof.

Authorized core purge also erases captured native invocation, reply slot/change proposals, native event snapshots,
broadcast/search/push companions and progress while retaining hashes, outcome refs, receipts and closed work identity.
It locks the current message before enumerating snapshots so a concurrent edit cannot leave a later outbox copy.
Native message event identities still associate companions after parent-outbox pruning. Purged work cannot be redriven;
successful or possibly dispatched work retains effect evidence. Webhooks keeps its pending/leased veto and erases its
own settled native message payloads/diagnostics through its existing purge member, preserving delivery identities.
This cleanup does not erase retained canonical replies or remote index/webhook/provider copies. Those owners must
supply their own confirmed cleanup and retention policy. Existing purge vetoes remain the retention/hold boundary.

No production TTL, encryption/key management or retention policy is supplied here. Explicit expiry/hold scenarios are
component fixtures: expiry discards the external double's temporary payload, preserves key/hash tombstones and prior
`delivered`/`unknown` evidence, and never regenerates. Real AgenTools stores, cross-DB fences, host Files/erasure,
installed consumer migrations and remote cleanup are still external gates. I5 and PLAN6/P6.4 are not qualified by I4.


## I5 voice translation boundary (candidate, owner APIs pending)

`Voice/FinalTranscriptWriter` accepts a trusted host-stabilized utterance and uses the existing
`Messages::send` strict receipt and single ref-only incoming relay. Interim updates have no persistence API.
The host authenticates the speaker and preserves the session/utterance identity across reconnects;
the `stt:` key includes tenant/canonical space/channel/speaker/session/utterance, never text/hash.
Changed text under that identity conflicts. Raw Loqum completed segments are not automatically a whole utterance:
owner aggregation/stabilization and reconnect identity remain an external contract to confirm.
The plugin reserves `stt:` keys on every send pipeline entry: only a matching in-process `FinalTranscript`
contribution may use one. The binding checks speaker, tenant, canonical space, channel, key and exact text.
This is trusted host authority, not public client metadata. Pre-existing reserved-key rows/receipts require owner
reconciliation before activation; the binding does not attest the provenance of historical data.

`Voice/DeliveryEvidence` is a proposed typed, content-free export of immutable owner portion IDs,
bound to the exact delivery key AND intent hash, media identity and evidence revision. Generated, displayed
and played are separate sets. Missing portions remain unknown; sequence/maximum audio offset never fills a prefix.
`server-estimate` and `unknown` cannot contain confirmed played IDs. `owner-confirmed` requires explicit owner
attestation; this label is not proof supplied by Loqum's current client telemetry. Even played is not a pedagogical
completion decision. Interruption does not erase already confirmed display/voice facts.

`EvidenceForwarder` checks the delivery fence, owner attestation and current source ACL/revision/lifecycle,
then calls the proposed `EvidenceConsumer` boundary with refs only. There are no default owner bindings:
the owner scheduler must retry identical evidence after unknown ACK and atomically fence/dedup at consumption.
Current local checks do not promise cross-database atomicity. Source closure/expiry stops stale processing while
owners retain earlier effect facts and delivery keys under their retention policy. The consumer must prevent
reordered snapshots from regressing terminal state or counting a portion twice. No summary/memory implementation,
media runtime, additional schema, journal, relay, public node or transcript archive is introduced.
An exception from the consumer may follow its commit, so it remains `EVIDENCE_UNKNOWN`, including an exception
whose text claims closure. Every retry repeats the owner/source preflights; a current closure there stops it.
The same conservative rule applies to exceptions from destination send, even typed rejections. A type or message
alone cannot prove that no earlier effect exists. The owner scheduler retains previous unknown/delivered facts
and supplies its bounded retry/reconciliation policy.

Loqum source checked at `20a67cfff1aa81ec2e4259f66ef7f15fa0a4f982`: final segment text is immutable;
`timeline.playback_ack` is client telemetry, server `PlaybackSnapshot` is an estimate, and interruption truncation
requires matching item/epoch and non-estimated timed spans. No confirmed generic display acknowledgement or
AgenTools response-version/media binding API was found. These PHP interfaces are proposed adapter shapes,
not confirmed Loqum/AgenTools signatures. See the I5 report for synthetic/component versus consumer/host/live gates.

## Current PLAN2 and isolated Edufy profile (2026-10-31)

The Chatom integration diff is applied to the existing `agentools-plan2` checkout
(`execution/PLAN2-platform`), preserving current PLAN2 work. Its migrations now
include delivery `0006`, parallel Action submissions `0007`, and payload holds
`0008`; use that checkout for a fresh candidate install.

Owner retention controls are described in `agentools-plan2/docs/platform/chatom-retention.md`.
The opt-in host package/schema profile lives in Edufy at
`tools/profiles/chatom-transcript/README.md`; its tests run through `tools/bin/test`
and do not change the ordinary host lock/vendor/providers. Schema success does not
qualify its unavailable MessengerPort or R1–R12. Current principal/session/source
mapping, Files/knowledge/Actions display ACL, seven derived cleanup owners,
production numeric retention/key/backup policy and live voice remain open.
See `tasks/2026-10-31-chatom-ai-transcript-I5.3-execution.md` for fresh receipts and limits.
