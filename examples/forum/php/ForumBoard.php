<?php

declare(strict_types=1);

namespace Example\Forum;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Contracts\ForumFeedReader;
use Chatom\Forum\Contracts\ForumSearch;
use Chatom\Forum\Contracts\ForumTopicReader;
use Chatom\Forum\Data\ForumFeedQuery;
use Chatom\Forum\Data\ForumSearchHitView;
use Chatom\Forum\Data\ForumSearchQuery;
use Chatom\Forum\Data\ForumTopicQuery;
use Chatom\Forum\Data\ForumTopicView;
use Chatom\Forum\Enums\ForumFeedOrder;
use Chatom\Forum\Enums\ForumSearchOrder;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;

/** A host application consumer. Dependencies can come from Laravel or a standalone test double. */
final readonly class ForumBoard
{
    public function __construct(private ForumTopicReader $topics, private ForumFeedReader $feed, private ForumSearch $search) {}

    public function topic(SpaceId $space, ActorRef $viewer, string $slug): ?ForumTopicView
    {
        return $this->topics->bySlug(new ForumTopicQuery($space, $viewer, $slug));
    }

    /** @return Page<ForumTopicView> */
    public function feed(SpaceId $space, ActorRef $viewer, ForumFeedOrder $sort = ForumFeedOrder::New, ?string $cursor = null): Page
    {
        return $this->feed->paginate(new ForumFeedQuery($space, $viewer, sort: $sort, cursor: $cursor, limit: 1));
    }

    /** @return Page<ForumSearchHitView> */
    public function search(SpaceId $space, ActorRef $viewer, string $term, ForumSearchOrder $sort = ForumSearchOrder::Recent): Page
    {
        return $this->search->search(new ForumSearchQuery($space, $viewer, $term, sort: $sort, limit: 1));
    }
}
