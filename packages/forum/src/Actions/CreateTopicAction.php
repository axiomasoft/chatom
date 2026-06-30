<?php

declare(strict_types=1);

namespace Chatom\Forum\Actions;

use Chatom\Chatom;
use Chatom\Data\Channels\CreateChannelData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Forum\Data\CreateTopicCommand;
use Chatom\Forum\Models\ForumTopic;
use Chatom\Forum\Repositories\ForumTopicReadRepository;
use Chatom\Forum\Repositories\ForumTopicStoreRepository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opens a forum topic atomically: in ONE transaction it creates a forum_topic
 * channel (title carried on the create — no follow-up update), inserts the
 * chatom_forum_topics sidecar row with a slug uniquely derived from the title,
 * sends the first post THROUGH MessageService::send (so it traverses the send
 * pipeline and writes the Outbox — never a raw Message::create), then stamps
 * forum_topics.first_message_id.
 *
 * The whole sequence is one DB::transaction, so a failure at any step (e.g. the
 * first-post send throwing) rolls the channel and topic back whole — no orphans.
 * The slug unique index is the source of truth: the availability probe is only an
 * optimisation for the common sequential-duplicate case; a rare concurrent race is
 * caught and retried with a freshly derived slug.
 */
final readonly class CreateTopicAction
{
    /**
     * Bound on slug re-derivation when a concurrent create grabs the same slug
     * between our availability probe and our INSERT, so a non-slug unique failure
     * cannot loop forever.
     */
    private const MAX_SLUG_ATTEMPTS = 5;

    public function __construct(
        private Chatom $chatom,
        private ForumTopicReadRepository $topics,
        private ForumTopicStoreRepository $store,
    ) {}

    public function execute(CreateTopicCommand $command): ForumTopic
    {
        $base = $this->slugBase($command->title);
        $attempt = 1;

        while (true) {
            try {
                return $this->open($command, $this->availableSlug($base));
            } catch (UniqueConstraintViolationException $exception) {
                // A concurrent topic claimed this slug between the availability probe
                // and our INSERT. The whole transaction rolled back (no orphan
                // channel/topic) — re-derive against the now-committed competitor and
                // retry, bounded so a non-slug unique violation can't spin forever.
                if ($attempt >= self::MAX_SLUG_ATTEMPTS) {
                    throw $exception;
                }

                $attempt++;
            }
        }
    }

    /**
     * One atomic attempt: create the channel (title included), insert the sidecar
     * row with $slug, send the first post through the pipeline, stamp the pointer.
     */
    private function open(CreateTopicCommand $command, string $slug): ForumTopic
    {
        return DB::transaction(function () use ($command, $slug): ForumTopic {
            $channel = $this->chatom->channels()->create(new CreateChannelData(
                type: 'forum_topic',
                createdBy: $command->author->getChatomId(),
                panel: $command->panel,
                name: $command->title,
                title: $command->title,
            ));

            $topic = $this->store->create([
                'channel_id' => (string) $channel->getKey(),
                'slug' => $slug,
                'forum_mode' => $command->forumMode,
            ]);

            $message = $this->chatom->messages()->send(new SendMessageData(
                channelId: (string) $channel->getKey(),
                sender: $command->author,
                body: $command->body,
                content: $command->content,
                panel: $command->panel,
            ));

            return $this->store->update(
                topic: $topic,
                attributes: ['first_message_id' => (string) $message->getKey()],
            );
        });
    }

    private function slugBase(string $title): string
    {
        $base = Str::slug($title);

        return $base === '' ? 'topic' : $base;
    }

    /**
     * The first free slug for $base by optimistic probe: base, base-2, base-3, …
     * Handles the common sequential-duplicate case without a failed INSERT; the rare
     * concurrent race is caught and retried in execute().
     */
    private function availableSlug(string $base): string
    {
        $slug = $base;
        $suffix = 2;

        while ($this->topics->slugExists($slug)) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }
}
