<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Contracts\ForumSearch;
use Chatom\Forum\Contracts\ForumTopicReader;
use Chatom\Forum\Data\ForumSearchHitView;
use Chatom\Forum\Data\ForumSearchQuery;
use Chatom\Forum\Data\ForumTopicQuery;
use Chatom\Forum\Data\ForumTopicViewerState;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Support\Composition\ForumPortFixture;

it('returns immutable public search hits and viewer state through the read ports', function (): void {
    ForumPortFixture::configure();
    $topic = ForumPortFixture::topic();
    $space = SpaceId::from('forum');
    $actor = ActorRef::of('user', ForumPortFixture::OWNER);
    $view = app(ForumTopicReader::class)->bySlug(new ForumTopicQuery($space, $actor, $topic->slug));
    $search = app(ForumSearch::class)->search(new ForumSearchQuery($space, $actor));
    expect($view->viewerState)->toBeInstanceOf(ForumTopicViewerState::class)
        ->and($search->items[0])->toBeInstanceOf(ForumSearchHitView::class)
        ->and($search->items[0]->topicId)->toEqual($view->id)
        ->and(fn () => $view->viewerState->unreadCount = 999)->toThrow(Error::class)
        ->and(fn () => $search->items[0]->excerpt = 'mutated')->toThrow(Error::class);
});
