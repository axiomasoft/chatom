<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Contracts\VisibilityPolicy;
use AgenTools\Chatom\Stages\ValidateTranscript;
use AgenTools\Ports\HistorySource;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Data\PaginationLimits;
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
 * {@see ValidateTranscript} and {@see ViewerMessageReader},
 * composed with host-supplied {@see VisibilityPolicy} and {@see TenantMapping} ports.
 *
 * External host policy calls can race moderation; native channel access, viewer visibility,
 * status, and exact revision are always revalidated after external policy evaluation.
 */
final readonly class ChatomHistorySource implements HistorySource
{
    private const int DEFAULT_PAGE_LIMIT = 50;

    private const int MAX_PAGE_LIMIT = 100;

    private ?string $canonicalTenant;

    private int $effectivePageLimit;

    public function __construct(
        private SpaceId $space,
        private ActorRef $viewer,
        private ViewerMessageReader $reader,
        private MessageSnapshotReader $snapshots,
        private ChannelAccess $channelAccess,
        private ?VisibilityPolicy $visibilityPolicy = null,
        private ?TenantMapping $tenantMapping = null,
        ?string $tenant = null,
        ?PaginationLimits $paginationLimits = null,
        int $pageLimit = self::DEFAULT_PAGE_LIMIT,
    ) {
        if ($pageLimit < 1) {
            throw new InvalidArgumentException('pageLimit must be >= 1.');
        }

        $this->canonicalTenant = $tenant === null
            ? null
            : ($tenantMapping instanceof TenantMapping ? $tenantMapping->parseCanonical($tenant) : $tenant);

        $configuredLimit = $paginationLimits instanceof PaginationLimits
            ? min($pageLimit, $paginationLimits->maxLimit)
            : $pageLimit;
        $this->effectivePageLimit = max(1, min(self::MAX_PAGE_LIMIT, $configuredLimit));
    }

    public function canonicalTenant(): ?string
    {
        return $this->canonicalTenant;
    }

    public function pageLimit(): int
    {
        return $this->effectivePageLimit;
    }

    /** @return array{history_cursor: int, source_revision: string} */
    public function snapshot(string $conversationKey): array
    {
        $channel = $this->channelFromConversationKey($conversationKey);
        $visible = $this->loadVisibleMessages($channel, null, null);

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
        $visible = $this->loadVisibleMessages($channel, $historyCursor, null);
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
        $visible = $this->loadVisibleMessages($channel, $throughCursor, $limit);

        if ($limit !== null && count($visible) > $limit) {
            $visible = array_slice($visible, -$limit);
        }

        return array_map($this->projectMessage(...), $visible);
    }

    /**
     * Re-verify trigger message visibility right before publishing a response.
     *
     * Evaluates host VisibilityPolicy before final native channel access,
     * ViewerMessageReader::visibilityOf, MessageSnapshot status/type, and exact revision
     * verification so concurrent moderation during policy IO can never leak visibility.
     */
    public function isTriggerStillVisible(string $channelId, string $messageUuid): bool
    {
        if (trim($channelId) === '' || trim($messageUuid) === '') {
            return false;
        }

        $channel = ChannelId::from($channelId);
        $messageId = MessageId::from($messageUuid);

        if (! $this->hasChannelAccess($channel)) {
            return false;
        }

        $preSnapshot = $this->snapshots->find($this->space, $messageId);
        if (! $this->isVisibleSnapshot($preSnapshot, $channel)) {
            return false;
        }

        if (! $this->isNativelyVisible($channel, $messageId)) {
            return false;
        }

        if ($this->visibilityPolicy instanceof VisibilityPolicy) {
            if (! $this->visibilityPolicy->isMessageVisible($this->space, $channel, $this->viewer, $messageId)) {
                return false;
            }

            // Host policy IO may race moderation or revocation. Revalidate all native invariants afterward.
            if (! $this->hasChannelAccess($channel)) {
                return false;
            }

            if (! $this->isNativelyVisible($channel, $messageId)) {
                return false;
            }

            $postSnapshot = $this->snapshots->find($this->space, $messageId);
            if (! $this->isVisibleSnapshot($postSnapshot, $channel)
                || $postSnapshot->revision !== $preSnapshot->revision) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<MessageView>
     */
    private function loadVisibleMessages(ChannelId $channel, ?int $throughCursor, ?int $recentLimit): array
    {
        if (! $this->hasChannelAccess($channel)) {
            return [];
        }

        /** @var array<string, MessageView> $collected */
        $collected = [];
        $pageCursor = null;
        $seenCursors = [];
        $pagesScanned = 0;

        do {
            $page = $this->reader->history(new ViewerMessageHistory(
                space: $this->space,
                channel: $channel,
                viewer: $this->viewer,
                order: MessageHistoryOrder::PositionDescending,
                cursor: $pageCursor,
                limit: $this->effectivePageLimit,
            ));
            $pagesScanned++;

            if ($page->items !== []) {
                $policyCandidates = [];
                foreach ($page->items as $view) {
                    if ($view->channel->value !== $channel->value
                        || $view->type !== MessageType::Regular
                        || $view->status->isHiddenFromStream()) {
                        continue;
                    }

                    if ($throughCursor !== null && $view->position > $throughCursor) {
                        continue;
                    }

                    if ($this->visibilityPolicy instanceof VisibilityPolicy
                        && ! $this->visibilityPolicy->isMessageVisible($this->space, $channel, $this->viewer, $view->id)) {
                        continue;
                    }

                    $policyCandidates[] = $view;
                }

                if ($policyCandidates !== []) {
                    if ($recentLimit !== null && $this->visibilityPolicy instanceof VisibilityPolicy) {
                        foreach ($this->revalidateNativeBatch($channel, $policyCandidates) as $validView) {
                            $collected[$validView->id->value] = $validView;
                        }
                    } else {
                        foreach ($policyCandidates as $candidate) {
                            $collected[$candidate->id->value] = $candidate;
                        }
                    }
                }
            }

            if ($recentLimit !== null && count($collected) >= $recentLimit) {
                break;
            }

            $next = $page->nextCursor;
            if ($next === null || isset($seenCursors[$next])) {
                break;
            }
            $seenCursors[$next] = true;
            $pageCursor = $next;
        } while (true);

        if ($collected === []) {
            return [];
        }

        // Final native grant and exact-revision snapshot verification across all collected pages.
        $needsFinalRevalidation = $this->visibilityPolicy instanceof VisibilityPolicy
            ? ($recentLimit === null || $pagesScanned > 1)
            : $pagesScanned > 1;

        $messages = $needsFinalRevalidation
            ? $this->revalidateNativeBatch($channel, array_values($collected))
            : array_values($collected);

        usort(
            $messages,
            static fn (MessageView $left, MessageView $right): int => $left->position <=> $right->position
                ?: strcmp($left->id->value, $right->id->value),
        );

        return $messages;
    }

    /**
     * Revalidate channel access, viewer visibility, and exact snapshot revision after external policy IO.
     *
     * @param  list<MessageView>  $candidates
     * @return list<MessageView>
     */
    private function revalidateNativeBatch(ChannelId $channel, array $candidates): array
    {
        if ($candidates === [] || ! $this->hasChannelAccess($channel)) {
            return [];
        }

        $validated = [];

        foreach (array_chunk($candidates, 200) as $chunk) {
            $references = [];
            $ids = [];
            foreach ($chunk as $view) {
                $references[] = new MessageReferenceId($channel, $view->id);
                $ids[] = $view->id;
            }

            $visibility = $this->reader->visibilityOf($this->space, $this->viewer, $references);
            $snapshotById = [];
            foreach ($this->snapshots->findMany($this->space, $ids) as $snapshot) {
                $snapshotById[$snapshot->id->value] = $snapshot;
            }

            foreach ($chunk as $view) {
                if (($visibility[$view->id->value] ?? null) !== MessageReadVisibility::Visible) {
                    continue;
                }

                $snapshot = $snapshotById[$view->id->value] ?? null;
                if (! $this->isVisibleSnapshot($snapshot, $channel)
                    || $snapshot->revision !== $view->revision) {
                    continue;
                }

                $validated[] = $view;
            }
        }

        return $validated;
    }

    /** @phpstan-impure */
    private function hasChannelAccess(ChannelId $channel): bool
    {
        return $this->channelAccess->view($this->space, $channel, $this->viewer);
    }

    /** @phpstan-impure */
    private function isNativelyVisible(ChannelId $channel, MessageId $messageId): bool
    {
        $visibility = $this->reader->visibilityOf(
            $this->space,
            $this->viewer,
            [new MessageReferenceId($channel, $messageId)],
        );

        return ($visibility[$messageId->value] ?? null) === MessageReadVisibility::Visible;
    }

    /**
     * @phpstan-assert-if-true MessageSnapshot $snapshot
     */
    private function isVisibleSnapshot(?MessageSnapshot $snapshot, ChannelId $channel): bool
    {
        return $snapshot instanceof MessageSnapshot
            && $snapshot->channel->value === $channel->value
            && $snapshot->type === MessageType::Regular
            && ! $snapshot->status->isHiddenFromStream();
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
