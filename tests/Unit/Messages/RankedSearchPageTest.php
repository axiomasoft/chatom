<?php

declare(strict_types=1);

use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Chatom\Search\Internal\Services\RankedSearchPage;
use Chatom\Spaces\Data\SpaceId;

pest()->group('database-free');

it('counts every ranked entry but checks visibility only for new candidates', function (): void {
    $driver = new class implements SearchDriver
    {
        public function search(SearchQuery $query): SearchResult
        {
            $ranked = ['a', 'a', 'hidden', 'a', 'hidden', 'b', 'c'];
            $offset = (int) $query->cursor;

            return new SearchResult(array_slice($ranked, $offset, $query->limit), (string) ($offset + $query->limit));
        }
    };
    $checked = [];
    $result = RankedSearchPage::read(
        $driver,
        new SearchQuery(SpaceId::from('default'), 'channel', 'match', 3),
        6,
        static function (array $ids) use (&$checked): array {
            array_push($checked, ...$ids);

            return array_values(array_diff($ids, ['hidden']));
        },
    );

    expect($checked)->toBe(['a', 'hidden', 'b'])
        ->and($result->messageIds)->toBe(['a', 'b'])
        ->and($result->nextCursor)->toBe('6');
});

it('ends a refill when the driver cycles back to an earlier cursor', function (): void {
    $driver = new class implements SearchDriver
    {
        public int $calls = 0;

        public function search(SearchQuery $query): SearchResult
        {
            $this->calls++;

            return new SearchResult(['hidden'], $query->cursor === 'one' ? 'two' : 'one');
        }
    };
    $result = RankedSearchPage::read(
        $driver,
        new SearchQuery(SpaceId::from('default'), 'channel', 'match', 1, 'one'),
        100,
        static fn (array $ids): array => [],
    );

    expect($driver->calls)->toBe(2)
        ->and($result->messageIds)->toBe([])
        ->and($result->nextCursor)->toBeNull();
});

it('returns an empty page without querying when the limit or ceiling is non-positive', function (int $limit, int $ceiling): void {
    $driver = $this->createMock(SearchDriver::class);
    $driver->expects($this->never())->method('search');

    $result = RankedSearchPage::read(
        $driver,
        new SearchQuery(SpaceId::from('default'), 'channel', 'match', $limit),
        $ceiling,
        static fn (array $ids): array => $ids,
    );

    expect($result->messageIds)->toBe([])
        ->and($result->nextCursor)->toBeNull();
})->with([[0, 10], [-1, 10], [5, 0], [5, -1]]);
