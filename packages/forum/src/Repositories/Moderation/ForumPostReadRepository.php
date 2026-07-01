<?php

declare(strict_types=1);

namespace Chatom\Forum\Repositories\Moderation;

use Chatom\Enums\Messages\MessageStatus;
use Chatom\Models\Messages\Message;
use Chatom\Panels\PanelRegistry;
use Illuminate\Pagination\CursorPaginator;

/**
 * The visibility-aware post-history read for a topic. It exists ONLY to add the
 * moderation VISIBILITY filter (exclude Hidden posts for a non-moderator viewer, keep
 * them for a moderator) that core's MessageService::history — a generic, moderation-
 * agnostic read — deliberately does not carry.
 *
 * Cursor-stability is the whole point: this mirrors core's EloquentMessageRepository
 * cursor query EXACTLY (channel_id filter, latest('created_at') then key DESC,
 * cursorPaginate) and adds ONLY a `where status` predicate. The cursor KEY is
 * unchanged (created_at + id), so hiding/showing posts filters ROWS without shifting
 * the paging key — a hidden post simply drops out of a page, it never desyncs the
 * cursor.
 *
 * Opens no transactions and performs no mutations. It resolves the panel-bound message
 * model through the registry (never a hardcoded ::class), so it honours the per-panel
 * table/model map exactly as the core repository does.
 */
final readonly class ForumPostReadRepository
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    /**
     * The cursor-paginated post history of a topic channel, newest first, with the
     * Hidden posts EXCLUDED unless $includeHidden (a moderator sees them). A moderator's
     * page is a superset of a member's page over the SAME cursor key, so paging stays
     * consistent for each viewer.
     *
     * @return CursorPaginator<int, Message>
     */
    public function history(
        string $channelId,
        bool $includeHidden,
        ?string $cursor = null,
        int $limit = 50,
        ?string $panel = null,
    ): CursorPaginator {
        $model = $this->messageModel($panel);

        return $model->newQuery()
            ->where('channel_id', $channelId)
            ->when(
                ! $includeHidden,
                fn ($query) => $query->where('status', '!=', MessageStatus::Hidden->value),
            )
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor,
            );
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
