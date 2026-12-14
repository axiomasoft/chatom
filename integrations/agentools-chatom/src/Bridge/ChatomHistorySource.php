<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Contracts\VisibilityPolicy;
use AgenTools\Ports\HistorySource;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageHistoryOrder;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;

/**
 * Authoritative Chatom implementation of {@see HistorySource}.
 *
 * Compiles model history strictly through the same viewer visibility projection as
 * {@see \AgenTools\Chatom\Stages\ValidateTranscript} and {@see ViewerMessageReader},
 * composed with host-supplied {@see VisibilityPolicy} and {@see TenantMapping} ports.
 */
final readonly class ChatomHistorySource implements HistorySource
{
    private ?string $canonicalTenant;

    public function __construct(
        private SpaceId $space,
        private ActorRef $viewer,
        private ViewerMessageReader $reader,
        private MessageSnapshotReader $snapshots,
        private ?VisibilityPolicy $visibilityPolicy = null,
        private ?TenantMapping $tenantMapping = null,
        private ?ChannelAccess $channelAccess = null,
        ?string $tenant = null,
    ) {
        $this->canonicalTenant = $tenant === null
            ? null
            : ($tenantMapping instanceof TenantMapping ? $tenantMapping->parseCanonical($tenant) : $tenant);
    }

    public function canonicalTenant(): ?string
    {
        return $this->canonicalTenant;
    }

    /** @return array{history_cursor: int, source_revision: string} */
    public function snapshot(string $conversationKey): array
    {
        $channel = $this->channelFromConversationKey($conversationKey);
        $visible = $this->loadVisibleMessages($channel, null);

        $cursor = 0;
        foreach ($visible as $message) {
            if ($message->position > $cursor) {
                $cursor = $message->position;
            }
        }

        return [
            'history_cursor' => $cursor,
            'source_revision' => $this->computeRevision($channel, $cursor, $visible),
        ];
    }

    /**
     * Read only visible messages through the inclusive cursor (`seq <= history_cursor`, invariant R5)
     * in ascending sequence order. Fails closed if the pinned revision cannot be served.
     *
     * @return array{history_cursor: int, source_revision: string, messages: list<array{seq: int, role: string, body_ref: string}>}
     */
    public function read(string $conversationKey, int $historyCursor, string $sourceRevision): array
    {
        if ($historyCursor < 0 || $sourceRevision === '') {
            throw new BridgeFailure('HISTORY_REVISION_MISMATCH');
        }

        $channel = $this->channelFromConversationKey($conversationKey);
        $visible = $this->loadVisibleMessages($channel, $historyCursor);
        $actualRevision = $this->computeRevision($channel, $historyCursor, $visible);

        if (! hash_equals($actualRevision, $sourceRevision)) {
            throw new BridgeFailure('HISTORY_REVISION_MISMATCH');
        }

        return [
            'history_cursor' => $historyCursor,
            'source_revision' => $actualRevision,
            'messages' => array_map($this->projectMessage(...), $visible),
        ];
    }

    /**
     * Read recent visible messages in ascending sequence order, optionally bounded by
     * inclusive cursor (`seq <= throughCursor`) and maximum count.
     *
     * @return list<array{seq: int, role: string, body_ref: string}>
     */
    public function recent(string $conversationKey, ?int $throughCursor = null, ?int $limit = null): array
    {
        if ($throughCursor !== null && $throughCursor < 0) {
            throw new InvalidArgumentException('throughCursor must be >= 0.');
        }

        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('limit must be >= 1.');
        }

        $channel = $this->channelFromConversationKey($conversationKey);
        $visible = $this->loadVisibleMessages($channel, $throughCursor);

        if ($limit !== null && count($visible) > $limit) {
            $visible = array_slice($visible, -$limit);
        }

        return array_map($this->projectMessage(...), $visible);
    }

    /**
     * Re-verify trigger message visibility right before publishing a response.
     *
     * Uses the exact same channel access, MessageSnapshot status/type checks,
     * ViewerMessageReader::visibilityOf projection, and host VisibilityPolicy.
     */
    public function isTriggerStillVisible(string $channelId, string $messageUuid): bool
    {
        if (trim($channelId) === '' || trim($messageUuid) === '') {
            return false;
        }

        $channel = ChannelId::from($channelId);
        $messageId = MessageId::from($messageUuid);

        if ($this->channelAccess instanceof ChannelAccess && ! $this->channelAccess->view($this->space, $channel, $this->viewer)) {
            return false;
        }

        $snapshot = $this->snapshots->find($this->space, $messageId);

        if (! $snapshot instanceof MessageSnapshot
            || $snapshot->channel->value !== $channel->value
            || $snapshot->type !== MessageType::Regular
            || $snapshot->status->isHiddenFromStream()) {
            return false;
        }

        $visibility = $this->reader->visibilityOf(
            $this->space,
            $this->viewer,
            [new MessageReferenceId($channel, $messageId)],
        );

        if (($visibility[$messageId->value] ?? null) !== MessageReadVisibility::Visible) {
            return false;
        }

        if ($this->visibilityPolicy instanceof VisibilityPolicy
            && ! $this->visibilityPolicy->isMessageVisible($this->space, $channel, $this->viewer, $messageId)) {
            return false;
        }

        return true;
    }

    /**
     * @return list<MessageView>
     */
    private function loadVisibleMessages(ChannelId $channel, ?int $throughCursor): array
    {
        if ($this->channelAccess instanceof ChannelAccess && ! $this->channelAccess->view($this->space, $channel, $this->viewer)) {
            return [];
        }

        $collected = [];
        $pageCursor = null;
        $seenCursors = [];

        do {
            $page = $this->reader->history(new ViewerMessageHistory(
                space: $this->space,
                channel: $channel,
                viewer: $this->viewer,
                order: MessageHistoryOrder::PositionDescending,
                cursor: $pageCursor,
                limit: 100,
            ));

            if ($page->items !== []) {
                $candidates = [];
                $references = [];
                foreach ($page->items as $view) {
                    if ($view->channel->value !== $channel->value
                        || $view->type !== MessageType::Regular
                        || $view->status->isHiddenFromStream()) {
                        continue;
                    }

                    if ($throughCursor !== null && $view->position > $throughCursor) {
                        continue;
                    }

                    $candidates[] = $view;
                    $references[] = new MessageReferenceId($channel, $view->id);
                }

                if ($candidates !== []) {
                    $visibility = $this->reader->visibilityOf($this->space, $this->viewer, $references);
                    $snapshotById = [];
                    foreach ($this->snapshots->findMany(
                        $this->space,
                        array_map(static fn (MessageView $candidate): MessageId => $candidate->id, $candidates),
                    ) as $snapshot) {
                        $snapshotById[$snapshot->id->value] = $snapshot;
                    }

                    foreach ($candidates as $view) {
                        if (($visibility[$view->id->value] ?? null) !== MessageReadVisibility::Visible) {
                            continue;
                        }

                        $snapshot = $snapshotById[$view->id->value] ?? null;
                        if (! $snapshot instanceof MessageSnapshot
                            || $snapshot->channel->value !== $channel->value
                            || $snapshot->type !== MessageType::Regular
                            || $snapshot->status->isHiddenFromStream()
                            || $snapshot->revision !== $view->revision) {
                            continue;
                        }

                        if ($this->visibilityPolicy instanceof VisibilityPolicy
                            && ! $this->visibilityPolicy->isMessageVisible($this->space, $channel, $this->viewer, $view->id)) {
                            continue;
                        }

                        $collected[$view->id->value] = $view;
                    }
                }
            }

            $next = $page->nextCursor;
            if ($next === null || isset($seenCursors[$next])) {
                break;
            }
            $seenCursors[$next] = true;
            $pageCursor = $next;
        } while (true);

        $messages = array_values($collected);
        usort(
            $messages,
            static fn (MessageView $left, MessageView $right): int => $left->position <=> $right->position
                ?: strcmp($left->id->value, $right->id->value),
        );

        return $messages;
    }

    /**
     * @param  list<MessageView>  $visible
     */
    private function computeRevision(ChannelId $channel, int $cursor, array $visible): string
    {
        $items = [];
        foreach ($visible as $view) {
            $projected = $this->projectMessage($view);
            $items[] = [
                'seq' => $projected['seq'],
                'id' => $view->id->value,
                'rev' => $view->revision,
                'role' => $projected['role'],
                'body_ref' => $projected['body_ref'],
            ];
        }

        return BridgeKeys::hash([
            'v' => 1,
            'tenant' => BridgeKeys::tenant($this->canonicalTenant),
            'space' => $this->space->value,
            'channel' => $channel->value,
            'viewer' => (string) $this->viewer,
            'cursor' => $cursor,
            'items' => $items,
        ]);
    }

    /**
     * @return array{seq: int, role: string, body_ref: string}
     */
    private function projectMessage(MessageView $view): array
    {
        $isAssistant = $view->sender->type === AssistantProvider::TYPE
            || $view->senderKind === ActorKind::Agent
            || AgentRouteGuard::isKnownBotActor($view->sender, $view->senderKind);

        return [
            'seq' => $view->position,
            'role' => $isAssistant ? 'assistant' : 'user',
            'body_ref' => $view->body !== '' ? $view->body : $view->id->value,
        ];
    }

    private function channelFromConversationKey(string $conversationKey): ChannelId
    {
        $raw = str_starts_with($conversationKey, 'chatom:')
            ? substr($conversationKey, strlen('chatom:'))
            : $conversationKey;

        if (trim($raw) === '') {
            throw new BridgeFailure('CONVERSATION_KEY_INVALID');
        }

        return ChannelId::from($raw);
    }
}
