<?php

declare(strict_types=1);

namespace Chatom\Forum\Repositories;

use Chatom\Forum\Models\ForumMessageVoteStat;
use Chatom\Models\Messages\Message;
use Chatom\Panels\PanelRegistry;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Read side of the forum post list for a single topic when it must be ranked by vote
 * quality (?sort=best). The DEFAULT flat order is NOT served here — it flows through
 * core's MessageService::history (the channel message history) so the forum never
 * duplicates the canonical flat read. This repository only adds the best-sort, which
 * the core history cannot express (it has no knowledge of the forum vote stats).
 *
 * best() left-joins the message page to chatom_forum_message_vote_stats and orders by
 * wilson DESC (the 80% lower bound, the comment-best key), so an unvoted post (no stat
 * row, wilson coalesced to 0) sinks below any post with positive evidence. Opens no
 * transactions and performs no mutations.
 */
final readonly class ForumPostReadRepository
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    /**
     * The cursor-paginated post list of a channel ordered best-first
     * (forum_message_vote_stats.wilson DESC), id DESC as a stable tie-break. An
     * unvoted post has no stat row, so wilson is coalesced to 0 and it ranks below any
     * post with a positive Wilson bound.
     *
     * @return CursorPaginator<int, Message>
     */
    public function best(string $channelId, ?string $cursor = null, ?int $limit = null, ?string $panel = null): CursorPaginator
    {
        $message = $this->message(panel: $panel);
        $messages = $message->getTable();
        $stats = ForumMessageVoteStat::TABLE;

        // The Eloquent builder keeps the rows hydrated as the panel's Message model
        // (so the resource transforms them exactly as the core history page does). The
        // join column references are qualified raw, and channel_id is unambiguous (it
        // exists only on the messages table) so it stays an unqualified model-column
        // where — keeping the static analyser's model-property check happy.
        return $message->newQuery()
            ->leftJoin($stats, "{$stats}.message_id", '=', "{$messages}.id")
            ->where('channel_id', $channelId)
            ->select("{$messages}.*")
            ->orderByRaw("COALESCE({$stats}.wilson, 0) DESC")
            ->orderByDesc("{$messages}.id")
            ->cursorPaginate(perPage: $limit ?? 20, cursor: $cursor);
    }

    /**
     * A fresh instance of the panel's bound message class, so the join lands on the
     * right per-panel table/model map (mirrors EloquentMessageRepository::query).
     */
    private function message(?string $panel): Message
    {
        /** @var class-string<Message> $class */
        $class = $this->panels->get($panel ?? 'default')->model('message');

        return new $class;
    }
}
