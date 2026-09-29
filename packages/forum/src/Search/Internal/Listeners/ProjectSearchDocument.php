<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Listeners;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchStoreRepository;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Events\MessageDeleted;
use Chatom\Messages\Events\MessageEdited;
use Chatom\Messages\Events\MessageSent;

/**
 * Feeds the forum search projection (chatom_forum_search_document) from the core message
 * lifecycle (plan §notif_search_seo: "materialized search_document fed async"). It
 * mirrors Listeners/Ranking/MarkTopicNeedsRerank: a listener on core message events,
 * scoped to the FORUM space — a message on any other space NEVER creates a forum
 * search doc.
 *
 * Three handlers, one per lifecycle edge:
 *   - onSent    (MessageSent)    upsert the doc from the new post (body + facets)
 *   - onEdited  (MessageEdited)  re-upsert so the doc's body trails the edit
 *   - onDeleted (MessageDeleted) drop the doc (removal follows the post)
 *
 * The facet category_id is DENORMALISED from the post's topic: a doc is only written for
 * a message whose channel IS a forum topic (findByChannelId hits), so a forum-space
 * channel that somehow is not a topic is a harmless no-op. Backfill is not required
 * (greenfield).
 *
 * The accepted/"solved" state is deliberately NOT projected here: it is derived at query
 * time from a LEFT JOIN to chatom_forum_topics (accepted_message_id) in the read
 * repository. That is why an ACCEPT needs no re-projection and the "solved" facet never
 * goes stale — this listener only trails the post's body and placement facets.
 */
final readonly class ProjectSearchDocument
{
    public function __construct(
        private ForumSearchStoreRepository $store,
        private ForumTopicReadRepository $topics,
        private readonly ForumSettings $forumSettings,
    ) {}

    /**
     * A new forum post landed: upsert its search document. Scoped to the forum space via
     * the originating command's space — a non-forum message is ignored.
     */
    public function onSent(MessageSent $event): void
    {
        if ($event->space->value !== $this->forumSpace()) {
            return;
        }

        $this->project($event->message);
    }

    /**
     * A post's body was edited: re-upsert so the document's body_text trails the edit.
     * Only a channel found in the forum-owned topic store is projected.
     */
    public function onEdited(MessageEdited $event): void
    {
        $this->project($event->message);
    }

    /**
     * A post was deleted: drop its search document by its message id. Idempotent.
     */
    public function onDeleted(MessageDeleted $event): void
    {
        $this->store->delete($event->message->id->value);
    }

    /**
     * Upsert the denormalised document for a forum post, deriving category_id from its
     * topic. Only a message whose channel is a real forum topic yields a doc; anything
     * else is a no-op, so a stray forum-space non-topic channel never pollutes the index.
     * The accepted/"solved" state is NOT written here — it is a query-time topic join.
     */
    private function project(MessageView $message): void
    {
        $channelId = $message->channel->value;

        $topic = $this->topics->findByChannelId($channelId);

        if ($topic === null) {
            return;
        }

        $this->store->upsert(
            messageId: $message->id->value,
            channelId: $channelId,
            categoryId: $topic->category_id !== null ? (string) $topic->category_id : null,
            authorId: $message->sender->id,
            bodyText: $message->body,
            createdAt: $message->createdAt,
        );
    }

    /**
     * The forum space name — the single source read by the provider, models and
     * migrations. A message on any other space is not a forum post.
     */
    private function forumSpace(): string
    {
        return $this->forumSettings->space;
    }
}
