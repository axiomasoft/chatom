<?php

declare(strict_types=1);

namespace Chatom\Forum\Listeners\Search;

use Chatom\Events\Messages\MessageDeleted;
use Chatom\Events\Messages\MessageEdited;
use Chatom\Events\Messages\MessageSent;
use Chatom\Forum\Models\Topics\ForumTopic;
use Chatom\Forum\Repositories\Search\ForumSearchStoreRepository;
use Chatom\Forum\Repositories\Topics\ForumTopicReadRepository;
use Chatom\Models\Messages\Message;
use Illuminate\Support\Carbon;

/**
 * Feeds the forum search projection (chatom_forum_search_document) from the core message
 * lifecycle (plan §notif_search_seo: "materialized search_document fed async"). It
 * mirrors Listeners/Ranking/MarkTopicNeedsRerank: a listener on core message events,
 * scoped to the FORUM panel — a chat message on any other panel NEVER creates a forum
 * search doc.
 *
 * Three handlers, one per lifecycle edge:
 *   - onSent    (MessageSent)    upsert the doc from the new post (body + facets)
 *   - onEdited  (MessageEdited)  re-upsert so the doc's body trails the edit
 *   - onDeleted (MessageDeleted) drop the doc (removal follows the post)
 *
 * The facets category_id / is_accepted are DENORMALISED from the post's topic: a doc is
 * only written for a message whose channel IS a forum topic (findByChannelId hits), so a
 * forum-panel channel that somehow is not a topic is a harmless no-op. Backfill is not
 * required (greenfield). A later ACCEPT flips is_accepted on the accepted post but does
 * NOT re-drive this listener — re-projecting the accepted post's is_accepted on accept is
 * a deferred follow-up (noted below); this slice keeps the doc's is_accepted correct at
 * post creation/edit time, and the "solved" facet reads the denormalised column.
 */
final readonly class ProjectSearchDocument
{
    public function __construct(
        private ForumSearchStoreRepository $store,
        private ForumTopicReadRepository $topics,
    ) {}

    /**
     * A new forum post landed: upsert its search document. Scoped to the forum panel via
     * the originating command's panel — a non-forum message is ignored.
     */
    public function onSent(MessageSent $event): void
    {
        if ($event->data->panel !== $this->forumPanel()) {
            return;
        }

        $this->project($event->message);
    }

    /**
     * A post's body was edited: re-upsert so the document's body_text trails the edit.
     * The panel is not on the MessageEdited payload, so the scope is decided by whether
     * the message's channel is a forum topic (project() no-ops otherwise) — a chat edit
     * touches no forum doc because its channel is not a topic.
     */
    public function onEdited(MessageEdited $event): void
    {
        $this->project($event->message);
    }

    /**
     * A post was deleted: drop its search document. Idempotent and panel-agnostic —
     * deleting a doc that never existed (a non-forum message) is a no-op, so no panel
     * guard is needed.
     */
    public function onDeleted(MessageDeleted $event): void
    {
        $this->store->delete((string) $event->message->getKey());
    }

    /**
     * Upsert the denormalised document for a forum post, deriving category_id /
     * is_accepted from its topic. Only a message whose channel is a real forum topic
     * yields a doc; anything else is a no-op, so a stray forum-panel non-topic channel
     * never pollutes the index.
     */
    private function project(Message $message): void
    {
        $channelId = (string) $message->getAttribute('channel_id');

        $topic = $this->topics->findByChannelId($channelId);

        if ($topic === null) {
            return;
        }

        $this->store->upsert(
            messageId: (string) $message->getKey(),
            channelId: $channelId,
            categoryId: $topic->category_id !== null ? (string) $topic->category_id : null,
            authorId: (string) $message->getAttribute('sender_id'),
            bodyText: (string) ($message->getAttribute('body') ?? ''),
            isAccepted: $this->isAccepted(topic: $topic, message: $message),
            createdAt: $this->createdAt($message),
        );
    }

    /**
     * Whether this post is its topic's accepted answer — the denormalised "solved" facet,
     * read from the topic's single accepted-answer pointer.
     */
    private function isAccepted(ForumTopic $topic, Message $message): bool
    {
        return $topic->accepted_message_id !== null
            && (string) $topic->accepted_message_id === (string) $message->getKey();
    }

    /**
     * The post's creation time as a Carbon (the cursor-addressable recency key), or null
     * when a fresh model has not yet been stamped.
     */
    private function createdAt(Message $message): ?Carbon
    {
        $createdAt = $message->getAttribute('created_at');

        return $createdAt instanceof Carbon ? $createdAt : null;
    }

    /**
     * The forum panel name — the single source read by the provider, models and
     * migrations. A message on any other panel is not a forum post.
     */
    private function forumPanel(): string
    {
        return (string) config('forum.panel', 'forum');
    }
}
