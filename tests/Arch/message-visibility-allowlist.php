<?php

declare(strict_types=1);

/*
 * The methods that touch a messages table without MessageVisibility, each with the reason no reader is served by it
 * directly (MessageVisibilityTest). A point lookup returns the row whatever its status: the caller that hands it
 * to a reader decides with MessageVisibility::shows() (ResolvesChatomHttp::visibleMessageOrFail, the Authorize and
 * Reauthorize stages). `lookups` lists the methods that look a message up by id through a message repository or contract
 * without deciding visibility themselves, each with the place that decides. An entry that no longer touches a messages
 * table or looks a message up, or now narrows, fails as stale.
 */
return [
    'reads' => [
        'Chatom\\Agents\\Internal\\Services\\AgentReplyGuard::authorize' => 'P3.7 publication fence locks the trigger; AgentEligibility then checks the current owner-issued viewer visibility before any reply mutation (DurableAgentInvocationTest).',
        'Chatom\\Agents\\Internal\\Services\\AgentReplyGuard::lockAhead' => 'Locks channel and trigger identity before the delivery lease; authorize checks visibility under those locks before any reply mutation.',
        'Chatom\\Agents\\Internal\\Services\\AgentReplyGuard::lockReply' => 'Locks only the slot-owned reply identity; revise checks visibility and authored revision before editing, without exposing content.',
        'Chatom\\Agents\\Internal\\Services\\TransactionalAgentReply::messages' => 'P3.7 factory for the reply revision fence; revise locks only its journaled message and rejects hidden, pending or manually edited content (DurableAgentReplySlotsTest).',
        'Chatom\\Agents\\Internal\\Services\\TransactionalAgentReply::revise' => 'P3.7 locks the journaled draft to compare authored revision and reject withheld or manually edited content; Messages::edit reauthorizes the write and no row is exposed to a reader (DurableAgentReplySlotsTest).',
        // Owner decisions, each with the exact downstream gate that decides visibility.
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::lockInChannel' => 'P2.2 owner lock: OperationHandles binds channel and message; MessageAccess decides visibility in Reauthorize.',
        'Chatom\\Messages\\Internal\\Reads\\SqlStreamAggregates::sumOwnedMetric' => 'P2.3 owner aggregate: joins only live messages in SqlMessageListing::streamStatuses() under validated channel/scope authority.',
        // Model, relation and storage definitions: no row is read here.
        'Chatom\\Attachments\\Models\\Attachment::message' => 'model: relation definition',
        'Chatom\\Messages\\Models\\Message::configuredModelClass' => 'model: resolves the configured model class',
        'Chatom\\Messages\\Models\\Message::getTable' => 'model: resolves the space table name',
        'Chatom\\Poll\\Internal\\Models\\BindsSchemaSpace::newRelatedInstance' => 'model: shared relation factory binds the related message model to the schema space',
        'Chatom\\Poll\\Models\\Internal\\PollExtension::message' => 'model: relation definition',
        'Chatom\\Spaces\\Space::storage' => 'metadata: the table map of the space',
        'Chatom\\Spaces\\Space::storageFingerprint' => 'metadata: fingerprint of the table map',
        'Chatom\\Spaces\\Space::storageIdentity' => 'metadata: identity of the table map',

        // Factories: resolve the space-bound message model or table for the narrowed reads of their class.
        'Chatom\\Channels\\Internal\\Persistence\\EloquentChannelRepository::message' => 'factory: totalUnreadForUser narrows',
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::query' => 'factory: getHistory, latestInChannel and countUnread narrow',
        'Chatom\\Messages\\Internal\\Reads\\SqlViewerMessages::messageModel' => 'factory: history authorizes the channel and narrows status and private hides before paging.',
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::wellFormed' => 'factory: key format of the bound model',
        'Chatom\\Pins\\Internal\\Persistence\\EloquentPinRepository::message' => 'factory: lockPinTransition locks; the Authorize stage decides',
        'Chatom\\Pins\\Internal\\Views\\PinViewMapper::map' => 'reads the message relation only when the pin listing already loaded it (relationLoaded), through its narrowed with()',
        'Chatom\\Pins\\Internal\\Views\\PinViewMapper::mapMany' => 'reads the message relation only when the pin listing already loaded it (relationLoaded), through its narrowed with()',
        'Chatom\\Reactions\\Internal\\Persistence\\EloquentReactionRepository::message' => 'factory: lockReactionTransition locks; the Authorize stage decides',
        'Chatom\\Search\\Internal\\Drivers\\DatabaseSearchDriver::message' => 'factory: search answers ids of the space',
        'Chatom\\Search\\Internal\\Drivers\\DatabaseSearchDriver::search' => 'candidates: ids only (a moderator is shown withheld hits, so the driver cannot narrow); SearchService::shown() narrows each id with MessageVisibility::forViewer()',

        // Point lookups and locks: the caller decides on the row it gets (shows() before a reader sees it).
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::find' => 'lookup: by id for write paths and callers that apply MessageVisibility::shows()',
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::findWithTrashed' => 'lookup: reference validation and transitions; callers decide',
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::findByClientMessageId' => "lookup: the sender's own idempotent send retry",
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::lockMessageTransition' => 'lock: edit and delete decide on the locked row (AuthorizeMessageUpdate)',
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::threadRootOf' => 'structure: thread root of a reply; reply/parent/root ids are structural (D18 note)',
        'Chatom\\Messages\\Internal\\Persistence\\EloquentMessageRepository::storedRoot' => 'structure: thread root of a reply; reply/parent/root ids are structural (D18 note)',
        'Chatom\\Pins\\Internal\\Persistence\\EloquentPinRepository::lockPinTransition' => 'lock: AuthorizePin decides on the locked row',
        'Chatom\\Reactions\\Internal\\Persistence\\EloquentReactionRepository::lockReactionTransition' => 'lock: AuthorizeReaction decides on the locked row',

        // Writes, projections, repair, diagnostics and the trusted PHP API: no reader.
        'Chatom\\Messages\\Internal\\Persistence\\MessageBatchReader::findMany' => 'system: Messages::findMany, the trusted PHP API by id; each view carries its status',
        'Chatom\\Documents\\Internal\\Console\\UpgradeNodesCommand::handle' => 'write: operator console upgrade of stored node documents',
        'Chatom\\Documents\\Internal\\Console\\UpgradeNodesCommand::scan' => 'write: operator console upgrade of stored node documents',
        'Chatom\\Repair\\Internal\\Services\\ReactionRebuilder::applyOne' => 'repair: reaction_summary of every message row',
        'Chatom\\Repair\\Internal\\Services\\ReactionRebuilder::inspect' => 'repair: reaction_summary of every message row',
        'Chatom\\Repair\\Internal\\Services\\ThreadRootRebuilder::applyOne' => 'repair: thread_root_id of every reply row',
        'Chatom\\Repair\\Internal\\Services\\ThreadRootRebuilder::scan' => 'repair: ids of every reply row, listed for an operator to check',
        'Chatom\\Diagnostics\\Internal\\Services\\DoctorReportBuilder::build' => 'diagnostics: index metadata for chatom:doctor',
        'Chatom\\Diagnostics\\Internal\\Services\\DoctorReportBuilder::indexSlice' => 'diagnostics: index metadata for chatom:doctor',

        // Reads whose narrowing lives in a helper that also touches the table.
        'Chatom\\Mentions\\Internal\\Persistence\\EloquentMentionRepository::forUser' => 'listing: rows narrowed by visibleMessageIds() (stream); eager-loads the message of those rows',
        'Chatom\\Mentions\\Internal\\Views\\MentionViewMapper::map' => 'mapper: renders the relation a narrowed listing loaded; an unloaded one yields only channel_id',
        'Chatom\\Mentions\\Internal\\Views\\MentionViewMapper::mapMany' => 'mapper: renders the relation a narrowed listing loaded',
    ],
    'status' => [
        'Chatom\\Agents\\Internal\\Pipeline\\CaptureAgentInvocations::record' => 'P3.7 Record snapshot: withheld CompletedMessage values create no invocation; AgentEligibility checks owner visibility again before delivery.',
        'Chatom\\Agents\\Internal\\Services\\AgentEligibility::refusal' => 'P3.7 delivery rejects withheld triggers even for a moderator; ViewerMessageReader::visibilityOf also classifies current access (DurableAgentInvocationTest).',
        'Chatom\\Forum\\Internal\\Repair\\ForumSearchRebuilder::visibilityDrifted' => 'P3.5 repair inspects retained upserts for retraction; no document is returned to a reader (DurableSearchProjectionTest).',
        'Chatom\\Forum\\Search\\Internal\\Services\\ForumSearchProjector::project' => 'P3.5 shared index excludes withheld snapshots; the delivery sink rechecks current source and channel policy (DurableSearchProjectionTest).',
        'Chatom\\Messages\\Internal\\Pipeline\\RecordOfflinePush::handle' => 'P3.9 Record snapshot: withheld CompletedMessage values create no push fanout; PushDelivery reauthorizes each recipient (DurablePushContractTest).',
        'Chatom\\Notifications\\Internal\\PushDelivery::deliver' => 'P3.9 delivery rejects withheld snapshots even for moderators and requires owner channel access and ViewerMessageReader visibility (DurablePushContractTest).',
        // Owner decisions, each with the exact downstream gate that decides visibility.
        'Chatom\\Agents\\Internal\\Pipeline\\TriggerAgents::handle' => 'P2.1 AfterCommit: withheld sends trigger no agent; only the CompletedMessage value is inspected.',
        'Chatom\\Authorization\\Internal\\Services\\LockedMessageAccess::requireVisible' => 'P2.2 canonical owner visibility decision on operation-bound locked handles and current moderator seat.',
        'Chatom\\Broadcasting\\Internal\\Services\\RealtimePublisher::capture' => 'P3.4 Record snapshot: withheld CompletedMessage/MessageMutation values create no full broadcast snapshot; delivery rechecks MessageVisibility::stream.',
        'Chatom\\Documents\\Internal\\Pipeline\\NodeActions::ownedContext' => 'P2.5 refuses an owner action unless the authorized locked message is in the stream.',
        'Chatom\\Forum\\Internal\\Http\\Concerns\\ResolvesForumSpace::forumMessage' => 'P2.4: viewer visibilityOf has already admitted the post; non-moderation routes also require stream status.',
        'Chatom\\Messages\\Internal\\Pipeline\\NotifyOfflineMembers::handle' => 'P2.1 AfterCommit: withheld CompletedMessage sends no notification.',
        'Chatom\\Messages\\Internal\\Reads\\SqlMessageListing::streamStatuses' => 'P2.1 owner SQL predicate: the canonical status set used by viewer listings and stream aggregates.',
        'Chatom\\Messages\\Internal\\Services\\OperationMessageTransitions::transition' => 'P2.2 owner transition rejects invalid withheld restore targets on authorized locked handles.',
        'Chatom\\Messages\\Internal\\Reads\\ReadVisibilityRule::shows' => 'the predicate',
        'Chatom\\Messages\\Internal\\Reads\\ReadVisibilityRule::streamStatuses' => 'the predicate',
        'Chatom\\Forum\\Moderation\\Internal\\Pipeline\\PersistHidePost::handle' => 'write: the hide transition sets Hidden',
        'Chatom\\Forum\\Moderation\\Internal\\Pipeline\\PersistRestorePost::handle' => 'write: restore applies to a Hidden post only',
        'Chatom\\Forum\\Moderation\\Internal\\Pipeline\\PersistRestorePost::restoreTarget' => 'write: never restores into a withheld status',
    ],
    'lookups' => [
        // Owner decisions, each with the exact downstream gate that decides visibility.
        'Chatom\\Forum\\Moderation\\Internal\\Http\\Controllers\\ForumModerationController::hide' => 'P2.4: forumMessage performs viewer visibility checks; the operation reauthorizes current locked authority.',
        'Chatom\\Forum\\Moderation\\Internal\\Http\\Controllers\\ForumModerationController::restore' => 'P2.4: forumMessage performs viewer visibility checks; the operation reauthorizes current locked authority.',
        'Chatom\\Forum\\Search\\Internal\\Persistence\\ForumSearchReadRepository::projectCurrent' => 'P2.4: current snapshots supply snippets only after visibilityOf masks each hit and accepted pointer.',
        'Chatom\\Messages\\Internal\\Reads\\SnapshotViewerProjection::forPage' => 'P2.1 owner bridge: only per-viewer state is projected for the supplied bounded page; no model crosses the port.',
        'Chatom\\Documents\\Internal\\Services\\DocumentsApi::act' => 'trusted PHP API: node.act decides on the locked row (NodeActions::resolve)',
        'Chatom\\Forum\\Internal\\Services\\ForumActorGuard::flaggedPostIn' => 'lookup: the flag\'s post for its channel binding; PersistResolveFlag decides with lockShownPost',
        'Chatom\\Messages\\Internal\\Pipeline\\AuthorizeMessageDelete::handle' => 'delete stays possible on a withheld message; its fan-out carries the id only (WithheldEventSurfaceTest)',
        'Chatom\\Messages\\Internal\\Pipeline\\EnforceRateLimit::isIdempotentRetry' => 'lookup: the sender\'s own idempotent retry is not rate-limited; nothing of the row is returned',
        'Chatom\\Messages\\Internal\\Pipeline\\SendMessageReceipts::replay' => 'replay: MessageReplayGuard::message() applies MessageVisibility to the locked row',
        'Chatom\\Messages\\Internal\\Pipeline\\ValidateReferences::target' => 'helper: inChannel() decides with MessageVisibility for the sender (D19)',
        'Chatom\\Messages\\Internal\\Services\\MessagesApi::findMany' => 'trusted PHP API by id; each view carries its status; HTTP callers pass ids they narrowed',
        'Chatom\\Messages\\Internal\\Services\\MessagesApi::message' => 'trusted PHP API by id: find() returns the view with its status; edit() and delete() are decided by the Authorize stages on the locked row',
        'Chatom\\Messages\\Internal\\Services\\MessagePurgeService::purge' => 'trusted PHP API / MessagePurge SPI: looks up a message (including soft-deleted) solely to execute permanent GDPR/152-FZ erasure with no reader output',
        'Chatom\\Messages\\Internal\\Services\\RepositoryMessageLookup::find' => 'the MessageLookup contract: a lookup by id; its callers decide',
        'Chatom\\Pins\\Internal\\Services\\PinsApi::pin' => 'trusted PHP API: AuthorizePin decides on the locked row',
        'Chatom\\Pins\\Internal\\Services\\PinsApi::unpin' => 'trusted PHP API: AuthorizePin decides on the locked row',
        'Chatom\\Reactions\\Internal\\Services\\ReactionsApi::message' => 'trusted PHP API: AuthorizeReaction decides on the locked row',
        'Chatom\\ReadState\\Internal\\Http\\Controllers\\ReadReceiptController::store' => 'read.mark decides on the locked row (AdvanceReadWatermark: stream shows); the answer is the same either way',
        'Chatom\\ReadState\\Internal\\Services\\ReadStateApi::message' => 'trusted PHP API: read state by message id',
        'Chatom\\Repair\\Internal\\Services\\ThreadRootRebuilder::applyOne' => 'repair: thread_root_id of every reply row',
        'Chatom\\Repair\\Internal\\Services\\ThreadRootRebuilder::inspect' => 'repair: thread_root_id of every reply row',
        'Chatom\\Search\\Internal\\Http\\Controllers\\SearchController::index' => 'views of the hits SearchService::search() already narrowed with MessageVisibility',
    ],
    'decided' => [
        'Chatom\\Messages\\MessageVisibility::constrain' => 'Host wrapper delegates its already decided immutable flag to the owner predicate.',
        'Chatom\\Messages\\MessageVisibility::shows' => 'Host wrapper delegates its already decided immutable flag to the owner predicate.',
    ],
];
