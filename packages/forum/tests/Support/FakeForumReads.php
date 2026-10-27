<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Forum\Contracts\ForumFeedReader;
use Chatom\Forum\Contracts\ForumSearch;
use Chatom\Forum\Contracts\ForumTopicReader;
use Chatom\Forum\Data\ForumFeedQuery;
use Chatom\Forum\Data\ForumSearchHitView;
use Chatom\Forum\Data\ForumSearchQuery;
use Chatom\Forum\Data\ForumTopicQuery;
use Chatom\Forum\Data\ForumTopicView;
use Chatom\Support\Data\Page;

/** Minimal host test double: fixtures are already authorized for the supplied viewer, no runtime internals. */
final readonly class FakeForumReads implements ForumFeedReader, ForumSearch, ForumTopicReader
{
    /** @param list<ForumTopicView> $topics @param list<ForumSearchHitView> $hits */
    public function __construct(private array $topics, private array $hits) {}

    public function bySlug(ForumTopicQuery $query): ?ForumTopicView
    {
        return array_find($this->topics, static fn (ForumTopicView $view): bool => $view->slug === $query->slug);
    }

    public function paginate(ForumFeedQuery $query): Page
    {
        return new Page(array_slice($this->topics, 0, $query->limit));
    }

    public function search(ForumSearchQuery $query): Page
    {
        return new Page(array_slice($this->hits, 0, $query->limit));
    }
}
