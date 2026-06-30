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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opens a forum topic atomically: in ONE transaction it creates a forum_topic
 * channel (title from the command), inserts the chatom_forum_topics sidecar row
 * with a slug uniquely derived from the title, sends the first post THROUGH
 * MessageService::send (so it traverses the send pipeline and writes the Outbox —
 * never a raw Message::create), then stamps forum_topics.first_message_id.
 *
 * The channel and message persistence is delegated to the core services
 * (ChannelService / MessageService); only the forum sidecar row work goes through
 * the forum store repository. The whole sequence is one DB::transaction, so a
 * failure at any step rolls the topic back whole.
 */
final readonly class CreateTopicAction
{
    public function __construct(
        private Chatom $chatom,
        private ForumTopicReadRepository $topics,
        private ForumTopicStoreRepository $store,
    ) {}

    public function execute(CreateTopicCommand $command): ForumTopic
    {
        $slug = $this->uniqueSlug($command->title);

        return DB::transaction(function () use ($command, $slug): ForumTopic {
            $channel = $this->chatom->channels()->create(new CreateChannelData(
                type: 'forum_topic',
                createdBy: $command->author->getChatomId(),
                panel: $command->panel,
                name: $command->title,
            ));

            // The channels table carries a `title` distinct from `name`; set it so
            // the topic heading is preserved on the channel too.
            $channel = $this->chatom->channels()->update(
                channel: $channel,
                attributes: ['title' => $command->title],
            );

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

    /**
     * A slug derived from the title and disambiguated against existing topics: the
     * kebab base, then `-2`, `-3`, … until free. Keeps the unique constraint
     * satisfied without relying on a DB round-trip failure.
     */
    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);

        if ($base === '') {
            $base = 'topic';
        }

        $slug = $base;
        $suffix = 2;

        while ($this->topics->slugExists($slug)) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }
}
