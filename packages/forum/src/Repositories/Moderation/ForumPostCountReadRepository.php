<?php

declare(strict_types=1);

namespace Chatom\Forum\Repositories\Moderation;

use Chatom\Enums\Messages\MessageStatus;
use Chatom\Models\Messages\Message;
use Chatom\Panels\PanelRegistry;

/**
 * Counts a member's published posts on the forum panel — the read behind
 * ApprovalPolicyPipe's "first N posts require approval" decision. Opens no
 * transactions and performs no mutations.
 *
 * "Published" here means posts that are actually in the stream: statuses that are NOT
 * hidden-from-stream (i.e. not Pending / Hidden). A member's still-pending or hidden
 * posts do NOT count toward clearing the approval quota — the quota is about posts that
 * have proven themselves visible, so a member cannot escape approval by piling up
 * pending posts.
 *
 * It resolves the panel-bound message model through the registry (never a hardcoded
 * ::class), so the count lands in the isolated forum_* schema.
 */
final readonly class ForumPostCountReadRepository
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    /**
     * The number of the member's PUBLISHED posts on the panel (statuses in the visible
     * stream), optionally EXCLUDING one message id — the just-persisted post itself,
     * so the count reflects the member's history BEFORE this send.
     */
    public function publishedCountForMember(
        string $memberId,
        ?string $excludeMessageId = null,
        ?string $panel = null,
    ): int {
        $model = $this->messageModel($panel);

        return $model->newQuery()
            ->where('sender_id', $memberId)
            ->whereNotIn('status', $this->hiddenStatuses())
            ->when(
                $excludeMessageId !== null,
                fn ($query) => $query->where($model->getKeyName(), '!=', $excludeMessageId),
            )
            ->count();
    }

    /**
     * The message statuses that are withheld from the visible stream — the ones that do
     * NOT count as a published post.
     *
     * @return array<int, string>
     */
    private function hiddenStatuses(): array
    {
        return array_values(array_map(
            static fn (MessageStatus $status): string => $status->value,
            array_filter(
                MessageStatus::cases(),
                static fn (MessageStatus $status): bool => $status->isHiddenFromStream(),
            ),
        ));
    }

    /**
     * A fresh instance of the panel's bound message model — resolved through the panel
     * registry, not a hardcoded ::class, so the read lands in the right per-panel schema.
     */
    private function messageModel(?string $panel): Message
    {
        /** @var class-string<Message> $class */
        $class = $this->panels->get($panel ?? 'default')->model('message');

        return new $class;
    }
}
