<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Listeners;

use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Messages\Events\MessageSent;

/**
 * Marks a forum topic dirty when a new post lands in it (plan §ranking: "a new post is
 * added to the topic (a reply)"). Listens to core's MessageSent — fired after a message
 * is persisted — and flips forum_topics.needs_rerank for the post's channel, so the
 * out-of-band reranker recomputes hot/top.
 *
 * Scoped to the FORUM panel: MessageSent fires for every panel, so the listener ignores
 * any message whose command panel is not config('chatom-forum.panel'). It does NOT recompute
 * hot_score inline — it only flips the flag (markDirtyByChannel writes no score column),
 * keeping the post request path off the ranking compute. A message on a non-forum
 * channel of the forum panel (should not happen) is a harmless zero-row no-op.
 *
 * Correctness does not DEPEND on this listener: the reranker command also selects
 * activity-changed topics (score_updated_at older than the channel's last_message_at),
 * so a missed event is still swept up. The listener is the fast path, not the guarantee.
 */
final readonly class MarkTopicNeedsRerank
{
    public function __construct(
        private ForumRankingStoreRepository $ranking,
    ) {}

    public function handle(MessageSent $event): void
    {
        if ($event->data->panel !== $this->forumPanel()) {
            return;
        }

        $this->ranking->markDirtyByChannel((string) $event->message->getAttribute('channel_id'));
    }

    /**
     * The forum panel name — the SINGLE source read by the provider, models and
     * migrations. A message on any other panel is not a forum post and is ignored.
     */
    private function forumPanel(): string
    {
        return (string) config('chatom-forum.panel', 'forum');
    }
}
