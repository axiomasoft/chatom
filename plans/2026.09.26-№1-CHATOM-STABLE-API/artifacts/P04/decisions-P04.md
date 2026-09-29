# P04 execution decisions

## D-P04-X01 — companion controllers keep a temporary repository bridge

- **Fork:** P04.2 requires companion facade consumers to move to the Application API, while the existing companion authorization and HTTP resources still require a space-aware `Channel` model. The public `Channels::find()` correctly returns `ChannelView`, and the model/SPI replacement is assigned to P04.4.
- **Choice:** convert all capability calls that can use the Application API now, including forum topic creation and presence commands. Companion controllers that must hand a model to existing authorization code resolve it through the existing `ChannelRepository` contract temporarily. No compatibility method is added to the root facade and no companion imports a core `Internal` type.
- **Criterion:** P04.2 has no remaining dependency on `Chatom\Chatom` or foreign `Internal` namespaces in companion source. P04.4 must replace these temporary repository crossings when the model and authorization SPI is available.

## D-P04-X02 — reconcile renamed residual R6 rows

- **Fork:** replacing companion root-facade reads with the temporary repository seam from D-P04-X01 changes the referenced FQCN on eight existing R6 crossings. The shrink-only baseline updater compares exact strings and cannot represent such a diagnostic rename.
- **Choice:** regenerate the classification baseline from `ApiSurface` after auditing every newly spelled row against its removed predecessor. The total baseline shrinks; no new R2 or R5 row is accepted.
- **Criterion:** `ApiClassificationTest` is green, P04.2 types have zero R2/R5 rows, and every remaining renamed R6 row is owned by P04.4.

## D-P04-X03 — expose a read-only pipeline carrier seam

- **Fork:** D-P04-20 moves the mutable service carrier to `Messages\Internal\Data\SendMessageInput`, while installed companion and application pipeline stages must remain implementable without importing a foreign `Internal` type. The full pipeline redesign belongs to P06.
- **Choice:** add the narrow `#[Spi(CALL)] MessagePipeData` read interface used by companion and example pipes. The internal carrier implements it; core-owned normalization stages continue to use the concrete internal carrier until P06.
- **Criterion:** application pipes can read the existing channel, actor, document, message type, space and contribution inputs; the interface exposes no model or internal type; the architecture and example-surface gates remain green.

## D-P04-X04 — disambiguate the internal send execution result

- **Fork:** the public API requires `Messages\Data\SendMessageResult`, while the prior internal receipt carrier would otherwise retain the same short class name and violate the repository's unique core type-name gate.
- **Choice:** name the internal carrier `Operations\Internal\Data\MessageSendResult`; the public command result keeps the normative name.
- **Criterion:** behavior and fields of the internal carrier are unchanged and the module-layout uniqueness gate is green.

## D-P04-X05 — admit the framework base of the public Laravel facade exactly

- **Fork:** `Chatom\\Facades\\Chatom` is part of the classified public API, but Laravel requires it to extend `Illuminate\\Support\\Facades\\Facade`; the generic R5 rule otherwise rejects that framework inheritance edge.
- **Choice:** add an exact `ApiSurface` exception for this single source and target pair. The exception does not widen external inheritance for any other API type.
- **Criterion:** the facade is `#[Api]`, the exact ten accessors remain its declared public surface, and the classification and negative architecture fixtures stay green.

## D-P04-X06 — preserve version-1 receipt actor keys

- **Fork:** typed `ActorRef` values are the new public actor form, while receipts written before P04.2 use an Eloquent morph class or concrete actor class as `actor_namespace`. Changing that durable key and its version-1 fingerprint would let a retry miss its existing receipt and repeat domain work.
- **Choice:** keep the prior receipt namespace and fingerprint algorithm in an internal compatibility helper until the receipt migration assigned to P07.3. Public commands and views continue to use `ActorRef`.
- **Criterion:** a keyed retry written with the pre-P04.2 namespace replays the original result and creates no second message or receipt.

## D-P04-X07 — complete view/event carriers for unchanged wire

- **Authority:** owner accepted `artifacts/P04.6-execution/D-P04-X07.proposed.md` on 2026-09-28.
- **Choice:** carry row ids and optional nested messages in pin/mention views, distinguish ReactionEntryView from aggregate ReactionView, retain the reaction row id in ReactionAdded, and preserve raw/null reaction_summary and nullable JSON fields.
- **Criterion:** serialize the existing wire solely from immutable views; Golden fixtures remain unchanged. Read-only reproduction: `artifacts/P04.6-execution/carrier-probe.json`.

