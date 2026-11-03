# Durable delivery conformance amendment (P3.10)

## Approved AI transcript contract amendment (2026-11-03)

The approved transcript integration added four core types before this release
qualification. `ProjectsPublicNode` is an optional Implement SPI for the existing student-safe
projection; `PublicDocumentProjection` implements the owner projection.
`MessageContentData` is a call SPI exposing the existing send/edit content facts;
`CapturedMessageCleanup` implements the separately authorized technical cleanup.
They preserve the original Implement interfaces, current grants, pinned revisions
and the distinction between technical copies and canonical artifacts.

The ownership and API transition maps record this bounded additive amendment as
`AI-transcript`. Both SPIs are pinned to their exact candidate surfaces;
the other two types remain internal. Original baseline/inventory digests and
historical phase records remain unchanged. This classification does not accept
A/L/V/I5.3 or change native planner state. Implementation authority and remaining
owner inputs are recorded in the existing transcript handoff and result contract.

This supplements ADR 0011 with the implemented P3.1–P3.9 surface. It records ownership of additions already present in the source, rather than accepting new baseline debt. The baseline manifests, schema DDL, wire identities, source digests, relocation ceiling and existing Implement signatures remain pinned. The type inventory below comes from package ownership manifests and source declarations. The API transition map names each public addition separately and pins only the EventFamily and PluginRegistrar candidates changed by these contributions.

| Implementation owner | Scope and compatibility | Owning proofs |
| --- | --- | --- |
| core Outbox, Spaces (P3.1/P3.2) | Separate delivery ledger and immutable identities; alias storage keeps the original row origin. ConnectionWork executes the already resolved owner connection and retains the original retry budget. | DeliveryLeaseRecoveryTest, DurableAgentReplySlotsTest, ConnectionWorkTest, WriteOwnershipTest, NoRawSavepointTest |
| core Events, forum facts, webhooks payload (P3.3) | Versioned recipient policies and subscriptions are additive. Forum event families retain the forum owner. Webhooks retain their own ledger. | ForumIntegrationEventsContractTest, ForumEventAudienceTest, OwnershipGateTest, RequiredEffectsCatalogueTest |
| core Broadcasting (P3.4) | Durable broadcast capture and current privacy checks. | DurableBroadcastTest |
| core Search and forum projection (P3.5) | Local projection plus remote intent in the owning transaction. Forum owns canonical hash formation and storage coercion; no core Internal utility crosses the package boundary. | DurableSearchProjectionTest, PackageGraphTest, ApiClassificationTest |
| core Audit and forum flag audit (P3.6) | Required producers use idempotent sink contracts; the configured synchronous recorder is reached only through LegacyHostAuditAdapter and must also implement IdempotentAuditSink for required work. | DurableAuditTest, IdempotentAuditSinkContractTest, ForumFlagAuditIntentTest, LegacyHostDeprecationTest |
| core Agents and testkit legacy scenario (P3.7) | Durable handler and reply contracts are new interfaces. AgentDefinition only appends optional metadata; its existing defaults remain. Testkit validates that a selected legacy handler actually implements the host ABI. | DurableAgentInvocationTest, DurableAgentReplySlotsTest, LegacyHostDeprecationTest |
| core Notifications, push settings and pipeline (P3.9) | Durable push remains opt-in through delivery_mode and destination_revisions. Existing push driver Implement methods and notification constructor remain. | DurablePushContractTest, PushFanoutRecoveryTest, ProviderRegistrationTest |

The new call-SPI services DeliveryWriter, AuditIntents, SearchProjectionSource and SearchProjectionWriter expose only public ports and the framework Container in their constructors. Settings, compiled contributions and private storage remain private dependencies resolved during construction. Laravel container resolution retains their existing lifetimes. No existing Implement interface changes.

The mutation inventory adds the same 107 source files using the existing owner and risk-zone calculation (`scripts/mutation.php --refresh-inventory`). It removes no member. Declaration hashes change only for the five still body-free contracts below. MutationPlan continues to validate both the exact hash and the absence of executable bodies; thresholds and existing executable coverage are unchanged.

- `packages/core/src/Agents/Contracts/AgentHandler.php`
- `packages/core/src/Agents/Contracts/AgentReply.php`
- `packages/core/src/Audit/Contracts/AuditRecorder.php`
- `packages/core/src/Channels/Internal/Contracts/ChannelRepository.php`
- `packages/core/src/Outbox/Contracts/OutboxConsumer.php`

