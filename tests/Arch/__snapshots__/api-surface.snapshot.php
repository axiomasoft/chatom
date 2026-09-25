<?php

declare(strict_types=1);

return array (
  'contracts' =>
  array (
    'Chatom\\Contracts\\AgentHandler' =>
    array (
      0 => 'handle(\\Chatom\\Data\\Messages\\SendMessageData $incoming, string $channelId): ?string',
    ),
    'Chatom\\Contracts\\Attachments\\AttachmentProbe' =>
    array (
      0 => 'enrich(\\Illuminate\\Http\\UploadedFile $file, \\Chatom\\Enums\\Attachments\\AttachmentType $type, array $meta): array',
    ),
    'Chatom\\Contracts\\Attachments\\AttachmentStoreRepository' =>
    array (
      0 => 'storeForMessage(string $messageId, array $attachments, ?string $panel = null): void',
    ),
    'Chatom\\Contracts\\Attachments\\FinalizesValidatedAttachments' =>
    array (
      0 => 'finalizeForMessage(string $messageId, array $attachments, \\Chatom\\Contracts\\Chatable $actor, string $channelId, ?string $panel = null): void',
    ),
    'Chatom\\Contracts\\Audit\\AuditRecorder' =>
    array (
      0 => 'record(\\Chatom\\Data\\Audit\\AuditRecord $record): void',
      1 => 'recorded(): array',
    ),
    'Chatom\\Contracts\\Channels\\ChannelRepository' =>
    array (
      0 => 'activeMembers(string $channelId, ?string $panel = null): \\Illuminate\\Support\\Collection',
      1 => 'addMember(string $channelId, int|string $userId, \\Chatom\\Enums\\Members\\MemberRole $role, ?string $panel = null): \\Chatom\\Models\\Members\\ChannelMember',
      2 => 'advanceReadWatermark(\\Chatom\\Models\\Members\\ChannelMember $member, int $targetPosition, string $lastReadMessageId, \\DateTimeInterface $readAt, ?string $panel = null): \\Chatom\\Operations\\ReadWatermarkAdvanceResult',
      3 => 'archive(\\Chatom\\Models\\Channels\\Channel $channel): void',
      4 => 'create(array $attributes, ?string $panel = null): \\Chatom\\Models\\Channels\\Channel',
      5 => 'delete(\\Chatom\\Models\\Channels\\Channel $channel): void',
      6 => 'find(string $id, ?string $panel = null): ?\\Chatom\\Models\\Channels\\Channel',
      7 => 'findDirectChannel(string $channelId, ?string $panel = null): ?\\Chatom\\Models\\Channels\\Channel',
      8 => 'getForUser(int|string $userId, ?string $panel = null): \\Illuminate\\Support\\Collection',
      9 => 'isMember(string $channelId, int|string $userId, ?string $panel = null): bool',
      10 => 'lockChannelForSend(string $channelId, ?string $panel = null): \\Chatom\\Models\\Channels\\Channel',
      11 => 'lockChannelTransition(string $channelId, ?string $panel = null): \\Chatom\\Models\\Channels\\Channel',
      12 => 'lockMemberForReadMark(string $channelId, int|string $userId, ?string $panel = null): ?\\Chatom\\Models\\Members\\ChannelMember',
      13 => 'lockMembershipTransition(string $channelId, int|string $userId, ?string $panel = null): \\Chatom\\Operations\\MembershipTransitionContext',
      14 => 'markMemberRead(\\Chatom\\Models\\Members\\ChannelMember $member, string $lastReadMessageId, \\DateTimeInterface $readAt): \\Chatom\\Models\\Members\\ChannelMember',
      15 => 'memberOf(string $channelId, int|string $userId, ?string $panel = null): ?\\Chatom\\Models\\Members\\ChannelMember',
      16 => 'membershipsOf(int|string $userId, ?string $panel = null): \\Illuminate\\Support\\Collection',
      17 => 'notifiableMemberIds(string $channelId, int|string $exceptUserId, ?string $panel = null): \\Illuminate\\Support\\Collection',
      18 => 'paginateForUser(int|string $userId, ?string $type = null, bool $includeArchived = false, ?string $cursor = null, int $limit = 50, ?string $panel = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      19 => 'paginateMembers(string $channelId, ?string $cursor = null, int $limit = 50, ?string $panel = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      20 => 'projectLastMessageIfNewer(\\Chatom\\Models\\Channels\\Channel $channel, \\Chatom\\Models\\Messages\\Message $message): void',
      21 => 'removeMember(string $channelId, int|string $userId, ?string $panel = null): void',
      22 => 'roleOf(string $channelId, int|string $userId, ?string $panel = null): ?\\Chatom\\Enums\\Members\\MemberRole',
      23 => 'setMemberMute(string $channelId, int|string $userId, ?\\DateTimeInterface $until, ?string $panel = null): \\Chatom\\Models\\Members\\ChannelMember',
      24 => 'totalUnreadForUser(int|string $userId, ?string $panel = null): int',
      25 => 'transitionChannelDelete(\\Chatom\\Models\\Channels\\Channel $channel, int $expectedRevision): \\Chatom\\Operations\\ChannelTransitionResult',
      26 => 'transitionChannelUpdate(\\Chatom\\Models\\Channels\\Channel $channel, array $attributes, int $expectedRevision): \\Chatom\\Operations\\ChannelTransitionResult',
      27 => 'transitionMembershipAdd(\\Chatom\\Operations\\MembershipTransitionContext $context, \\Chatom\\Enums\\Members\\MemberRole $role, bool $bootstrap = false): \\Chatom\\Operations\\MembershipTransitionResult',
      28 => 'transitionMembershipMute(\\Chatom\\Operations\\MembershipTransitionContext $context, ?\\DateTimeInterface $until): \\Chatom\\Operations\\MembershipTransitionResult',
      29 => 'transitionMembershipRemove(\\Chatom\\Operations\\MembershipTransitionContext $context): \\Chatom\\Operations\\MembershipTransitionResult',
      30 => 'transitionMembershipRole(\\Chatom\\Operations\\MembershipTransitionContext $context, \\Chatom\\Enums\\Members\\MemberRole $role, int $expectedRevision): \\Chatom\\Operations\\MembershipTransitionResult',
      31 => 'update(\\Chatom\\Models\\Channels\\Channel $channel, array $attributes): \\Chatom\\Models\\Channels\\Channel',
      32 => 'updateMemberRole(string $channelId, int|string $userId, \\Chatom\\Enums\\Members\\MemberRole $role, ?string $panel = null): \\Chatom\\Models\\Members\\ChannelMember',
    ),
    'Chatom\\Contracts\\ChatAgent' =>
    array (
      0 => 'handlerKey(): string',
    ),
    'Chatom\\Contracts\\Chatable' =>
    array (
      0 => 'getChatomAvatar(): ?string',
      1 => 'getChatomId(): int|string',
      2 => 'getChatomName(): string',
    ),
    'Chatom\\Contracts\\Drivers\\AddressableStorageDriver' =>
    array (
      0 => 'locator(string $key): string',
      1 => 'storeAt(\\Illuminate\\Http\\UploadedFile $file, string $key): void',
    ),
    'Chatom\\Contracts\\Drivers\\BroadcastDriver' =>
    array (
      0 => 'toChannel(string $channelId, string $event, array $payload): void',
      1 => 'toPresence(string $channelId, string $event, array $payload): void',
      2 => 'toUser(int|string $userId, string $event, array $payload): void',
    ),
    'Chatom\\Contracts\\Drivers\\PushDriver' =>
    array (
      0 => 'send(int|string $userId, \\Chatom\\Data\\Messages\\PushNotificationData $notification): void',
      1 => 'sendBulk(array $userIds, \\Chatom\\Data\\Messages\\PushNotificationData $notification): void',
    ),
    'Chatom\\Contracts\\Drivers\\SearchDriver' =>
    array (
      0 => 'deleteMessage(string $messageId): void',
      1 => 'indexMessage(string $channelId, string $messageId, string $body, array $meta = []): void',
      2 => 'search(string $channelId, string $query, int $limit = 20): \\Illuminate\\Support\\Collection',
    ),
    'Chatom\\Contracts\\Drivers\\StorageDriver' =>
    array (
      0 => 'delete(string $url): bool',
      1 => 'store(\\Illuminate\\Http\\UploadedFile $file, string $path): string',
      2 => 'temporaryUrl(string $url, int $ttlSeconds = 3600): string',
    ),
    'Chatom\\Contracts\\Extensions\\ExtensionHandler' =>
    array (
      0 => 'handle(string $actionId, mixed $value, \\Illuminate\\Database\\Eloquent\\Model $instance, \\Chatom\\Contracts\\Chatable $actor): array',
    ),
    'Chatom\\Contracts\\Extensions\\ExtensionPayload' =>
    array (
      0 => 'fromArray(array $data): \\self',
      1 => 'rules(): array',
      2 => 'toArray(): array',
    ),
    'Chatom\\Contracts\\Extensions\\ProjectsActionState' =>
    array (
      0 => 'projectAction(\\Illuminate\\Database\\Eloquent\\Model $instance, \\Chatom\\Contracts\\Chatable $actor): array',
    ),
    'Chatom\\Contracts\\Extensions\\ProvidesViewerProjection' =>
    array (
      0 => 'projectForViewer(string $viewerId, array $instances): array',
    ),
    'Chatom\\Contracts\\IdStrategy' =>
    array (
      0 => 'actor(\\Illuminate\\Database\\Schema\\Blueprint $table, string $column, bool $nullable = false): void',
      1 => 'cast(): string',
      2 => 'key(\\Illuminate\\Database\\Schema\\Blueprint $table, string $column = \'id\'): void',
      3 => 'modelConcern(): ?string',
      4 => 'reference(\\Illuminate\\Database\\Schema\\Blueprint $table, string $column, bool $nullable = false): void',
    ),
    'Chatom\\Contracts\\Mentions\\MentionRepository' =>
    array (
      0 => 'forUser(int|string $userId, ?string $cursor = null, int $limit = 50, ?string $panel = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      1 => 'storeForMessage(string $messageId, array $userIds, ?string $panel = null): void',
    ),
    'Chatom\\Contracts\\Messages\\MessagePipe' =>
    array (
      0 => 'handle(\\Chatom\\Data\\Messages\\SendMessageData $data, \\Closure $next): mixed',
    ),
    'Chatom\\Contracts\\Messages\\MessageRepository' =>
    array (
      0 => 'countUnread(string $channelId, int|string $readerId, ?int $afterPosition, ?string $panel = null): int',
      1 => 'create(array $attributes, ?string $panel = null): \\Chatom\\Models\\Messages\\Message',
      2 => 'find(string $id, ?string $panel = null): ?\\Chatom\\Models\\Messages\\Message',
      3 => 'findByClientMessageId(string $channelId, string $clientMessageId, ?string $panel = null, int|string|null $senderId = null): ?\\Chatom\\Models\\Messages\\Message',
      4 => 'findWithTrashed(string $id, ?string $panel = null): ?\\Chatom\\Models\\Messages\\Message',
      5 => 'getHistory(string $channelId, ?string $cursor = null, int $limit = 50, ?string $panel = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      6 => 'latestInChannel(string $channelId, ?string $panel = null): ?\\Chatom\\Models\\Messages\\Message',
      7 => 'lockMessageTransition(string $channelId, string $messageId, ?string $panel = null): \\Chatom\\Operations\\MessageTransitionContext',
      8 => 'softDelete(\\Chatom\\Models\\Messages\\Message $message): void',
      9 => 'transitionMessageDelete(\\Chatom\\Operations\\MessageTransitionContext $context, int $expectedRevision): \\Chatom\\Operations\\MessageTransitionResult',
      10 => 'transitionMessageUpdate(\\Chatom\\Operations\\MessageTransitionContext $context, array $attributes, int $expectedRevision): \\Chatom\\Operations\\MessageTransitionResult',
      11 => 'update(\\Chatom\\Models\\Messages\\Message $message, array $attributes): \\Chatom\\Models\\Messages\\Message',
    ),
    'Chatom\\Contracts\\Operations\\OperationReceiptStore' =>
    array (
      0 => 'execute(\\Chatom\\Panels\\Panel $panel, \\Chatom\\Operations\\ReceiptIntent $intent, \\Closure $work, ?string $isolation = null): \\Chatom\\Operations\\ReceiptResult',
    ),
    'Chatom\\Contracts\\Pins\\PinRepository' =>
    array (
      0 => 'lockPinTransition(string $channelId, string $messageId, int|string $pinnedBy, ?string $panel = null): \\Chatom\\Operations\\PinTransitionContext',
      1 => 'paginateForChannel(string $channelId, ?string $cursor = null, int $limit = 50, ?string $panel = null): \\Illuminate\\Contracts\\Pagination\\CursorPaginator',
      2 => 'pin(string $channelId, string $messageId, int|string $pinnedBy, ?string $panel = null): \\Chatom\\Models\\Pins\\Pin',
      3 => 'transitionPin(\\Chatom\\Operations\\PinTransitionContext $context): \\Chatom\\Operations\\PinTransitionResult',
      4 => 'transitionUnpin(\\Chatom\\Operations\\PinTransitionContext $context): \\Chatom\\Operations\\PinTransitionResult',
      5 => 'unpin(string $channelId, string $messageId, ?string $panel = null): bool',
    ),
    'Chatom\\Contracts\\Presence\\PresenceStore' =>
    array (
      0 => 'exists(string $key): bool',
      1 => 'forget(string $key): void',
      2 => 'keys(string $pattern): array',
      3 => 'lastTouchedAt(string $key): ?\\Carbon\\CarbonInterface',
      4 => 'touch(string $key, int $ttlSeconds): void',
    ),
    'Chatom\\Contracts\\Reactions\\ReactionRepository' =>
    array (
      0 => 'add(string $messageId, int|string $userId, string $emoji, ?string $panel = null): \\Chatom\\Models\\Reactions\\Reaction',
      1 => 'forMessage(string $messageId, ?string $panel = null): \\Illuminate\\Support\\Collection',
      2 => 'lockReactionTransition(string $channelId, string $messageId, int|string $userId, string $emoji, ?string $panel = null): \\Chatom\\Operations\\ReactionTransitionContext',
      3 => 'ownReactionsForViewer(array $messageIds, int|string $userId, ?string $panel = null): array',
      4 => 'projectReactionSummary(\\Chatom\\Operations\\ReactionTransitionContext $context): void',
      5 => 'remove(string $messageId, int|string $userId, string $emoji, ?string $panel = null): bool',
      6 => 'summaryFor(string $messageId, ?string $panel = null): array',
      7 => 'transitionReactionAdd(\\Chatom\\Operations\\ReactionTransitionContext $context): \\Chatom\\Operations\\ReactionTransitionResult',
      8 => 'transitionReactionRemove(\\Chatom\\Operations\\ReactionTransitionContext $context): \\Chatom\\Operations\\ReactionTransitionResult',
    ),
    'Chatom\\Contracts\\Recovery\\RecoveryReader' =>
    array (
      0 => 'read(string $panelId, string $channelId, string $actorId, int $messageLimit): array',
    ),
    'Chatom\\Contracts\\Repair\\ProjectionRebuilder' =>
    array (
      0 => 'applyOne(\\Chatom\\Panels\\Panel $panel, string $id): void',
      1 => 'catchUp(): bool',
      2 => 'inspect(\\Chatom\\Panels\\Panel $panel, \\Chatom\\Data\\Repair\\RepairScope $scope): \\Chatom\\Data\\Repair\\RepairManifest',
      3 => 'projection(): \\Chatom\\Enums\\Telemetry\\ProjectionCode',
      4 => 'rebuildable(): bool',
    ),
    'Chatom\\Contracts\\Telemetry\\SignalRecorder' =>
    array (
      0 => 'count(\\Chatom\\Enums\\Telemetry\\SignalName $signal, int $value, array $labels = []): void',
      1 => 'gauge(\\Chatom\\Enums\\Telemetry\\SignalName $signal, float $value, array $labels = []): void',
      2 => 'trace(string $name, array $fields = []): void',
    ),
    'Chatom\\Contracts\\UserResolver' =>
    array (
      0 => 'resolveById(int|string $id): ?\\Chatom\\Contracts\\Chatable',
      1 => 'resolveFromRequest(\\Illuminate\\Http\\Request $request): ?\\Chatom\\Contracts\\Chatable',
    ),
    'Chatom\\Contracts\\Webhooks\\DnsResolver' =>
    array (
      0 => 'resolve(string $host): array',
    ),
    'Chatom\\Contracts\\Webhooks\\OutboundEventSink' =>
    array (
      0 => 'dispatch(\\Chatom\\Enums\\Webhooks\\WebhookEvent $event, array $payload, ?string $panel = null): void',
    ),
  ),
  'facade' =>
  array (
    0 => 'static ChannelService channels()',
    1 => 'static MessageService messages()',
    2 => 'static Panel panel(string $name = \'default\')',
    3 => 'static PanelRegistry panels()',
    4 => 'static PinService pins()',
    5 => 'static PresenceService presence()',
    6 => 'static ReactionService reactions()',
    7 => 'static ReadReceiptService readReceipts()',
    8 => 'static TypingService typing()',
    9 => 'static void registerPanel(ChatPanelProvider|Panel $panel)',
  ),
  'exceptions' =>
  array (
    'Chatom\\Exceptions\\ActionNotAllowedException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Attachments\\AttachmentTooLargeException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Attachments\\AttachmentsDisabledException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Capabilities\\CapabilityAbsentException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\ChannelTypes\\InvalidChannelTypeException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Channels\\ChannelNotFoundException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Channels\\ChannelTransitionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Channels\\DirectChannelsUnsupportedException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\ChatomException' => 'RuntimeException',
    'Chatom\\Exceptions\\Configuration\\FrozenDefinitionException' => 'Chatom\\Exceptions\\Configuration\\InvalidConfigurationException',
    'Chatom\\Exceptions\\Configuration\\InvalidConfigurationException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Configuration\\SharedStorageException' => 'Chatom\\Exceptions\\Configuration\\InvalidConfigurationException',
    'Chatom\\Exceptions\\Configuration\\StaleScopeException' => 'Chatom\\Exceptions\\Configuration\\InvalidConfigurationException',
    'Chatom\\Exceptions\\Configuration\\UnknownPanelConnectionException' => 'Chatom\\Exceptions\\Configuration\\InvalidConfigurationException',
    'Chatom\\Exceptions\\Drivers\\StorageDriverUnavailableException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Extensions\\DuplicateExtensionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Extensions\\ExtensionInstanceNotFoundException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Extensions\\ExtensionNotInteractiveException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Extensions\\InvalidExtensionDefinitionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Extensions\\UnknownExtensionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Members\\MembershipTransitionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Messages\\MessageNotFoundException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Messages\\MessageRejectedException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Messages\\MessageTransitionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\NotAMemberException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Operations\\ReceiptConflictException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Operations\\ReceiptContentionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Operations\\ReceiptIntentException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Operations\\ReceiptIsolationException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Operations\\UnknownFingerprintVersionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Panels\\UnknownPanelException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Pins\\PinTransitionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Pipeline\\InvalidPipelineException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\RateLimitExceededException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Reactions\\ReactionNotAllowedException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Reactions\\ReactionTransitionException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\RepairRefusedException' => 'Chatom\\Exceptions\\ChatomException',
    'Chatom\\Exceptions\\Storage\\MixedConnectionException' => 'Chatom\\Exceptions\\ChatomException',
  ),
  'enums' =>
  array (
    'Chatom\\Enums\\Attachments\\AttachmentType' =>
    array (
      0 => 'image',
      1 => 'document',
      2 => 'voice',
      3 => 'video',
    ),
    'Chatom\\Enums\\Attachments\\MediaState' =>
    array (
      0 => 'staging',
      1 => 'validated',
      2 => 'finalized',
      3 => 'failed',
      4 => 'deleted',
    ),
    'Chatom\\Enums\\Audit\\AuditAction' =>
    array (
      0 => 'AUD-ROLE',
      1 => 'AUD-REMOVE',
      2 => 'AUD-MODERATE',
      3 => 'AUD-ENDPOINT',
      4 => 'AUD-REPAIR',
      5 => 'AUD-REDRIVE',
    ),
    'Chatom\\Enums\\ChannelTypes\\ChannelAction' =>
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
    'Chatom\\Enums\\Channels\\ChannelTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'stale_revision',
      3 => 'invalid_intent',
    ),
    'Chatom\\Enums\\Errors\\ErrorCode' =>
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
      37 => 'unknown_panel',
      38 => 'unknown_panel_connection',
      39 => 'validation_failed',
    ),
    'Chatom\\Enums\\Members\\MemberRole' =>
    array (
      0 => 'owner',
      1 => 'moderator',
      2 => 'member',
      3 => 'guest',
    ),
    'Chatom\\Enums\\Members\\MembershipTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'invalid_intent',
      3 => 'unauthorized',
      4 => 'frozen',
      5 => 'stale_revision',
    ),
    'Chatom\\Enums\\Members\\ReadMarkTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'rejected',
    ),
    'Chatom\\Enums\\Messages\\DeleteScope' =>
    array (
      0 => 'self',
      1 => 'everyone',
    ),
    'Chatom\\Enums\\Messages\\MessageStatus' =>
    array (
      0 => 'sending',
      1 => 'sent',
      2 => 'delivered',
      3 => 'read',
      4 => 'pending',
      5 => 'hidden',
    ),
    'Chatom\\Enums\\Messages\\MessageTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'stale_revision',
      3 => 'invalid_intent',
    ),
    'Chatom\\Enums\\Messages\\MessageType' =>
    array (
      0 => 'regular',
      1 => 'system',
      2 => 'ephemeral',
      3 => 'error',
      4 => 'deleted',
    ),
    'Chatom\\Enums\\Messages\\PositionSource' =>
    array (
      0 => 'commit',
      1 => 'backfill',
    ),
    'Chatom\\Enums\\Operations\\ReceiptCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'replayed',
      3 => 'fingerprint_mismatch',
      4 => 'fingerprint_version',
      5 => 'rolled_back',
      6 => 'in_flight',
    ),
    'Chatom\\Enums\\Pins\\PinTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'invalid_intent',
      3 => 'unauthorized',
    ),
    'Chatom\\Enums\\Reactions\\ReactionTransitionCode' =>
    array (
      0 => 'created',
      1 => 'unchanged',
      2 => 'invalid_intent',
      3 => 'unauthorized',
    ),
    'Chatom\\Enums\\Repair\\RepairOutcome' =>
    array (
      0 => 'dry-run',
      1 => 'applied',
      2 => 'refused',
      3 => 'suppressed',
      4 => 'delivered',
    ),
    'Chatom\\Enums\\Telemetry\\MetricOperation' =>
    array (
      0 => 'message.send',
      1 => 'extension.act',
      2 => 'other',
    ),
    'Chatom\\Enums\\Telemetry\\MetricOutcome' =>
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
    'Chatom\\Enums\\Telemetry\\ProjectionCode' =>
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
    'Chatom\\Enums\\Telemetry\\SignalName' =>
    array (
      0 => 'SIG-SEND-OUTCOME',
      1 => 'SIG-OUTBOX-AGE',
      2 => 'SIG-DELIVERY-ATTEMPT',
      3 => 'SIG-DLQ',
      4 => 'SIG-PROJ-DRIFT',
      5 => 'SIG-RECOVERY-FAIL',
      6 => 'SIG-CORR',
    ),
    'Chatom\\Enums\\Webhooks\\DeliveryScope' =>
    array (
      0 => 'storage',
      1 => 'panel',
      2 => 'trusted_global',
    ),
    'Chatom\\Enums\\Webhooks\\SuppressionReason' =>
    array (
      0 => 'endpoint_disabled',
      1 => 'endpoint_revoked',
      2 => 'destination_revised',
      3 => 'event_unsubscribed',
      4 => 'scope_denied',
      5 => 'scheme_denied',
      6 => 'userinfo_denied',
      7 => 'url_ambiguous',
      8 => 'port_denied',
      9 => 'dns_failed',
      10 => 'address_denied',
      11 => 'rebinding_denied',
      12 => 'redirect_denied',
      13 => 'redirect_limit',
      14 => 'payload_too_large',
    ),
    'Chatom\\Enums\\Webhooks\\WebhookEvent' =>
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
    'Chatom\\Forum\\Enums\\Ranking\\ForumFeedSort' =>
    array (
      0 => 'hot',
      1 => 'top',
      2 => 'latest',
      3 => 'new',
    ),
    'Chatom\\Forum\\Enums\\Search\\ForumSearchSort' =>
    array (
      0 => 'recent',
      1 => 'relevance',
    ),
    'Chatom\\Forum\\Enums\\Subscriptions\\ForumSubscriptionLevel' =>
    array (
      0 => 'muted',
      1 => 'normal',
      2 => 'tracking',
      3 => 'watching',
    ),
    'Chatom\\Forum\\Enums\\Subscriptions\\ForumSubscriptionTarget' =>
    array (
      0 => 'topic',
      1 => 'category',
      2 => 'tag',
    ),
    'Chatom\\Forum\\Enums\\Taxonomy\\ForumTagType' =>
    array (
      0 => 'facet',
      1 => 'topic_type',
      2 => 'pseudo_category',
      3 => 'workflow',
      4 => 'audience',
    ),
  ),
  'packages' =>
  array (
    0 =>
    array (
      'name' => 'axioma-studio/chatom',
      'provider' => 'Chatom\\ChatomServiceProvider',
    ),
    1 =>
    array (
      'name' => 'axioma-studio/chatom-attachments',
      'provider' => 'Chatom\\Attachments\\AttachmentsServiceProvider',
    ),
    2 =>
    array (
      'name' => 'axioma-studio/chatom-delivery',
      'provider' => 'Chatom\\Delivery\\DeliveryServiceProvider',
    ),
    3 =>
    array (
      'name' => 'axioma-studio/chatom-full',
      'provider' => '',
    ),
    4 =>
    array (
      'name' => 'axioma-studio/chatom-presence',
      'provider' => 'Chatom\\Presence\\Package\\PresenceServiceProvider',
    ),
    5 =>
    array (
      'name' => 'axioma-studio/chatom-push',
      'provider' => 'Chatom\\Push\\PushServiceProvider',
    ),
    6 =>
    array (
      'name' => 'axioma-studio/chatom-search',
      'provider' => 'Chatom\\Search\\SearchServiceProvider',
    ),
    7 =>
    array (
      'name' => 'chatom/forum',
      'provider' => 'Chatom\\Forum\\ForumServiceProvider',
    ),
    8 =>
    array (
      'name' => 'chatom/poll',
      'provider' => 'Chatom\\Poll\\PollServiceProvider',
    ),
    9 =>
    array (
      'name' => 'chatom/voice',
      'provider' => 'Chatom\\Voice\\VoiceServiceProvider',
    ),
  ),
  'config' =>
  array (
    'chatom.attachments.allowed_types' =>
    array (
    ),
    'chatom.attachments.disk' => NULL,
    'chatom.attachments.max_size.default' => 26214400,
    'chatom.channel_types.forum_topic.attachments' => true,
    'chatom.channel_types.forum_topic.extra_pipes' =>
    array (
      0 => 'Chatom\\Forum\\Pipeline\\Pipes\\ContentLimitsPipe',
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
    'chatom.default_panel' => 'Chatom\\Panels\\DefaultChatPanel',
    'chatom.drivers.broadcast' => 'null',
    'chatom.drivers.presence' => 'cache',
    'chatom.drivers.push' => 'null',
    'chatom.drivers.search' => 'database',
    'chatom.drivers.storage' => 'flysystem',
    'chatom.extensions.chatom.poll.handler' => 'Chatom\\Poll\\Handlers\\PollHandler',
    'chatom.extensions.chatom.poll.interactive' => true,
    'chatom.extensions.chatom.poll.model' => 'Chatom\\Poll\\Models\\PollExtension',
    'chatom.extensions.chatom.poll.node_kind' => 'block',
    'chatom.extensions.chatom.poll.payload' => 'Chatom\\Poll\\Data\\PollData',
    'chatom.extensions.chatom.poll.reference_policy' => 'snapshot',
    'chatom.extensions.chatom.poll.storage' => 'child_table',
    'chatom.extensions.chatom.poll.version' => 1,
    'chatom.extensions.chatom.voice.interactive' => false,
    'chatom.extensions.chatom.voice.node_kind' => 'block',
    'chatom.extensions.chatom.voice.payload' => 'Chatom\\Voice\\Data\\VoiceData',
    'chatom.extensions.chatom.voice.reference_policy' => 'snapshot',
    'chatom.extensions.chatom.voice.storage' => 'attachment',
    'chatom.extensions.chatom.voice.version' => 1,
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
    'chatom.models.attachment' => 'Chatom\\Models\\Attachments\\Attachment',
    'chatom.models.channel' => 'Chatom\\Models\\Channels\\Channel',
    'chatom.models.member' => 'Chatom\\Models\\Members\\ChannelMember',
    'chatom.models.mention' => 'Chatom\\Models\\Mentions\\Mention',
    'chatom.models.message' => 'Chatom\\Models\\Messages\\Message',
    'chatom.models.outbox' => 'Chatom\\Models\\Webhooks\\OutboxMessage',
    'chatom.models.pin' => 'Chatom\\Models\\Pins\\Pin',
    'chatom.models.reaction' => 'Chatom\\Models\\Reactions\\Reaction',
    'chatom.models.receipt' => 'Chatom\\Models\\Operations\\OperationReceipt',
    'chatom.models.webhook_delivery' => 'Chatom\\Models\\Webhooks\\WebhookDelivery',
    'chatom.models.webhook_endpoint' => 'Chatom\\Models\\Webhooks\\WebhookEndpoint',
    'chatom.operations.audit_recorder' => 'Chatom\\Audit\\DatabaseAuditRecorder',
    'chatom.operations.signal_recorder' => 'Chatom\\Telemetry\\NullSignalRecorder',
    'chatom.pagination.default_limit' => 50,
    'chatom.pagination.max_limit' => 100,
    'chatom.panels' =>
    array (
      0 => 'Chatom\\Forum\\Panels\\ForumPanelProvider',
    ),
    'chatom.pipeline.send_message' =>
    array (
      0 => 'Chatom\\Pipeline\\Pipes\\ValidateContent',
      1 => 'Chatom\\Pipeline\\Pipes\\NormalizeContent',
      2 => 'Chatom\\Pipeline\\Pipes\\ParseMentions',
      3 => 'Chatom\\Pipeline\\Pipes\\AuthorizeSender',
      4 => 'Chatom\\Pipeline\\Pipes\\ValidateAttachments',
      5 => 'Chatom\\Pipeline\\Pipes\\ApplyContentFilters',
      6 => 'Chatom\\Pipeline\\Pipes\\EnforceRateLimit',
      7 => 'Chatom\\Pipeline\\Pipes\\PersistMessage',
      8 => 'Chatom\\Pipeline\\Pipes\\PersistMentions',
      9 => 'Chatom\\Pipeline\\Pipes\\PersistAttachments',
      10 => 'Chatom\\Pipeline\\Pipes\\AttachExtensions',
      11 => 'Chatom\\Pipeline\\Pipes\\BroadcastMessage',
      12 => 'Chatom\\Pipeline\\Pipes\\TriggerWebhooks',
      13 => 'Chatom\\Pipeline\\Pipes\\NotifyOfflineMembers',
    ),
    'chatom.presence.heartbeat_ttl' => 30,
    'chatom.presence.typing_ttl' => 5,
    'chatom.route.middleware' =>
    array (
      0 => 'api',
    ),
    'chatom.route.prefix' => 'api/v1/chatom',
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
    'chatom.webhooks.backoff' =>
    array (
      0 => 10,
      1 => 30,
      2 => 60,
      3 => 300,
    ),
    'chatom.webhooks.disable_after_failures' => 10,
    'chatom.webhooks.lease_seconds' => 40,
    'chatom.webhooks.max_attempts' => 5,
    'chatom.webhooks.max_body_bytes' => 262144,
    'chatom.webhooks.max_redirects' => 3,
    'chatom.webhooks.replay_window_seconds' => 300,
    'chatom.webhooks.retention_days' => 30,
    'chatom.webhooks.rotation_window_seconds' => 86400,
    'chatom.webhooks.timeout' => 10,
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
      'signature' => 'chatom:backfill-message-positions [<panel>]',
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
      'name' => 'chatom:make-panel',
      'signature' => 'chatom:make-panel [options] [--] <name>',
    ),
    7 =>
    array (
      'name' => 'chatom:panel:migrations',
      'signature' => 'chatom:panel:migrations [options] [--] <name>',
    ),
    8 =>
    array (
      'name' => 'chatom:prune',
      'signature' => 'chatom:prune [options]',
    ),
    9 =>
    array (
      'name' => 'chatom:redrive',
      'signature' => 'chatom:redrive [options]',
    ),
    10 =>
    array (
      'name' => 'chatom:relay',
      'signature' => 'chatom:relay [options]',
    ),
    11 =>
    array (
      'name' => 'chatom:repair',
      'signature' => 'chatom:repair [options] [--] <projection>',
    ),
    12 =>
    array (
      'name' => 'chatom:restore-rehearse',
      'signature' => 'chatom:restore-rehearse [options]',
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
    0 => 'chatom.user => Chatom\\Http\\Middleware\\ResolveChatomUser',
  ),
);
