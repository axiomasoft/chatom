<?php

declare(strict_types=1);

return array (
  'contracts' =>
  array (
    'Chatom\\Actors\\Contracts\\Chatable' =>
    array (
      0 => 'getChatomAvatar(): ?string',
      1 => 'getChatomId(): int|string',
      2 => 'getChatomName(): string',
    ),
    'Chatom\\Actors\\Contracts\\UserResolver' =>
    array (
      0 => 'resolveById(int|string $id): ?\\Chatom\\Actors\\Contracts\\Chatable',
      1 => 'resolveFromRequest(\\Illuminate\\Http\\Request $request): ?\\Chatom\\Actors\\Contracts\\Chatable',
    ),
    'Chatom\\Agents\\Contracts\\AgentHandler' =>
    array (
      0 => 'handle(\\Chatom\\Messages\\Data\\SendMessageData $incoming, string $channelId): ?string',
    ),
    'Chatom\\Agents\\Contracts\\ChatAgent' =>
    array (
      0 => 'handlerKey(): string',
    ),
    'Chatom\\Attachments\\Contracts\\AttachmentProbe' =>
    array (
      0 => 'enrich(\\Illuminate\\Http\\UploadedFile $file, \\Chatom\\Attachments\\Enums\\AttachmentType $type, array $meta): array',
    ),
    'Chatom\\Attachments\\Contracts\\AttachmentStoreRepository' =>
    array (
      0 => 'storeForMessage(string $messageId, array $attachments, ?string $space = null): void',
    ),
    'Chatom\\Attachments\\Contracts\\FinalizesValidatedAttachments' =>
    array (
      0 => 'finalizeForMessage(string $messageId, array $attachments, \\Chatom\\Actors\\Contracts\\Chatable $actor, string $channelId, ?string $space = null): void',
    ),
    'Chatom\\Audit\\Contracts\\AuditRecorder' =>
    array (
      0 => 'record(\\Chatom\\Audit\\Data\\AuditRecord $record): void',
      1 => 'recorded(): array',
    ),
    'Chatom\\Channels\\Contracts\\ChannelRepository' =>
    array (
      0 => 'activeMembers(string $channelId, ?string $space = null): \\Illuminate\\Support\\Collection',
      1 => 'addMember(string $channelId, int|string $userId, \\Chatom\\Members\\Enums\\MemberRole $role, ?string $space = null): \\Chatom\\Members\\Models\\ChannelMember',
      2 => 'advanceReadWatermark(\\Chatom\\Members\\Models\\ChannelMember $member, int $targetPosition, string $lastReadMessageId, \\DateTimeInterface $readAt, ?string $space = null): \\Chatom\\ReadState\\Data\\ReadWatermarkAdvanceResult',
      3 => 'archive(\\Chatom\\Channels\\Models\\Channel $channel): void',
      4 => 'create(array $attributes, ?string $space = null): \\Chatom\\Channels\\Models\\Channel',
      5 => 'delete(\\Chatom\\Channels\\Models\\Channel $channel): void',
      6 => 'find(string $id, ?string $space = null): ?\\Chatom\\Channels\\Models\\Channel',
      7 => 'findDirectChannel(string $channelId, ?string $space = null): ?\\Chatom\\Channels\\Models\\Channel',
      8 => 'getForUser(int|string $userId, ?string $space = null): \\Illuminate\\Support\\Collection',
      9 => 'isMember(string $channelId, int|string $userId, ?string $space = null): bool',
      10 => 'lockChannelForSend(string $channelId, ?string $space = null): \\Chatom\\Channels\\Models\\Channel',
      11 => 'lockChannelTransition(string $channelId, ?string $space = null): \\Chatom\\Channels\\Models\\Channel',
      12 => 'lockMemberForReadMark(string $channelId, int|string $userId, ?string $space = null): ?\\Chatom\\Members\\Models\\ChannelMember',
      13 => 'lockMembershipTransition(string $channelId, int|string $userId, ?string $space = null): \\Chatom\\Members\\Data\\MembershipTransitionContext',
      14 => 'markMemberRead(\\Chatom\\Members\\Models\\ChannelMember $member, string $lastReadMessageId, \\DateTimeInterface $readAt): \\Chatom\\Members\\Models\\ChannelMember',
      15 => 'memberOf(string $channelId, int|string $userId, ?string $space = null): ?\\Chatom\\Members\\Models\\ChannelMember',
      16 => 'membershipsOf(int|string $userId, ?string $space = null): \\Illuminate\\Support\\Collection',
      17 => 'notifiableMemberIds(string $channelId, int|string $exceptUserId, ?string $space = null): \\Illuminate\\Support\\Collection',
      18 => 'paginateForUser(int|string $userId, ?string $type = null, bool $includeArchived = false, ?string $cursor = null, int $limit = 50, ?string $space = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      19 => 'paginateMembers(string $channelId, ?string $cursor = null, int $limit = 50, ?string $space = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      20 => 'projectLastMessageIfNewer(\\Chatom\\Channels\\Models\\Channel $channel, \\Chatom\\Messages\\Models\\Message $message): void',
      21 => 'removeMember(string $channelId, int|string $userId, ?string $space = null): void',
      22 => 'roleOf(string $channelId, int|string $userId, ?string $space = null): ?\\Chatom\\Members\\Enums\\MemberRole',
      23 => 'setMemberMute(string $channelId, int|string $userId, ?\\DateTimeInterface $until, ?string $space = null): \\Chatom\\Members\\Models\\ChannelMember',
      24 => 'totalUnreadForUser(int|string $userId, ?string $space = null): int',
      25 => 'transitionChannelDelete(\\Chatom\\Channels\\Models\\Channel $channel, int $expectedRevision): \\Chatom\\Channels\\Data\\ChannelTransitionResult',
      26 => 'transitionChannelUpdate(\\Chatom\\Channels\\Models\\Channel $channel, array $attributes, int $expectedRevision): \\Chatom\\Channels\\Data\\ChannelTransitionResult',
      27 => 'transitionMembershipAdd(\\Chatom\\Members\\Data\\MembershipTransitionContext $context, \\Chatom\\Members\\Enums\\MemberRole $role, bool $bootstrap = false): \\Chatom\\Members\\Data\\MembershipTransitionResult',
      28 => 'transitionMembershipMute(\\Chatom\\Members\\Data\\MembershipTransitionContext $context, ?\\DateTimeInterface $until): \\Chatom\\Members\\Data\\MembershipTransitionResult',
      29 => 'transitionMembershipRemove(\\Chatom\\Members\\Data\\MembershipTransitionContext $context): \\Chatom\\Members\\Data\\MembershipTransitionResult',
      30 => 'transitionMembershipRole(\\Chatom\\Members\\Data\\MembershipTransitionContext $context, \\Chatom\\Members\\Enums\\MemberRole $role, int $expectedRevision): \\Chatom\\Members\\Data\\MembershipTransitionResult',
      31 => 'update(\\Chatom\\Channels\\Models\\Channel $channel, array $attributes): \\Chatom\\Channels\\Models\\Channel',
      32 => 'updateMemberRole(string $channelId, int|string $userId, \\Chatom\\Members\\Enums\\MemberRole $role, ?string $space = null): \\Chatom\\Members\\Models\\ChannelMember',
    ),
    'Chatom\\Documents\\Contracts\\ExtensionHandler' =>
    array (
      0 => 'handle(string $actionId, mixed $value, \\Illuminate\\Database\\Eloquent\\Model $instance, \\Chatom\\Actors\\Contracts\\Chatable $actor): array',
    ),
    'Chatom\\Documents\\Contracts\\ExtensionPayload' =>
    array (
      0 => 'fromArray(array $data): \\self',
      1 => 'rules(): array',
      2 => 'toArray(): array',
    ),
    'Chatom\\Documents\\Contracts\\ProjectsActionState' =>
    array (
      0 => 'projectAction(\\Illuminate\\Database\\Eloquent\\Model $instance, \\Chatom\\Actors\\Contracts\\Chatable $actor): array',
    ),
    'Chatom\\Documents\\Contracts\\ProvidesViewerProjection' =>
    array (
      0 => 'projectForViewer(string $viewerId, array $instances): array',
    ),
    'Chatom\\Mentions\\Contracts\\MentionRepository' =>
    array (
      0 => 'forUser(int|string $userId, ?string $cursor = null, int $limit = 50, ?string $space = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      1 => 'storeForMessage(string $messageId, array $userIds, ?string $space = null): void',
    ),
    'Chatom\\Messages\\Contracts\\MessagePipe' =>
    array (
      0 => 'handle(\\Chatom\\Messages\\Data\\SendMessageData $data, \\Closure $next): mixed',
    ),
    'Chatom\\Messages\\Contracts\\MessageRepository' =>
    array (
      0 => 'countUnread(string $channelId, int|string $readerId, ?int $afterPosition, ?string $space = null): int',
      1 => 'create(array $attributes, ?string $space = null): \\Chatom\\Messages\\Models\\Message',
      2 => 'find(string $id, ?string $space = null): ?\\Chatom\\Messages\\Models\\Message',
      3 => 'findByClientMessageId(string $channelId, string $clientMessageId, ?string $space = null, int|string|null $senderId = null): ?\\Chatom\\Messages\\Models\\Message',
      4 => 'findWithTrashed(string $id, ?string $space = null): ?\\Chatom\\Messages\\Models\\Message',
      5 => 'getHistory(string $channelId, ?string $cursor = null, int $limit = 50, ?string $space = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      6 => 'latestInChannel(string $channelId, ?string $space = null): ?\\Chatom\\Messages\\Models\\Message',
      7 => 'lockMessageTransition(string $channelId, string $messageId, ?string $space = null): \\Chatom\\Operations\\Data\\MessageTransitionContext',
      8 => 'softDelete(\\Chatom\\Messages\\Models\\Message $message): void',
      9 => 'transitionMessageDelete(\\Chatom\\Operations\\Data\\MessageTransitionContext $context, int $expectedRevision): \\Chatom\\Operations\\Data\\MessageTransitionResult',
      10 => 'transitionMessageUpdate(\\Chatom\\Operations\\Data\\MessageTransitionContext $context, array $attributes, int $expectedRevision): \\Chatom\\Operations\\Data\\MessageTransitionResult',
      11 => 'update(\\Chatom\\Messages\\Models\\Message $message, array $attributes): \\Chatom\\Messages\\Models\\Message',
    ),
    'Chatom\\Messages\\Contracts\\RecoveryReader' =>
    array (
      0 => 'read(string $spaceId, string $channelId, string $actorId, int $messageLimit): array',
    ),
    'Chatom\\Messages\\Contracts\\SearchDriver' =>
    array (
      0 => 'deleteMessage(string $messageId): void',
      1 => 'indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void',
      2 => 'search(string $channelId, string $query, int $limit = 20): \\Illuminate\\Support\\Collection',
    ),
    'Chatom\\Notifications\\Contracts\\PushDriver' =>
    array (
      0 => 'send(int|string $userId, \\Chatom\\Notifications\\Data\\PushNotificationData $notification): void',
      1 => 'sendBulk(array $userIds, \\Chatom\\Notifications\\Data\\PushNotificationData $notification): void',
    ),
    'Chatom\\Operations\\Contracts\\OperationReceiptStore' =>
    array (
      0 => 'execute(\\Chatom\\Spaces\\Space $space, \\Chatom\\Operations\\Data\\ReceiptIntent $intent, \\Closure $work, ?string $isolation = null): \\Chatom\\Operations\\Data\\ReceiptResult',
    ),
    'Chatom\\Outbox\\Contracts\\OutboundEventSink' =>
    array (
      0 => 'dispatch(\\Chatom\\Outbox\\Enums\\OutboxEvent $event, array $payload, ?string $space = null): void',
    ),
    'Chatom\\Outbox\\Contracts\\OutboxConsumer' =>
    array (
      0 => 'consume(\\Chatom\\Spaces\\Space $space, \\Chatom\\Outbox\\Data\\OutboxRecord $record): bool',
      1 => 'key(): string',
    ),
    'Chatom\\Pins\\Contracts\\PinRepository' =>
    array (
      0 => 'lockPinTransition(string $channelId, string $messageId, int|string $pinnedBy, ?string $space = null): \\Chatom\\Pins\\Data\\PinTransitionContext',
      1 => 'paginateForChannel(string $channelId, ?string $cursor = null, int $limit = 50, ?string $space = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      2 => 'pin(string $channelId, string $messageId, int|string $pinnedBy, ?string $space = null): \\Chatom\\Pins\\Models\\Pin',
      3 => 'transitionPin(\\Chatom\\Pins\\Data\\PinTransitionContext $context): \\Chatom\\Pins\\Data\\PinTransitionResult',
      4 => 'transitionUnpin(\\Chatom\\Pins\\Data\\PinTransitionContext $context): \\Chatom\\Pins\\Data\\PinTransitionResult',
      5 => 'unpin(string $channelId, string $messageId, ?string $space = null): bool',
    ),
    'Chatom\\Reactions\\Contracts\\ReactionRepository' =>
    array (
      0 => 'add(string $messageId, int|string $userId, string $emoji, ?string $space = null): \\Chatom\\Reactions\\Models\\Reaction',
      1 => 'forMessage(string $messageId, ?string $space = null): \\Illuminate\\Support\\Collection',
      2 => 'lockReactionTransition(string $channelId, string $messageId, int|string $userId, string $emoji, ?string $space = null): \\Chatom\\Reactions\\Data\\ReactionTransitionContext',
      3 => 'ownReactionsForViewer(array $messageIds, int|string $userId, ?string $space = null): array',
      4 => 'projectReactionSummary(\\Chatom\\Reactions\\Data\\ReactionTransitionContext $context): void',
      5 => 'remove(string $messageId, int|string $userId, string $emoji, ?string $space = null): bool',
      6 => 'summaryFor(string $messageId, ?string $space = null): array',
      7 => 'transitionReactionAdd(\\Chatom\\Reactions\\Data\\ReactionTransitionContext $context): \\Chatom\\Reactions\\Data\\ReactionTransitionResult',
      8 => 'transitionReactionRemove(\\Chatom\\Reactions\\Data\\ReactionTransitionContext $context): \\Chatom\\Reactions\\Data\\ReactionTransitionResult',
    ),
    'Chatom\\Realtime\\Contracts\\BroadcastDriver' =>
    array (
      0 => 'toChannel(string $channelId, string $event, array $payload): void',
      1 => 'toPresence(string $channelId, string $event, array $payload): void',
      2 => 'toUser(int|string $userId, string $event, array $payload): void',
    ),
    'Chatom\\Realtime\\Contracts\\PresenceStore' =>
    array (
      0 => 'exists(string $key): bool',
      1 => 'forget(string $key): void',
      2 => 'keys(string $pattern): array',
      3 => 'lastTouchedAt(string $key): ?\\Carbon\\CarbonInterface',
      4 => 'touch(string $key, int $ttlSeconds): void',
    ),
    'Chatom\\Repair\\Contracts\\ProjectionRebuilder' =>
    array (
      0 => 'applyOne(\\Chatom\\Spaces\\Space $space, string $id): void',
      1 => 'catchUp(): bool',
      2 => 'inspect(\\Chatom\\Spaces\\Space $space, \\Chatom\\Repair\\Data\\RepairScope $scope): \\Chatom\\Repair\\Data\\RepairManifest',
      3 => 'projection(): \\Chatom\\Telemetry\\Enums\\ProjectionCode',
      4 => 'rebuildable(): bool',
    ),
    'Chatom\\Schema\\Contracts\\IdStrategy' =>
    array (
      0 => 'actor(\\Illuminate\\Database\\Schema\\Blueprint $table, string $column, bool $nullable = false): void',
      1 => 'cast(): string',
      2 => 'key(\\Illuminate\\Database\\Schema\\Blueprint $table, string $column = \'id\'): void',
      3 => 'modelConcern(): ?string',
      4 => 'reference(\\Illuminate\\Database\\Schema\\Blueprint $table, string $column, bool $nullable = false): void',
    ),
    'Chatom\\Storage\\Contracts\\AddressableStorageDriver' =>
    array (
      0 => 'locator(string $key): string',
      1 => 'storeAt(\\Illuminate\\Http\\UploadedFile $file, string $key): void',
    ),
    'Chatom\\Storage\\Contracts\\StorageDriver' =>
    array (
      0 => 'delete(string $url): bool',
      1 => 'store(\\Illuminate\\Http\\UploadedFile $file, string $path): string',
      2 => 'temporaryUrl(string $url, int $ttlSeconds = 3600): string',
    ),
    'Chatom\\Telemetry\\Contracts\\SignalRecorder' =>
    array (
      0 => 'count(\\Chatom\\Telemetry\\Enums\\SignalName $signal, int $value, array $labels = []): void',
      1 => 'gauge(\\Chatom\\Telemetry\\Enums\\SignalName $signal, float $value, array $labels = []): void',
      2 => 'trace(string $name, array $fields = []): void',
    ),
    'Chatom\\Webhooks\\Contracts\\DnsResolver' =>
    array (
      0 => 'resolve(string $host): array',
    ),
  ),
  'facade' =>
  array (
    0 => 'static ChannelService channels()',
    1 => 'static MessageService messages()',
    2 => 'static PinService pins()',
    3 => 'static PresenceService presence()',
    4 => 'static ReactionService reactions()',
    5 => 'static ReadReceiptService readReceipts()',
    6 => 'static Space space(string $name = \'default\')',
    7 => 'static SpaceRegistry spaces()',
    8 => 'static TypingService typing()',
    9 => 'static void registerSpace(ChatSpaceProvider|Space $space)',
  ),
  'exceptions' =>
  array (
    'Chatom\\Attachments\\Exceptions\\AttachmentTooLargeException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Attachments\\Exceptions\\AttachmentsDisabledException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Authorization\\Exceptions\\ActionNotAllowedException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Capabilities\\Exceptions\\CapabilityAbsentException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Channels\\Exceptions\\ChannelNotFoundException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Channels\\Exceptions\\ChannelTransitionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Channels\\Exceptions\\DirectChannelsUnsupportedException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Channels\\Exceptions\\InvalidChannelTypeException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Configuration\\Exceptions\\FrozenDefinitionException' => 'Chatom\\Configuration\\Exceptions\\InvalidConfigurationException',
    'Chatom\\Configuration\\Exceptions\\InvalidConfigurationException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Documents\\Exceptions\\DuplicateExtensionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Documents\\Exceptions\\ExtensionInstanceNotFoundException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Documents\\Exceptions\\ExtensionNotInteractiveException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Documents\\Exceptions\\InvalidExtensionDefinitionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Documents\\Exceptions\\UnknownExtensionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Errors\\Exceptions\\ChatomException' => 'RuntimeException',
    'Chatom\\Events\\Exceptions\\UnknownEventException' => 'InvalidArgumentException',
    'Chatom\\Members\\Exceptions\\MembershipTransitionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Members\\Exceptions\\NotAMemberException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Messages\\Exceptions\\InvalidPipelineException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Messages\\Exceptions\\MessageNotFoundException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Messages\\Exceptions\\MessageRejectedException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Messages\\Exceptions\\MessageTransitionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Messages\\Exceptions\\RateLimitExceededException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Operations\\Exceptions\\ReceiptConflictException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Operations\\Exceptions\\ReceiptContentionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Operations\\Exceptions\\ReceiptIntentException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Operations\\Exceptions\\ReceiptIsolationException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Operations\\Exceptions\\UnknownFingerprintVersionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Pins\\Exceptions\\PinTransitionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Reactions\\Exceptions\\ReactionNotAllowedException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Reactions\\Exceptions\\ReactionTransitionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Repair\\Exceptions\\RepairRefusedException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Spaces\\Exceptions\\MixedConnectionException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Spaces\\Exceptions\\SharedStorageException' => 'Chatom\\Configuration\\Exceptions\\InvalidConfigurationException',
    'Chatom\\Spaces\\Exceptions\\StaleScopeException' => 'Chatom\\Configuration\\Exceptions\\InvalidConfigurationException',
    'Chatom\\Spaces\\Exceptions\\UnknownSpaceConnectionException' => 'Chatom\\Configuration\\Exceptions\\InvalidConfigurationException',
    'Chatom\\Spaces\\Exceptions\\UnknownSpaceException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
    'Chatom\\Storage\\Exceptions\\StorageDriverUnavailableException' => 'Chatom\\Errors\\Exceptions\\ChatomException',
  ),
  'enums' =>
  array (
    'Chatom\\Attachments\\Enums\\AttachmentType' =>
    array (
      0 => 'image',
      1 => 'document',
      2 => 'voice',
      3 => 'video',
    ),
    'Chatom\\Attachments\\Enums\\MediaState' =>
    array (
      0 => 'staging',
      1 => 'validated',
      2 => 'finalized',
      3 => 'failed',
      4 => 'deleted',
    ),
    'Chatom\\Audit\\Enums\\AuditAction' =>
    array (
      0 => 'AUD-ROLE',
      1 => 'AUD-REMOVE',
      2 => 'AUD-MODERATE',
      3 => 'AUD-ENDPOINT',
      4 => 'AUD-REPAIR',
      5 => 'AUD-REDRIVE',
    ),
    'Chatom\\Capabilities\\Enums\\Capability' =>
    array (
      0 => 'attachments',
      1 => 'reactions',
      2 => 'pins',
      3 => 'extension_child_storage',
    ),
    'Chatom\\Capabilities\\Enums\\CapabilityState' =>
    array (
      0 => 'disabled',
      1 => 'enabled',
      2 => 'misconfigured',
      3 => 'absent',
    ),
    'Chatom\\Channels\\Enums\\ChannelAction' =>
    array (
      0 => 'send_message',
      1 => 'edit_own_message',
      2 => 'delete_own_message',
      3 => 'delete_any_message',
      4 => 'add_members',
      5 => 'remove_members',
      6 => 'update_channel',
      7 => 'pin_message',
      8 => 'mute_members',
      9 => 'add_reaction',
      10 => 'interact_with_extension',
      11 => 'create_topic',
      12 => 'accept_answer',
      13 => 'manage_tags',
    ),
    'Chatom\\Channels\\Enums\\ChannelTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'stale_revision',
      3 => 'invalid_intent',
    ),
    'Chatom\\Errors\\Enums\\ErrorCode' =>
    array (
      0 => 'action_not_allowed',
      1 => 'attachment_too_large',
      2 => 'attachments_disabled',
      3 => 'capability_absent',
      4 => 'channel_not_found',
      5 => 'direct_channels_unsupported',
      6 => 'duplicate_extension',
      7 => 'extension_instance_not_found',
      8 => 'extension_not_interactive',
      9 => 'fingerprint_mismatch',
      10 => 'fingerprint_version',
      11 => 'frozen',
      12 => 'frozen_definition',
      13 => 'feature_unavailable',
      14 => 'internal_error',
      15 => 'invalid_channel_type',
      16 => 'invalid_configuration',
      17 => 'invalid_extension_definition',
      18 => 'invalid_intent',
      19 => 'invalid_pipeline',
      20 => 'message_not_found',
      21 => 'message_rejected',
      22 => 'mixed_connection',
      23 => 'not_a_member',
      24 => 'rate_limit_exceeded',
      25 => 'repair_refused',
      26 => 'reaction_not_allowed',
      27 => 'receipt_contention',
      28 => 'receipt_isolation',
      29 => 'receipt_intent',
      30 => 'shared_storage',
      31 => 'stale_revision',
      32 => 'stale_scope',
      33 => 'storage_driver_unavailable',
      34 => 'unauthorized',
      35 => 'unauthenticated',
      36 => 'unknown_extension',
      37 => 'unknown_space',
      38 => 'unknown_space_connection',
      39 => 'validation_failed',
    ),
    'Chatom\\Events\\Enums\\EventAudience' =>
    array (
      0 => 'shared',
      1 => 'viewer',
      2 => 'presence',
      3 => 'process',
    ),
    'Chatom\\Events\\Enums\\EventKind' =>
    array (
      0 => 'domain_fact',
      1 => 'viewer_projection',
      2 => 'ephemeral',
      3 => 'in_process',
    ),
    'Chatom\\Forum\\Ranking\\Enums\\ForumFeedSort' =>
    array (
      0 => 'hot',
      1 => 'top',
      2 => 'latest',
      3 => 'new',
    ),
    'Chatom\\Forum\\Search\\Enums\\ForumSearchSort' =>
    array (
      0 => 'recent',
      1 => 'relevance',
    ),
    'Chatom\\Forum\\Subscriptions\\Enums\\ForumSubscriptionLevel' =>
    array (
      0 => 'muted',
      1 => 'normal',
      2 => 'tracking',
      3 => 'watching',
    ),
    'Chatom\\Forum\\Subscriptions\\Enums\\ForumSubscriptionTarget' =>
    array (
      0 => 'topic',
      1 => 'category',
      2 => 'tag',
    ),
    'Chatom\\Forum\\Taxonomy\\Enums\\ForumTagType' =>
    array (
      0 => 'facet',
      1 => 'topic_type',
      2 => 'pseudo_category',
      3 => 'workflow',
      4 => 'audience',
    ),
    'Chatom\\Members\\Enums\\MemberRole' =>
    array (
      0 => 'owner',
      1 => 'moderator',
      2 => 'member',
      3 => 'guest',
    ),
    'Chatom\\Members\\Enums\\MembershipTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'invalid_intent',
      3 => 'unauthorized',
      4 => 'frozen',
      5 => 'stale_revision',
    ),
    'Chatom\\Messages\\Enums\\DeleteScope' =>
    array (
      0 => 'self',
      1 => 'everyone',
    ),
    'Chatom\\Messages\\Enums\\MessageStatus' =>
    array (
      0 => 'sending',
      1 => 'sent',
      2 => 'delivered',
      3 => 'read',
      4 => 'pending',
      5 => 'hidden',
    ),
    'Chatom\\Messages\\Enums\\MessageTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'stale_revision',
      3 => 'invalid_intent',
    ),
    'Chatom\\Messages\\Enums\\MessageType' =>
    array (
      0 => 'regular',
      1 => 'system',
      2 => 'ephemeral',
      3 => 'error',
      4 => 'deleted',
    ),
    'Chatom\\Messages\\Enums\\PositionSource' =>
    array (
      0 => 'commit',
      1 => 'backfill',
    ),
    'Chatom\\Operations\\Enums\\ReceiptCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'replayed',
      3 => 'fingerprint_mismatch',
      4 => 'fingerprint_version',
      5 => 'rolled_back',
      6 => 'in_flight',
    ),
    'Chatom\\Outbox\\Enums\\OutboxEvent' =>
    array (
      0 => 'message.created',
      1 => 'message.updated',
      2 => 'message.deleted',
      3 => 'channel.created',
      4 => 'channel.updated',
      5 => 'member.added',
      6 => 'member.removed',
      7 => 'reaction.added',
      8 => 'reaction.removed',
      9 => 'message.read',
      10 => 'message.pinned',
      11 => 'message.unpinned',
      12 => 'channel.archived',
      13 => 'member.role_changed',
      14 => 'extension.updated',
    ),
    'Chatom\\Pins\\Enums\\PinTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'invalid_intent',
      3 => 'unauthorized',
    ),
    'Chatom\\Reactions\\Enums\\ReactionTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'invalid_intent',
      3 => 'unauthorized',
    ),
    'Chatom\\ReadState\\Enums\\ReadMarkTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'rejected',
    ),
    'Chatom\\Repair\\Enums\\RepairOutcome' =>
    array (
      0 => 'dry-run',
      1 => 'applied',
      2 => 'refused',
      3 => 'suppressed',
      4 => 'delivered',
    ),
    'Chatom\\Telemetry\\Enums\\MetricOperation' =>
    array (
      0 => 'message.send',
      1 => 'extension.act',
      2 => 'other',
    ),
    'Chatom\\Telemetry\\Enums\\MetricOutcome' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'replayed',
      3 => 'conflict',
      4 => 'rejected',
      5 => 'delivered',
      6 => 'retryable',
      7 => 'dead',
      8 => 'suppressed',
      9 => 'version_mismatch',
      10 => 'expired',
      11 => 'unauthorized',
      12 => 'drift',
      13 => 'ok',
    ),
    'Chatom\\Telemetry\\Enums\\ProjectionCode' =>
    array (
      0 => 'PRJ-POSITION',
      1 => 'PRJ-REVISION',
      2 => 'PRJ-UNREAD',
      3 => 'PRJ-PUBLIC-READ',
      4 => 'PRJ-REACTION',
      5 => 'PRJ-MEMBER-COUNT',
      6 => 'PRJ-ACTIVITY',
      7 => 'PRJ-FORUM-VOTE',
      8 => 'PRJ-FORUM-RANK',
      9 => 'PRJ-FORUM-SEARCH',
      10 => 'PRJ-POLL-TALLY',
      11 => 'PRJ-RECEIPT',
      12 => 'PRJ-ATTEMPT',
    ),
    'Chatom\\Telemetry\\Enums\\SignalName' =>
    array (
      0 => 'SIG-SEND-OUTCOME',
      1 => 'SIG-OUTBOX-AGE',
      2 => 'SIG-DELIVERY-ATTEMPT',
      3 => 'SIG-DLQ',
      4 => 'SIG-PROJ-DRIFT',
      5 => 'SIG-RECOVERY-FAIL',
      6 => 'SIG-CORR',
    ),
  ),
  'packages' =>
  array (
    0 =>
    array (
      'name' => 'axiomasoft/chatom',
      'provider' => 'Chatom\\ChatomServiceProvider',
    ),
    1 =>
    array (
      'name' => 'axiomasoft/chatom-attachments',
      'provider' => 'Chatom\\Attachments\\AttachmentsServiceProvider',
    ),
    2 =>
    array (
      'name' => 'axiomasoft/chatom-broadcasting',
      'provider' => 'Chatom\\Broadcasting\\BroadcastingServiceProvider',
    ),
    3 =>
    array (
      'name' => 'axiomasoft/chatom-forum',
      'provider' => 'Chatom\\Forum\\ForumServiceProvider',
    ),
    4 =>
    array (
      'name' => 'axiomasoft/chatom-full',
      'provider' => '',
    ),
    5 =>
    array (
      'name' => 'axiomasoft/chatom-poll',
      'provider' => 'Chatom\\Poll\\PollServiceProvider',
    ),
    6 =>
    array (
      'name' => 'axiomasoft/chatom-presence',
      'provider' => 'Chatom\\Presence\\PresenceServiceProvider',
    ),
    7 =>
    array (
      'name' => 'axiomasoft/chatom-search',
      'provider' => 'Chatom\\Search\\SearchServiceProvider',
    ),
    8 =>
    array (
      'name' => 'axiomasoft/chatom-voice-message',
      'provider' => 'Chatom\\VoiceMessage\\VoiceMessageServiceProvider',
    ),
    9 =>
    array (
      'name' => 'axiomasoft/chatom-webhooks',
      'provider' => 'Chatom\\Webhooks\\WebhooksServiceProvider',
    ),
  ),
  'config' =>
  array (
    'chatom.channel_types.forum_topic.attachments' => true,
    'chatom.channel_types.forum_topic.extra_pipes' =>
    array (
      0 => 'Chatom\\Forum\\Internal\\Pipeline\\ContentLimitsPipe',
    ),
    'chatom.channel_types.forum_topic.grants.guest' =>
    array (
      0 => 'add_reaction',
    ),
    'chatom.channel_types.forum_topic.grants.member' =>
    array (
      0 => 'send_message',
      1 => 'edit_own_message',
      2 => 'delete_own_message',
      3 => 'add_reaction',
      4 => 'interact_with_extension',
      5 => 'create_topic',
      6 => 'accept_answer',
    ),
    'chatom.channel_types.forum_topic.grants.moderator' =>
    array (
      0 => 'send_message',
      1 => 'edit_own_message',
      2 => 'delete_own_message',
      3 => 'delete_any_message',
      4 => 'update_channel',
      5 => 'remove_members',
      6 => 'pin_message',
      7 => 'mute_members',
      8 => 'add_reaction',
      9 => 'interact_with_extension',
      10 => 'create_topic',
      11 => 'accept_answer',
      12 => 'manage_tags',
    ),
    'chatom.channel_types.forum_topic.grants.owner' =>
    array (
      0 => 'send_message',
      1 => 'edit_own_message',
      2 => 'delete_own_message',
      3 => 'delete_any_message',
      4 => 'add_members',
      5 => 'remove_members',
      6 => 'update_channel',
      7 => 'pin_message',
      8 => 'mute_members',
      9 => 'add_reaction',
      10 => 'interact_with_extension',
      11 => 'create_topic',
      12 => 'accept_answer',
      13 => 'manage_tags',
    ),
    'chatom.channel_types.forum_topic.reactions' => true,
    'chatom.channel_types.forum_topic.read_events' => true,
    'chatom.channel_types.forum_topic.slow_mode_seconds' => 5,
    'chatom.channel_types.forum_topic.threads' => true,
    'chatom.channel_types.forum_topic.typing_events' => true,
    'chatom.content_filters.blocklist' =>
    array (
    ),
    'chatom.default_space' => 'Chatom\\Spaces\\DefaultChatSpace',
    'chatom.drivers.broadcast' => 'null',
    'chatom.drivers.presence' => 'cache',
    'chatom.drivers.push' => 'null',
    'chatom.drivers.search' => 'database',
    'chatom.drivers.storage' => 'flysystem',
    'chatom.extensions.chatom.image.interactive' => false,
    'chatom.extensions.chatom.image.node_kind' => 'block',
    'chatom.extensions.chatom.image.payload' => 'Chatom\\Attachments\\Data\\ImageData',
    'chatom.extensions.chatom.image.reference_policy' => 'snapshot',
    'chatom.extensions.chatom.image.storage' => 'attachment',
    'chatom.extensions.chatom.image.version' => 1,
    'chatom.extensions.chatom.poll.handler' => 'Chatom\\Poll\\Internal\\Handlers\\PollHandler',
    'chatom.extensions.chatom.poll.interactive' => true,
    'chatom.extensions.chatom.poll.model' => 'Chatom\\Poll\\Models\\PollExtension',
    'chatom.extensions.chatom.poll.node_kind' => 'block',
    'chatom.extensions.chatom.poll.payload' => 'Chatom\\Poll\\Data\\PollData',
    'chatom.extensions.chatom.poll.reference_policy' => 'snapshot',
    'chatom.extensions.chatom.poll.storage' => 'child_table',
    'chatom.extensions.chatom.poll.version' => 1,
    'chatom.extensions.chatom.voice-message.interactive' => false,
    'chatom.extensions.chatom.voice-message.node_kind' => 'block',
    'chatom.extensions.chatom.voice-message.payload' => 'Chatom\\VoiceMessage\\Data\\VoiceMessageData',
    'chatom.extensions.chatom.voice-message.reference_policy' => 'snapshot',
    'chatom.extensions.chatom.voice-message.storage' => 'attachment',
    'chatom.extensions.chatom.voice-message.version' => 1,
    'chatom.extra_data.enabled' => true,
    'chatom.idempotency.store' => NULL,
    'chatom.idempotency.ttl' => 600,
    'chatom.ids.default' => 'uuid7',
    'chatom.ids.strategies.bigint' => 'Chatom\\Schema\\AutoIncrementIds',
    'chatom.ids.strategies.ulid' => 'Chatom\\Schema\\UlidIds',
    'chatom.ids.strategies.uuid7' => 'Chatom\\Schema\\Uuid7Ids',
    'chatom.messages.max_content_bytes' => 65536,
    'chatom.messages.max_depth' => 64,
    'chatom.messages.max_length' => 4000,
    'chatom.messages.max_nodes' => 5000,
    'chatom.migrations.path' => NULL,
    'chatom.models.attachment' => 'Chatom\\Attachments\\Models\\Attachment',
    'chatom.models.channel' => 'Chatom\\Channels\\Models\\Channel',
    'chatom.models.member' => 'Chatom\\Members\\Models\\ChannelMember',
    'chatom.models.mention' => 'Chatom\\Mentions\\Models\\Mention',
    'chatom.models.message' => 'Chatom\\Messages\\Models\\Message',
    'chatom.models.outbox' => 'Chatom\\Outbox\\Models\\OutboxMessage',
    'chatom.models.pin' => 'Chatom\\Pins\\Models\\Pin',
    'chatom.models.reaction' => 'Chatom\\Reactions\\Models\\Reaction',
    'chatom.models.receipt' => 'Chatom\\Operations\\Models\\OperationReceipt',
    'chatom.models.webhook_delivery' => 'Chatom\\Webhooks\\Models\\WebhookDelivery',
    'chatom.models.webhook_endpoint' => 'Chatom\\Webhooks\\Models\\WebhookEndpoint',
    'chatom.operations.audit_recorder' => 'Chatom\\Audit\\DatabaseAuditRecorder',
    'chatom.operations.signal_recorder' => 'Chatom\\Telemetry\\NullSignalRecorder',
    'chatom.pagination.default_limit' => 50,
    'chatom.pagination.max_limit' => 100,
    'chatom.pipeline.send_message' =>
    array (
      0 => 'Chatom\\Messages\\Pipeline\\ValidateContent',
      1 => 'Chatom\\Messages\\Pipeline\\NormalizeContent',
      2 => 'Chatom\\Messages\\Pipeline\\ParseMentions',
      3 => 'Chatom\\Messages\\Pipeline\\AuthorizeSender',
      4 => 'Chatom\\Attachments\\Internal\\Pipeline\\ValidateAttachments',
      5 => 'Chatom\\Messages\\Pipeline\\ApplyContentFilters',
      6 => 'Chatom\\Messages\\Pipeline\\EnforceRateLimit',
      7 => 'Chatom\\Messages\\Pipeline\\PersistMessage',
      8 => 'Chatom\\Messages\\Pipeline\\PersistMentions',
      9 => 'Chatom\\Attachments\\Internal\\Pipeline\\PersistAttachments',
      10 => 'Chatom\\Messages\\Pipeline\\AttachExtensions',
      11 => 'Chatom\\Messages\\Pipeline\\BroadcastMessage',
      12 => 'Chatom\\Messages\\Pipeline\\RecordOutboxEvent',
      13 => 'Chatom\\Messages\\Pipeline\\NotifyOfflineMembers',
    ),
    'chatom.presence.heartbeat_ttl' => 30,
    'chatom.presence.typing_ttl' => 5,
    'chatom.route.middleware' =>
    array (
      0 => 'api',
    ),
    'chatom.route.prefix' => 'api/v1/chatom',
    'chatom.spaces' =>
    array (
      0 => 'Chatom\\Forum\\ForumSpaceProvider',
    ),
    'chatom.table_names.attachments' => 'chatom_attachments',
    'chatom.table_names.channels' => 'chatom_channels',
    'chatom.table_names.members' => 'chatom_members',
    'chatom.table_names.mentions' => 'chatom_mentions',
    'chatom.table_names.messages' => 'chatom_messages',
    'chatom.table_names.outbox' => 'chatom_outbox',
    'chatom.table_names.pins' => 'chatom_pins',
    'chatom.table_names.reactions' => 'chatom_reactions',
    'chatom.table_names.receipts' => 'chatom_receipts',
    'chatom.table_names.webhook_deliveries' => 'chatom_webhook_deliveries',
    'chatom.table_names.webhook_endpoints' => 'chatom_webhook_endpoints',
    'chatom.user.model' => NULL,
    'chatom.user.resolver' => NULL,
  ),
  'routes' =>
  array (
    0 =>
    array (
      'name' => 'chatom.channels.archive',
      'method' => 'POST',
      'uri' => 'channels/{channel}/archive',
    ),
    1 =>
    array (
      'name' => 'chatom.channels.attachments',
      'method' => 'POST',
      'uri' => 'channels/{channel}/attachments',
    ),
    2 =>
    array (
      'name' => 'chatom.channels.destroy',
      'method' => 'DELETE',
      'uri' => 'channels/{channel}',
    ),
    3 =>
    array (
      'name' => 'chatom.channels.index',
      'method' => 'GET',
      'uri' => 'channels',
    ),
    4 =>
    array (
      'name' => 'chatom.channels.members.destroy',
      'method' => 'DELETE',
      'uri' => 'channels/{channel}/members/{member}',
    ),
    5 =>
    array (
      'name' => 'chatom.channels.members.store',
      'method' => 'POST',
      'uri' => 'channels/{channel}/members',
    ),
    6 =>
    array (
      'name' => 'chatom.channels.pins',
      'method' => 'GET',
      'uri' => 'channels/{channel}/pins',
    ),
    7 =>
    array (
      'name' => 'chatom.channels.recovery',
      'method' => 'GET',
      'uri' => 'channels/{channel}/recovery',
    ),
    8 =>
    array (
      'name' => 'chatom.channels.search',
      'method' => 'GET',
      'uri' => 'channels/{channel}/search',
    ),
    9 =>
    array (
      'name' => 'chatom.channels.show',
      'method' => 'GET',
      'uri' => 'channels/{channel}',
    ),
    10 =>
    array (
      'name' => 'chatom.channels.store',
      'method' => 'POST',
      'uri' => 'channels',
    ),
    11 =>
    array (
      'name' => 'chatom.channels.unarchive',
      'method' => 'POST',
      'uri' => 'channels/{channel}/unarchive',
    ),
    12 =>
    array (
      'name' => 'chatom.channels.update',
      'method' => 'PATCH',
      'uri' => 'channels/{channel}',
    ),
    13 =>
    array (
      'name' => 'chatom.extensions.actions',
      'method' => 'POST',
      'uri' => 'messages/{message}/extensions/{instance}/actions',
    ),
    14 =>
    array (
      'name' => 'chatom.forum.categories.index',
      'method' => 'GET',
      'uri' => 'forum/categories',
    ),
    15 =>
    array (
      'name' => 'chatom.forum.flags.resolve',
      'method' => 'POST',
      'uri' => 'forum/flags/{id}/resolve',
    ),
    16 =>
    array (
      'name' => 'chatom.forum.messages.flag',
      'method' => 'POST',
      'uri' => 'forum/messages/{id}/flag',
    ),
    17 =>
    array (
      'name' => 'chatom.forum.messages.hide',
      'method' => 'POST',
      'uri' => 'forum/messages/{id}/hide',
    ),
    18 =>
    array (
      'name' => 'chatom.forum.messages.restore',
      'method' => 'POST',
      'uri' => 'forum/messages/{id}/restore',
    ),
    19 =>
    array (
      'name' => 'chatom.forum.messages.vote',
      'method' => 'POST',
      'uri' => 'forum/messages/{id}/vote',
    ),
    20 =>
    array (
      'name' => 'chatom.forum.search',
      'method' => 'GET',
      'uri' => 'forum/search',
    ),
    21 =>
    array (
      'name' => 'chatom.forum.subscriptions.destroy',
      'method' => 'DELETE',
      'uri' => 'forum/subscriptions',
    ),
    22 =>
    array (
      'name' => 'chatom.forum.subscriptions.index',
      'method' => 'GET',
      'uri' => 'forum/subscriptions',
    ),
    23 =>
    array (
      'name' => 'chatom.forum.subscriptions.store',
      'method' => 'POST',
      'uri' => 'forum/subscriptions',
    ),
    24 =>
    array (
      'name' => 'chatom.forum.subscriptions.update',
      'method' => 'PUT',
      'uri' => 'forum/subscriptions',
    ),
    25 =>
    array (
      'name' => 'chatom.forum.tags.index',
      'method' => 'GET',
      'uri' => 'forum/tags',
    ),
    26 =>
    array (
      'name' => 'chatom.forum.topics.accept',
      'method' => 'POST',
      'uri' => 'forum/topics/{slug}/accept',
    ),
    27 =>
    array (
      'name' => 'chatom.forum.topics.flags',
      'method' => 'GET',
      'uri' => 'forum/topics/{slug}/flags',
    ),
    28 =>
    array (
      'name' => 'chatom.forum.topics.index',
      'method' => 'GET',
      'uri' => 'forum/topics',
    ),
    29 =>
    array (
      'name' => 'chatom.forum.topics.read',
      'method' => 'POST',
      'uri' => 'forum/topics/{slug}/read',
    ),
    30 =>
    array (
      'name' => 'chatom.forum.topics.show',
      'method' => 'GET',
      'uri' => 'forum/topics/{slug}',
    ),
    31 =>
    array (
      'name' => 'chatom.forum.topics.store',
      'method' => 'POST',
      'uri' => 'forum/topics',
    ),
    32 =>
    array (
      'name' => 'chatom.mentions.index',
      'method' => 'GET',
      'uri' => 'mentions',
    ),
    33 =>
    array (
      'name' => 'chatom.messages.destroy',
      'method' => 'DELETE',
      'uri' => 'messages/{message}',
    ),
    34 =>
    array (
      'name' => 'chatom.messages.index',
      'method' => 'GET',
      'uri' => 'channels/{channel}/messages',
    ),
    35 =>
    array (
      'name' => 'chatom.messages.store',
      'method' => 'POST',
      'uri' => 'channels/{channel}/messages',
    ),
    36 =>
    array (
      'name' => 'chatom.messages.update',
      'method' => 'PATCH',
      'uri' => 'messages/{message}',
    ),
    37 =>
    array (
      'name' => 'chatom.pins.destroy',
      'method' => 'DELETE',
      'uri' => 'messages/{message}/pin',
    ),
    38 =>
    array (
      'name' => 'chatom.pins.store',
      'method' => 'POST',
      'uri' => 'messages/{message}/pin',
    ),
    39 =>
    array (
      'name' => 'chatom.presence.heartbeat',
      'method' => 'POST',
      'uri' => 'presence/heartbeat',
    ),
    40 =>
    array (
      'name' => 'chatom.presence.online',
      'method' => 'GET',
      'uri' => 'channels/{channel}/online',
    ),
    41 =>
    array (
      'name' => 'chatom.reactions.destroy',
      'method' => 'DELETE',
      'uri' => 'messages/{message}/reactions',
    ),
    42 =>
    array (
      'name' => 'chatom.reactions.store',
      'method' => 'POST',
      'uri' => 'messages/{message}/reactions',
    ),
    43 =>
    array (
      'name' => 'chatom.reads.store',
      'method' => 'POST',
      'uri' => 'channels/{channel}/read',
    ),
    44 =>
    array (
      'name' => 'chatom.reads.unread',
      'method' => 'GET',
      'uri' => 'channels/{channel}/unread',
    ),
    45 =>
    array (
      'name' => 'chatom.typing.start',
      'method' => 'POST',
      'uri' => 'channels/{channel}/typing/start',
    ),
    46 =>
    array (
      'name' => 'chatom.typing.stop',
      'method' => 'POST',
      'uri' => 'channels/{channel}/typing/stop',
    ),
  ),
  'commands' =>
  array (
    0 =>
    array (
      'name' => 'chatom:attachments:sweep',
      'signature' => 'chatom:attachments:sweep [options]',
    ),
    1 =>
    array (
      'name' => 'chatom:backfill-message-positions',
      'signature' => 'chatom:backfill-message-positions [<space>]',
    ),
    2 =>
    array (
      'name' => 'chatom:doctor',
      'signature' => 'chatom:doctor [options]',
    ),
    3 =>
    array (
      'name' => 'chatom:forum:rerank',
      'signature' => 'chatom:forum:rerank [options]',
    ),
    4 =>
    array (
      'name' => 'chatom:install',
      'signature' => 'chatom:install [options]',
    ),
    5 =>
    array (
      'name' => 'chatom:make-extension',
      'signature' => 'chatom:make-extension [options] [--] <slug>',
    ),
    6 =>
    array (
      'name' => 'chatom:make-space',
      'signature' => 'chatom:make-space [options] [--] <name>',
    ),
    7 =>
    array (
      'name' => 'chatom:prune',
      'signature' => 'chatom:prune [options]',
    ),
    8 =>
    array (
      'name' => 'chatom:redrive',
      'signature' => 'chatom:redrive [options]',
    ),
    9 =>
    array (
      'name' => 'chatom:relay',
      'signature' => 'chatom:relay [options]',
    ),
    10 =>
    array (
      'name' => 'chatom:repair',
      'signature' => 'chatom:repair [options] [--] <projection>',
    ),
    11 =>
    array (
      'name' => 'chatom:restore-rehearse',
      'signature' => 'chatom:restore-rehearse [options]',
    ),
    12 =>
    array (
      'name' => 'chatom:space:migrations',
      'signature' => 'chatom:space:migrations [options] [--] <name>',
    ),
  ),
  'publish_tags' =>
  array (
    0 =>
    array (
      'tag' => 'chatom-config',
      'path' => 'config/chatom.php',
    ),
    1 =>
    array (
      'tag' => 'chatom-migrations',
      'path' => 'database/migrations',
    ),
  ),
  'middleware' =>
  array (
    0 => 'chatom.user => Chatom\\Actors\\Internal\\Http\\Middleware\\ResolveChatomUser',
  ),
);