The schema goldens keep their exact bytes. Their existing custom CRM prefix happens to meet the agent reply table suffix at a retired glossary substring. Only the exact physical table, index and constraint identifiers at the four golden paths are preserved. GlossaryTest proves that an additional retired term and a copied identifier at another path still fail; the matcher itself is unchanged. BaselineDdlTest and BaselineDumpTest bind these names to the real schema steps and mappings.

The message visibility inventory records only snapshot capture, repair retraction and delivery-time refusal methods. Each delivery still checks the current owner visibility; moderator access never admits a withheld message to a shared index, agent trigger or push preview. The removed ProjectSearchDocument lookup no longer performs that lookup after the synchronous projector change.

## Type ownership additions

The independent `examples/acme-badge` lifecycle uses the same ledger: `acme.badge.award`
records the closed-schema `acme.badge.awarded.integration` event and `acme.badge.notify` intent
inside its space transaction. There is no badge-specific delivery scanner. The process family
`acme.badge.awarded` remains best effort. Executable contracts distinguish no wakeup,
receiver acceptance followed by lost response, and an expired unacknowledged lease after
the handler effect; each repeats the same stable key. This is deterministic crash-state
replay, not a claim that every OS/process fault was injected.

Projection repair reconstructs `badge_award_projection` from authoritative awards and changes
neither awards nor delivery rows. The receiver owns deduplication; a legacy transport that
does not honor the key may apply a repeated external effect. Local intent atomicity does not
extend to the receiver database. See [HTTP contributions](/reference/http-contributions)
and the [upgrade runbook](/upgrade#durable-offline-push) for deployment/context limits.

| Type | Package owner | Marker | Source |
| --- | --- | --- | --- |
| `Chatom\Agents\Contracts\DurableAgentHandler` | core | SpiI | `packages/core/src/Agents/Contracts/DurableAgentHandler.php` |
| `Chatom\Agents\Contracts\DurableAgentReply` | core | SpiC | `packages/core/src/Agents/Contracts/DurableAgentReply.php` |
| `Chatom\Agents\Data\AgentInvocation` | core | SpiC | `packages/core/src/Agents/Data/AgentInvocation.php` |
| `Chatom\Agents\Data\AgentMessageSnapshot` | core | SpiC | `packages/core/src/Agents/Data/AgentMessageSnapshot.php` |
| `Chatom\Agents\Internal\Compatibility\LegacyHostAgentAdapter` | core | internal | `packages/core/src/Agents/Internal/Compatibility/LegacyHostAgentAdapter.php` |
| `Chatom\Agents\Internal\Pipeline\CaptureAgentInvocations` | core | internal | `packages/core/src/Agents/Internal/Pipeline/CaptureAgentInvocations.php` |
| `Chatom\Agents\Internal\Services\AgentDelivery` | core | internal | `packages/core/src/Agents/Internal/Services/AgentDelivery.php` |
| `Chatom\Agents\Internal\Services\AgentEligibility` | core | internal | `packages/core/src/Agents/Internal/Services/AgentEligibility.php` |
| `Chatom\Agents\Internal\Services\AgentReplyException` | core | internal | `packages/core/src/Agents/Internal/Services/AgentReplyException.php` |
| `Chatom\Agents\Internal\Services\AgentReplyGuard` | core | internal | `packages/core/src/Agents/Internal/Services/AgentReplyGuard.php` |
| `Chatom\Agents\Internal\Services\InvocationPayload` | core | internal | `packages/core/src/Agents/Internal/Services/InvocationPayload.php` |
| `Chatom\Agents\Internal\Services\TransactionalAgentReply` | core | internal | `packages/core/src/Agents/Internal/Services/TransactionalAgentReply.php` |
| `Chatom\Audit\AuditIntents` | core | SpiC | `packages/core/src/Audit/AuditIntents.php` |
| `Chatom\Audit\Contracts\IdempotentAuditSink` | core | SpiI | `packages/core/src/Audit/Contracts/IdempotentAuditSink.php` |
| `Chatom\Audit\Data\AuditId` | core | SpiC | `packages/core/src/Audit/Data/AuditId.php` |
| `Chatom\Audit\Data\AuditIntent` | core | SpiC | `packages/core/src/Audit/Data/AuditIntent.php` |
| `Chatom\Audit\Data\AuditSinkDefinition` | core | SpiC | `packages/core/src/Audit/Data/AuditSinkDefinition.php` |
| `Chatom\Audit\Enums\AuditAppendResult` | core | SpiC | `packages/core/src/Audit/Enums/AuditAppendResult.php` |
| `Chatom\Audit\Exceptions\AuditContentConflict` | core | SpiC | `packages/core/src/Audit/Exceptions/AuditContentConflict.php` |
| `Chatom\Audit\Internal\AuditContent` | core | internal | `packages/core/src/Audit/Internal/AuditContent.php` |
| `Chatom\Audit\Internal\AuditDelivery` | core | internal | `packages/core/src/Audit/Internal/AuditDelivery.php` |
| `Chatom\Audit\Internal\AuditSection` | core | internal | `packages/core/src/Audit/Internal/AuditSection.php` |
| `Chatom\Audit\Internal\AuditSettings` | core | internal | `packages/core/src/Audit/Internal/AuditSettings.php` |
| `Chatom\Audit\Internal\LegacyHostAuditAdapter` | core | internal | `packages/core/src/Audit/Internal/LegacyHostAuditAdapter.php` |
| `Chatom\Audit\Internal\RecordOperationAudit` | core | internal | `packages/core/src/Audit/Internal/RecordOperationAudit.php` |
| `Chatom\Broadcasting\Internal\Services\BroadcastDelivery` | core | internal | `packages/core/src/Broadcasting/Internal/Services/BroadcastDelivery.php` |
| `Chatom\Broadcasting\Internal\Services\BroadcastPrivacy` | core | internal | `packages/core/src/Broadcasting/Internal/Services/BroadcastPrivacy.php` |
| `Chatom\Broadcasting\Internal\Services\BroadcastWakeup` | core | internal | `packages/core/src/Broadcasting/Internal/Services/BroadcastWakeup.php` |
| `Chatom\Configuration\Data\PushSettings` | core | SpiC | `packages/core/src/Configuration/Data/PushSettings.php` |
| `Chatom\Configuration\Internal\Sections\PushSection` | core | internal | `packages/core/src/Configuration/Internal/Sections/PushSection.php` |
| `Chatom\Diagnostics\Internal\Services\PushReadiness` | core | internal | `packages/core/src/Diagnostics/Internal/Services/PushReadiness.php` |
| `Chatom\Events\Contracts\IntegrationEventHandler` | core | SpiI | `packages/core/src/Events/Contracts/IntegrationEventHandler.php` |
| `Chatom\Events\Contracts\IntegrationEvents` | core | SpiC | `packages/core/src/Events/Contracts/IntegrationEvents.php` |
| `Chatom\Events\Enums\EventRecipientPolicy` | core | SpiC | `packages/core/src/Events/Enums/EventRecipientPolicy.php` |
| `Chatom\Events\EventDelivery` | core | SpiC | `packages/core/src/Events/EventDelivery.php` |
| `Chatom\Events\EventId` | core | SpiC | `packages/core/src/Events/EventId.php` |
| `Chatom\Events\EventSubscription` | core | SpiC | `packages/core/src/Events/EventSubscription.php` |
| `Chatom\Events\IntegrationEvent` | core | SpiC | `packages/core/src/Events/IntegrationEvent.php` |
| `Chatom\Events\Internal\EventAuthorization` | core | internal | `packages/core/src/Events/Internal/EventAuthorization.php` |
| `Chatom\Events\Internal\EventSchema` | core | internal | `packages/core/src/Events/Internal/EventSchema.php` |
| `Chatom\Events\Internal\IntegrationEventFanout` | core | internal | `packages/core/src/Events/Internal/IntegrationEventFanout.php` |
| `Chatom\Events\Internal\IntegrationEventRecorder` | core | internal | `packages/core/src/Events/Internal/IntegrationEventRecorder.php` |
| `Chatom\Events\Internal\IntegrationSubscriptionDelivery` | core | internal | `packages/core/src/Events/Internal/IntegrationSubscriptionDelivery.php` |
| `Chatom\Forum\Audit\Internal\ForumFlagAuditConsumer` | forum | internal | `packages/forum/src/Audit/Internal/ForumFlagAuditConsumer.php` |
| `Chatom\Forum\Internal\Events\ForumEventCatalogue` | forum | internal | `packages/forum/src/Internal/Events/ForumEventCatalogue.php` |
| `Chatom\Forum\Internal\Events\ForumEventFacts` | forum | internal | `packages/forum/src/Internal/Events/ForumEventFacts.php` |
| `Chatom\Forum\Internal\Events\ForumFact` | forum | internal | `packages/forum/src/Internal/Events/ForumFact.php` |
| `Chatom\Forum\Internal\Events\RecordForumEvents` | forum | internal | `packages/forum/src/Internal/Events/RecordForumEvents.php` |
| `Chatom\Forum\Search\Internal\Schema\V1\CreateSearchProjectionState` | forum | internal | `packages/forum/src/Search/Internal/Schema/V1/CreateSearchProjectionState.php` |
| `Chatom\Forum\Search\Internal\Services\ForumSearchProjector` | forum | internal | `packages/forum/src/Search/Internal/Services/ForumSearchProjector.php` |
| `Chatom\Forum\Search\Internal\Services\ProjectForumSearchChanges` | forum | internal | `packages/forum/src/Search/Internal/Services/ProjectForumSearchChanges.php` |
| `Chatom\Forum\Search\Internal\Services\RetractPrivateChannelSearch` | forum | internal | `packages/forum/src/Search/Internal/Services/RetractPrivateChannelSearch.php` |
| `Chatom\Messages\Internal\Pipeline\RecordOfflinePush` | core | internal | `packages/core/src/Messages/Internal/Pipeline/RecordOfflinePush.php` |
| `Chatom\Notifications\Contracts\IdempotentPushDriver` | core | SpiI | `packages/core/src/Notifications/Contracts/IdempotentPushDriver.php` |
| `Chatom\Notifications\Enums\PushDeliveryMode` | core | SpiC | `packages/core/src/Notifications/Enums/PushDeliveryMode.php` |
| `Chatom\Notifications\Internal\CapturePushDispatchPolicy` | core | internal | `packages/core/src/Notifications/Internal/CapturePushDispatchPolicy.php` |
| `Chatom\Notifications\Internal\PushDelivery` | core | internal | `packages/core/src/Notifications/Internal/PushDelivery.php` |
| `Chatom\Notifications\Internal\PushDestination` | core | internal | `packages/core/src/Notifications/Internal/PushDestination.php` |
| `Chatom\Notifications\Internal\PushDispatchPolicy` | core | internal | `packages/core/src/Notifications/Internal/PushDispatchPolicy.php` |
| `Chatom\Notifications\Internal\PushFanout` | core | internal | `packages/core/src/Notifications/Internal/PushFanout.php` |
| `Chatom\Notifications\Internal\PushIdentity` | core | internal | `packages/core/src/Notifications/Internal/PushIdentity.php` |
| `Chatom\Notifications\Internal\PushPayload` | core | internal | `packages/core/src/Notifications/Internal/PushPayload.php` |
| `Chatom\Notifications\Internal\WakePushRelay` | core | internal | `packages/core/src/Notifications/Internal/WakePushRelay.php` |
| `Chatom\Outbox\Contracts\DeliveryHandler` | core | SpiI | `packages/core/src/Outbox/Contracts/DeliveryHandler.php` |
| `Chatom\Outbox\Contracts\RestrictedOutboxConsumer` | core | SpiI | `packages/core/src/Outbox/Contracts/RestrictedOutboxConsumer.php` |
| `Chatom\Outbox\Data\DeliveryDefinition` | core | SpiC | `packages/core/src/Outbox/Data/DeliveryDefinition.php` |
| `Chatom\Outbox\Data\DeliveryId` | core | SpiC | `packages/core/src/Outbox/Data/DeliveryId.php` |
| `Chatom\Outbox\Data\DeliveryRecord` | core | SpiC | `packages/core/src/Outbox/Data/DeliveryRecord.php` |
| `Chatom\Outbox\Data\DeliveryResult` | core | SpiC | `packages/core/src/Outbox/Data/DeliveryResult.php` |
| `Chatom\Outbox\Data\DeliverySource` | core | SpiC | `packages/core/src/Outbox/Data/DeliverySource.php` |
| `Chatom\Outbox\DeliveryWriter` | core | SpiC | `packages/core/src/Outbox/DeliveryWriter.php` |
| `Chatom\Outbox\Enums\DeliveryOutcome` | core | SpiC | `packages/core/src/Outbox/Enums/DeliveryOutcome.php` |
| `Chatom\Outbox\Enums\DeliverySourceKind` | core | SpiC | `packages/core/src/Outbox/Enums/DeliverySourceKind.php` |
| `Chatom\Outbox\Exceptions\DeliveryIntentConflict` | core | SpiC | `packages/core/src/Outbox/Exceptions/DeliveryIntentConflict.php` |
| `Chatom\Outbox\Internal\DeliveryClaim` | core | internal | `packages/core/src/Outbox/Internal/DeliveryClaim.php` |
| `Chatom\Outbox\Internal\DeliveryClock` | core | internal | `packages/core/src/Outbox/Internal/DeliveryClock.php` |
| `Chatom\Outbox\Internal\DeliveryJson` | core | internal | `packages/core/src/Outbox/Internal/DeliveryJson.php` |
| `Chatom\Outbox\Internal\DeliveryLeases` | core | internal | `packages/core/src/Outbox/Internal/DeliveryLeases.php` |
| `Chatom\Outbox\Internal\DeliveryOperator` | core | internal | `packages/core/src/Outbox/Internal/DeliveryOperator.php` |
| `Chatom\Outbox\Internal\DeliveryProgress` | core | internal | `packages/core/src/Outbox/Internal/DeliveryProgress.php` |
| `Chatom\Outbox\Internal\DeliveryRelay` | core | internal | `packages/core/src/Outbox/Internal/DeliveryRelay.php` |
| `Chatom\Outbox\Internal\DeliveryRows` | core | internal | `packages/core/src/Outbox/Internal/DeliveryRows.php` |
| `Chatom\Outbox\Internal\DeliveryStorage` | core | internal | `packages/core/src/Outbox/Internal/DeliveryStorage.php` |
| `Chatom\Outbox\Internal\DeliveryTimeout` | core | internal | `packages/core/src/Outbox/Internal/DeliveryTimeout.php` |
| `Chatom\Outbox\Internal\FanoutSettlement` | core | internal | `packages/core/src/Outbox/Internal/FanoutSettlement.php` |
| `Chatom\Outbox\Internal\RelayDoctor` | core | internal | `packages/core/src/Outbox/Internal/RelayDoctor.php` |
| `Chatom\Outbox\Internal\RelayHeartbeat` | core | internal | `packages/core/src/Outbox/Internal/RelayHeartbeat.php` |
| `Chatom\Outbox\Internal\RelayTenant` | core | internal | `packages/core/src/Outbox/Internal/RelayTenant.php` |
| `Chatom\Schema\Internal\Steps\V1\AddNotificationJoinPosition` | core | internal | `packages/core/src/Schema/Internal/Steps/V1/AddNotificationJoinPosition.php` |
| `Chatom\Schema\Internal\Steps\V1\CreateAgentReplyChanges` | core | internal | `packages/core/src/Schema/Internal/Steps/V1/CreateAgentReplyChanges.php` |
| `Chatom\Schema\Internal\Steps\V1\CreateAgentReplySlots` | core | internal | `packages/core/src/Schema/Internal/Steps/V1/CreateAgentReplySlots.php` |
| `Chatom\Schema\Internal\Steps\V1\CreateOutboxDeliveries` | core | internal | `packages/core/src/Schema/Internal/Steps/V1/CreateOutboxDeliveries.php` |
| `Chatom\Search\Contracts\SearchProjectionSink` | core | SpiI | `packages/core/src/Search/Contracts/SearchProjectionSink.php` |
| `Chatom\Search\Data\SearchProjectionDefinition` | core | SpiC | `packages/core/src/Search/Data/SearchProjectionDefinition.php` |
| `Chatom\Search\Data\SearchProjectionMutation` | core | SpiC | `packages/core/src/Search/Data/SearchProjectionMutation.php` |
| `Chatom\Search\Enums\ProjectionMutationKind` | core | SpiC | `packages/core/src/Search/Enums/ProjectionMutationKind.php` |
| `Chatom\Search\Enums\ProjectionWriteResult` | core | SpiC | `packages/core/src/Search/Enums/ProjectionWriteResult.php` |
| `Chatom\Search\Exceptions\ProjectionContentConflict` | core | SpiC | `packages/core/src/Search/Exceptions/ProjectionContentConflict.php` |
| `Chatom\Search\Internal\SearchProjectionDelivery` | core | internal | `packages/core/src/Search/Internal/SearchProjectionDelivery.php` |
| `Chatom\Search\Internal\SearchProjectionPrivacy` | core | internal | `packages/core/src/Search/Internal/SearchProjectionPrivacy.php` |
| `Chatom\Search\Internal\SearchProjectionSection` | core | internal | `packages/core/src/Search/Internal/SearchProjectionSection.php` |
| `Chatom\Search\Internal\SearchProjectionSettings` | core | internal | `packages/core/src/Search/Internal/SearchProjectionSettings.php` |
| `Chatom\Search\SearchProjectionSource` | core | SpiC | `packages/core/src/Search/SearchProjectionSource.php` |
| `Chatom\Search\SearchProjectionWriter` | core | SpiC | `packages/core/src/Search/SearchProjectionWriter.php` |
| `Chatom\Spaces\Internal\Services\ConnectionWork` | core | internal | `packages/core/src/Spaces/Internal/Services/ConnectionWork.php` |
| `Chatom\Testkit\Internal\Compatibility\LegacyAgentHandler` | testkit | internal | `packages/testkit/src/Internal/Compatibility/LegacyAgentHandler.php` |
| `Chatom\Webhooks\Internal\Services\SharedIntegrationPayload` | webhooks | internal | `packages/webhooks/src/Internal/Services/SharedIntegrationPayload.php` |
