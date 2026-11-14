---
title: "ADR-0013: Review correction for owner read ports"
description: Bounded stream cursors, originating-space backlog age and alias materialization, with exact API and ownership amendments.
---

# Review correction for owner read ports

Accepted, 2026-11-14. Decision `D-review2026-11-14` supplements [ADR 0011](0011-core-conformance-contract.md) and [ADR 0012](0012-outbox-observability-conformance.md). The repository review authorized these concrete correctness repairs and the owner ports needed to implement them. It does not authorize a generic expansion of the public support surface.

The existing baseline manifests, ownership `source_digest`, API `target_map_sha256` and prior amendments remain historical inputs. The current maps gain explicit rows and exact candidate signatures or hashes. The `P4` classification records this correction to the adopted package boundary; it does not reopen or rewrite the historical phase work. The transcript amendment retains its two separate approved interfaces.

## Stream watermarks

Forum previously saved a visible post ordinal and subtracted it from the current visible post count. Hiding or deleting a post at or before that ordinal changed the prefix and incorrectly removed later posts from the unread count. Forum owns the persisted read state; core owns message visibility, ordering and personal hides.

| Addition | Live caller and necessity | Regression evidence |
| --- | --- | --- |
| `Chatom\Messages\Data\MessageStreamCursor` | `ForumReadStateReadRepository` stores and reconstructs the message identity and immutable creation time together. An id alone cannot compare a watermark after its row leaves the visible stream. | `ForumReadStateTest`: later posts stay unread after a read post is hidden or deleted. |
| `MessageStreamAggregates::cursorAtOrdinal()` | `ForumReadStateReadRepository::cursorAtPostNumber()` translates the existing post-number input through the message owner's ordering and visibility. Existing `ordinal()` converts in the opposite direction. | The same HTTP mark-read regression proves resolution and persistence of the watermark before the prefix changes. |
| `MessageStreamAggregates::countsAfterCursors()` | `ForumReadStateReadRepository::unreadCountsFor()` batches counts after immutable cursors. Its optional actor-ref lets the owner exclude personal hides for that reader. Existing `counts()` has no cursor or viewer filter. | `ForumReadStateTest`: a personal hide changes one reader's unread result while preserving the other reader's result. |

The source caller is `packages/forum/src/ReadState/Internal/Persistence/ForumReadStateReadRepository.php`. The behavior proofs are in `tests/Integration/Composition/Packages/forum/Feature/ForumReadStateTest.php`. Necessity records name that executable caller as proof support because the HTTP tests exercise the repository through its registered service path. An import or a path that merely exists is insufficient evidence.

The DTO contains only a typed message id and `DateTimeImmutable`; it exposes no ORM model or table name. `MessageStreamAggregates` remains `SpiKind::Call`: supported consumers call the implementation bound by core. No supported host Implement interface gains a required method. Existing aggregate signatures stay intact and the new viewer argument defaults to null.

## Outbox backlog age

`WebhookBacklogDoctorSlice` must retain the documented `outbox_age_seconds` observation. Its direct query of core's outbox table violated the owner boundary and omitted parts of the current status, due-time and originating-space rules. Removing the field would discard an existing diagnosis and telemetry contract.

`OutboxWriter::pendingAgeSeconds(SpaceId)` is an additive read on the existing final Call-only port. Core selects due unsettled rows for the originating space, including when aliases share storage, and returns zero when no eligible row exists. The webhooks caller receives a number without a foreign table name, connection or builder. `DeliveryStorage`, `DeliveryClock` and `RelayDoctor` remain internal.

`packages/core/tests/Feature/OutboxWriterTest.php::counts only due unsettled events in the originating space backlog` distinguishes a due pending event from future, settled and other-space events and proves the empty result. The live caller is `packages/webhooks/src/Internal/Plugin/WebhookBacklogDoctorSlice.php`.

## Alias materialization

`Space::materialize()` gains a trailing optional `?self $aliasTarget = null`. `ConfigurationCompiler` supplies the already materialized owner when compiling an alias. This lets an alias inherit the owner's customized table map, model map, connection and key strategy instead of assuming a literal default prefix. Explicit incompatible storage identities remain errors.

The five-argument call remains valid. The change adds no method or type, so the public-addition ledger has no synthetic new-member record for it; the API transition map pins its exact changed signature. The accepted necessity is this materialization boundary: copying a raw provider definition or consulting mutable host configuration would miss resolved owner overrides and could compile the wrong storage identity.

`packages/core/tests/Feature/ReviewRegressionTest.php` proves a chain registered before its owner inherits customized owner tables and proves an alias that repeats only the three identity tables still inherits the owner's other tables.

## Internal ownership rows

The exact source inventory gains only these additional types. Their paths and classifications are recorded individually in the target map.

| Type under `Chatom\` | Owner | Purpose |
| --- | --- | --- |
| `Attachments\Internal\Schema\Steps\V2\AddAttachmentPosition` | attachments | Persist the finalized attachment order without rewriting the original schema step. |
| `Attachments\Internal\Support\AttachmentAllowance` | attachments | Share the package's attachment-limit calculation between its own validation paths. |
| `Forum\Internal\Schema\Steps\V2\AddReadPosition` | forum | Persist the immutable read watermark alongside legacy ordinal state. |
| `Forum\Taxonomy\Internal\Models\WritesTaxonomyTree` | forum | Apply the same taxonomy write serialization from both owned model types. |
| `Messages\Internal\Persistence\MessageHides` | core | Keep actor-scoped message hides inside the message owner. |
| `Poll\Internal\Models\BindsSchemaSpace` | poll | Share model binding rules for the package's two space-bound model types. |
| `Schema\Internal\Steps\V2\CreateMessageHides` | core | Define the owned personal-hide table. |
| `Spaces\Internal\Persistence\SpaceBoundModel` | core | Share core model space-key binding behavior. |
| `Support\Internal\SqliteUniqueColumns` | core | Read SQLite uniqueness metadata for the owned idempotency paths. |
| `Webhooks\Models\Internal\Concerns\FollowsSpaceKeys` | webhooks | Share key-strategy and space binding between endpoint and delivery models. |

`MessageStreamCursor` is the one additional supported type in the same inventory; it is classified Api, as described above. None of the other ten types becomes public. The copied package-local `StoredValue` helpers retain their existing boundaries; introducing a public coercion abstraction has no necessary caller in this repair.

## Verification

The exact transition map, public necessity budget and ownership conformance gates retain their existing negative controls. Previous amendments and frozen comparison bases are preserved. The root coordinator regenerates the authoritative manifests after the final source signatures and updates the corresponding proof observations; neither step permits an unrelated API delta.