## D-P04-X08 — batch message reads for view consumers

- **Authority:** owner requested careful package design without compatibility shortcuts while continuing P04.6.
- **Fork:** forum and search controllers already select model pages; typed MessageResource now requires MessageView. Importing core Internal mappers adds a forbidden package crossing, while repeated public find calls add N+1.
- **Choice:** add bounded `FindMessages` and Application API `Messages::findMany`, sharing the existing mapper with history/find and retaining explicit space isolation. Absent ids are omitted; duplicate ids collapse; returned views follow request order. The query is bounded to 1000 ids and carries no models. FindMessage and FindMessages default to full contributions; an explicit includeContributions=false preserves nested/forum reads that previously omitted unloaded attachments. Controllers retain their authorized paginator and batch-resolve its visible ids through this public API. An internal projected paginator captures the source primitive next/previous cursors before rows become views; it holds no source models.
- **Criterion:** no new companion-to-Internal import, one batch message query plus one query per contribution/extension kind, unchanged REST pagination and Golden output. No new HTTP endpoint or client API.

## D-P04-X09 — service providers are Spi CALL

- **Fork:** the proposal marks package service providers `#[Api]`, but each one extends `Illuminate\Support\ServiceProvider`. An Api signature may name `Illuminate\Contracts` only, so the marker cannot stay Api.
- **Choice:** mark the eleven providers `#[Spi(CALL)]`. Spi may name the framework base. They stay final and are registered from `bootstrap/providers.php`.
- **Criterion:** `ApiSurface` reports no R5 on those providers, and Laravel still boots them as service providers.

## D-P04-X10 — capability enums stay on the application API

- **Fork:** the proposal marks `Capability` and `CapabilityState` `#[Spi(CALL)]`, but `CapabilityAbsentException` is already `#[Api]` and names both enums. An Api signature cannot name Spi.
- **Choice:** mark both enums `#[Api]`. Spi, including `Capabilities`, may still name them.
- **Criterion:** the exception signature and the capabilities port both classify clean.

## D-P04-X11 — Spi implementors are not Api

- **Fork:** `ForumSpaceProvider`, `PollData`, `VoiceMessageData`, and `FakeAttachmentProbe` were proposed as Api, but they extend or implement an Spi type. An Api type cannot name Spi.
- **Choice:** mark them `#[Spi(IMPLEMENT)]` and leave the classes open to extension.
- **Criterion:** each type classifies as spi-implement and names only types that layer allows.

## D-P04-X12 — ProvidesErrorCode stays deleted

- **Fork:** the proposal still lists `ProvidesErrorCode` as Spi IMPLEMENT. P04.2 already removed it (D-P04-07) and no consumer remains.
- **Choice:** do not restore the interface.
- **Criterion:** crosscheck reports the type gone, and no package references it.

## D-P04-X13 — outbox stage result is a call Spi

- **Fork:** `OutboxStageResult` was proposed internalize ("no external consumer"), but `WebhookDispatcher` calls `OutboxWriter::stage()` and reads `status` and `replayed`. A public Spi method cannot return an Internal type.
- **Choice:** keep `Outbox\Data\OutboxStageResult` as `#[Spi(CALL)]`. `OutboxWriter` is the same layer and returns it.
- **Criterion:** webhooks stage an event without importing a core Internal type, and the result fields stay `eventId`, `status`, `replayed`, and `consumers`.

## D-P04-X14 — preserve the existing attachment enum value in generated docs

- **Trigger:** P04.5 generates the manifest-backed `AttachmentType` enum row `Voice = 'voice'`. The glossary scanner previously saw this wire value only in source/manifests and now also sees it in Markdown.
- **Choice:** add one byte-exact G09 preserve entry for that row in `docs/reference/public-api.md`. Keep the manifest/wire value and every glossary prohibition unchanged. Remove the obsolete classification-baseline fallback from the consumer example test as part of retiring the baseline.
- **Criterion:** generated docs match the package manifests; GlossaryTest and its negative fixtures pass; no wildcard glossary allowance or new API is introduced.
