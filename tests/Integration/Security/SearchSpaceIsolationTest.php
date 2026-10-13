<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\ChatManager;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Search\Internal\Services\SearchService;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaAttachment;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaAttachment;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Search stays inside its space (P2, D18): two spaces hold a channel 1 with a message 1 and different bodies, and a
 * search of one finds nothing of the other. Withheld, hidden and deleted hits are not shown, and a driver that
 * answers with an id of another space reveals nothing: core reads ids back in the space of the channel.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->bootedSpaces = app(SpaceRegistry::class);
    ChatomConfig::set('chatom.drivers.search', 'database');
});

afterEach(function (): void {
    app()->instance(SpaceRegistry::class, $this->bootedSpaces);
    IsolatedSpaceDatabase::tearDown();
});

/** @return array{alpha: Space, beta: Space} */
function searchIsolationSpaces(): array
{
    IsolatedSpaceDatabase::register('space_alpha');
    IsolatedSpaceDatabase::register('space_beta');

    $alpha = (new Space)->id('alpha')->idStrategy('bigint')->tablePrefix('alpha_chat')->connection('space_alpha')->channelType('messaging')
        ->features(['attachments' => true])
        ->models(['channel' => AlphaChannel::class, 'member' => AlphaMember::class, 'message' => AlphaMessage::class, 'attachment' => AlphaAttachment::class]);
    $beta = (new Space)->id('beta')->idStrategy('bigint')->tablePrefix('beta_chat')->tables(['messages' => 'beta_posts'])->connection('space_beta')->channelType('messaging')
        ->features(['attachments' => true])
        ->models(['channel' => BetaChannel::class, 'member' => BetaMember::class, 'message' => BetaMessage::class, 'attachment' => BetaAttachment::class]);

    $registry = spaceRegistryFixture(app(SpaceRegistry::class), $alpha);
    $registry = spaceRegistryFixture($registry, $beta);
    (new SchemaFixtures)->migrate($registry->get('alpha'));
    (new SchemaFixtures)->migrate($registry->get('beta'));

    return ['alpha' => $registry->get('alpha'), 'beta' => $registry->get('beta')];
}

function searchIsolationMessage(string $class, int $id, string $body, MessageStatus $status = MessageStatus::Sent): void
{
    $class::query()->create([
        'id' => $id, 'channel_id' => 1, 'sender_type' => 'user', 'sender_id' => 1,
        'type' => 'regular', 'status' => $status->value, 'body' => $body,
    ]);
}

/** Channel 1 and message 1 in both spaces, with the same ids and different bodies. */
function searchIsolationSeed(): void
{
    AlphaChannel::query()->create(['id' => 1, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 1]);
    BetaChannel::query()->create(['id' => 1, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 1]);
    searchIsolationMessage(AlphaMessage::class, 1, 'needle of alpha');
    searchIsolationMessage(BetaMessage::class, 1, 'needle of beta');
}

function searchIsolationViewer(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string
        {
            return '9d8c7b6a-5f4e-7d3c-8b2a-1f0e9d8c7b6a';
        }

        public function getChatomName(): string
        {
            return 'Searcher';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function searchIsolationService(): SearchService
{
    return new SearchService(app(ChatManager::class), app(SpaceDefinitions::class), app(PaginationLimits::class));
}

it('finds only the messages of the space of the channel, whatever the ids of the other space', function (): void {
    searchIsolationSpaces();
    searchIsolationSeed();
    $service = searchIsolationService();

    $inBeta = $service->search(BetaChannel::query()->findOrFail(1), searchIsolationViewer(), 'needle');
    $inAlpha = $service->search(AlphaChannel::query()->findOrFail(1), searchIsolationViewer(), 'needle');

    expect($inBeta->messageIds)->toBe(['1'])
        ->and(BetaMessage::query()->find(1)?->body)->toBe('needle of beta')
        ->and($inAlpha->messageIds)->toBe(['1'])
        ->and(AlphaMessage::query()->find(1)?->body)->toBe('needle of alpha');
});

it('does not find a text that exists only in the other space', function (): void {
    searchIsolationSpaces();
    searchIsolationSeed();
    searchIsolationMessage(AlphaMessage::class, 2, 'only alpha knows the password');

    $result = searchIsolationService()->search(BetaChannel::query()->findOrFail(1), searchIsolationViewer(), 'password');

    expect($result->messageIds)->toBe([])
        ->and($result->nextCursor)->toBeNull();
});

it('hides withheld, hidden and deleted hits from a viewer who does not moderate the channel', function (): void {
    searchIsolationSpaces();
    searchIsolationSeed();
    searchIsolationMessage(BetaMessage::class, 2, 'needle hidden by a moderator', MessageStatus::Hidden);
    searchIsolationMessage(BetaMessage::class, 3, 'needle held for approval', MessageStatus::Pending);
    searchIsolationMessage(BetaMessage::class, 4, 'needle deleted');
    BetaMessage::query()->findOrFail(4)->delete();

    $result = searchIsolationService()->search(BetaChannel::query()->findOrFail(1), searchIsolationViewer(), 'needle');

    expect($result->messageIds)->toBe(['1']);
});

it('reveals nothing of another space when a driver answers with its ids', function (): void {
    searchIsolationSpaces();
    searchIsolationSeed();
    // Message 2 exists only in alpha; message 1 exists in both, in beta with another body.
    searchIsolationMessage(AlphaMessage::class, 2, 'secret of alpha');
    $stale = new class implements SearchDriver
    {
        public function search(SearchQuery $query): SearchResult
        {
            // Ids of alpha, answered to a query of beta; id 9 exists in neither.
            return new SearchResult(['2', '9', 'not-an-id']);
        }
    };
    $manager = app(ChatManager::class);
    $resolved = new ReflectionProperty($manager, 'resolved');
    $resolved->setValue($manager, ['search' => ['database' => $stale]]);

    $result = searchIsolationService()->search(BetaChannel::query()->findOrFail(1), searchIsolationViewer(), 'secret');

    expect($result->messageIds)->toBe([]);
});

it('asks the driver for the space of the channel', function (): void {
    searchIsolationSpaces();
    searchIsolationSeed();
    $queries = [];
    $recorder = new class($queries) implements SearchDriver
    {
        /** @param list<SearchQuery> $queries */
        public function __construct(public array &$queries) {}

        public function search(SearchQuery $query): SearchResult
        {
            $this->queries[] = $query;

            return new SearchResult([]);
        }
    };
    $manager = app(ChatManager::class);
    $resolved = new ReflectionProperty($manager, 'resolved');
    $resolved->setValue($manager, ['search' => ['database' => $recorder]]);

    searchIsolationService()->search(BetaChannel::query()->findOrFail(1), searchIsolationViewer(), 'needle');

    expect($queries)->toHaveCount(1)
        ->and($queries[0]->space->value)->toBe('beta')
        ->and($queries[0]->channelId)->toBe('1')
        ->and($queries[0]->text)->toBe('needle');
});
