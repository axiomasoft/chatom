<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Moderation\Internal\Persistence\ForumPostReadRepository;
use Chatom\Forum\Moderation\Internal\Services\ForumModerationAuthorization;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;

/**
 * Which of a topic's stored post pointers (first_message_id, accepted_message_id) name a post the viewer may
 * not see, so the topic payload does not reveal a post the post list, search and `GET /messages/{id}` hide.
 * Read-only: the stored pointers are untouched (an accept survives a hide, and a restore brings it back).
 *
 * A deleted post is masked for every viewer; a Pending/Hidden one only for a viewer who cannot moderate the
 * topic channel (the same rule the topic post list applies). One query covers the whole page; the moderator
 * check runs only for a topic that actually points at a withheld post.
 */
final readonly class ForumTopicWithheldPointers
{
    public function __construct(
        private ForumPostReadRepository $posts,
        private ForumModerationAuthorization $moderation,
        private ChannelLookup $channels,
    ) {}

    /**
     * @param  iterable<ForumTopic>  $topics
     * @return array<string, list<string>> topic channel id => the pointed-at message ids to hide from this viewer
     */
    public function forViewer(iterable $topics, Actor $viewer, ?string $space): array
    {
        $pointers = [];

        foreach ($topics as $topic) {
            foreach ([$topic->first_message_id, $topic->accepted_message_id] as $id) {
                if ($id !== null) {
                    $pointers[(string) $topic->channel_id][] = (string) $id;
                }
            }
        }

        $found = $this->posts->withheldAmong(array_values(array_unique(array_merge([], ...array_values($pointers)))), $space);
        $masked = [];

        foreach ($pointers as $channelId => $ids) {
            $deleted = array_values(array_intersect($ids, $found['deleted']));
            $withheld = array_values(array_intersect($ids, $found['withheld']));

            if ($withheld !== [] && $this->canModerate($channelId, $viewer, $space)) {
                $withheld = [];
            }

            if ($deleted !== [] || $withheld !== []) {
                $masked[$channelId] = [...$deleted, ...$withheld];
            }
        }

        return $masked;
    }

    private function canModerate(string $channelId, Actor $viewer, ?string $space): bool
    {
        $channel = $this->channels->find(id: $channelId, space: $space);

        return $channel instanceof Channel && $this->moderation->canModerate(channel: $channel, actor: $viewer);
    }
}
