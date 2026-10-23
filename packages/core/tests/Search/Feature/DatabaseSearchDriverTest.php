<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Search\Internal\Drivers\DatabaseSearchDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Exercises the default Database search driver against the real default-space
 * messages table on SQLite: a scoped LIKE over message bodies. It must return the
 * matching rows, exclude non-matching bodies AND other channels, escape LIKE
 * wildcards so a literal `%` does not match everything, and answer with ids in a
 * SearchResult whose cursor continues after the page.
 */
uses(RefreshDatabase::class);

function searchDriver(): DatabaseSearchDriver
{
    return new DatabaseSearchDriver(spaces: app(SpaceDefinitions::class));
}

/** @return list<string> */
function searchIds(Channel $channel, string $text, int $limit = 20, ?string $cursor = null): array
{
    return searchResult($channel, $text, $limit, $cursor)->messageIds;
}

function searchResult(Channel $channel, string $text, int $limit = 20, ?string $cursor = null): SearchResult
{
    return searchDriver()->search(new SearchQuery(
        space: SpaceId::from('default'),
        channelId: (string) $channel->getKey(),
        text: $text,
        limit: $limit,
        cursor: $cursor,
    ));
}

function searchChannel(): Channel
{
    return Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ]);
}

function seedMessage(Channel $channel, ?string $body): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
        'type' => MessageType::Regular,
        'body' => $body,
        'status' => MessageStatus::Sent,
    ]);
}

it('returns the ids of the messages whose body matches the substring query', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'the quick brown fox jumps');
    seedMessage($channel, 'totally unrelated content');

    expect(searchIds($channel, 'brown fox'))->toBe([(string) $hit->getKey()]);
});

it('excludes messages that do not match the query', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'hello world');
    $other = seedMessage($channel, 'goodbye moon');

    expect(searchIds($channel, 'hello'))->toContain((string) $hit->getKey())->not->toContain((string) $other->getKey());
});

it('scopes the search to the given channel and ignores other channels', function (): void {
    $channelA = searchChannel();
    $channelB = searchChannel();

    $inA = seedMessage($channelA, 'shared keyword here');
    seedMessage($channelB, 'shared keyword elsewhere');

    expect(searchIds($channelA, 'shared keyword'))->toBe([(string) $inA->getKey()]);
});

it('leaves withheld messages to core, which shows them to a moderator only, and skips deleted ones', function (): void {
    $channel = searchChannel();

    $shown = seedMessage($channel, 'secret phrase shown');
    $hidden = seedMessage($channel, 'secret phrase hidden');
    $hidden->forceFill(['status' => MessageStatus::Hidden])->save();
    $pending = seedMessage($channel, 'secret phrase pending');
    $pending->forceFill(['status' => MessageStatus::Pending])->save();
    seedMessage($channel, 'secret phrase deleted')->delete();

    expect(searchIds($channel, 'secret phrase'))
        ->toEqualCanonicalizing([(string) $shown->getKey(), (string) $hidden->getKey(), (string) $pending->getKey()]);
});

it('skips messages with a null body', function (): void {
    $channel = searchChannel();

    seedMessage($channel, null);
    $withBody = seedMessage($channel, 'visible body text');

    expect(searchIds($channel, 'body'))->toBe([(string) $withBody->getKey()]);
});

it('does not let a bare percent wildcard term match every row (acceptance: literal % is not a wildcard)', function (): void {
    $channel = searchChannel();

    seedMessage($channel, 'discount is 50% today');
    seedMessage($channel, 'no special characters at all');

    // A bare `%` term must NOT behave like a wildcard matching every body.
    expect(count(searchIds($channel, '%')))->toBeLessThan(2);
});

it('finds a body containing a literal underscore without treating it as a wildcard', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'a_b file_name here');
    seedMessage($channel, 'totally unrelated content');

    expect(searchIds($channel, 'file_name'))->toBe([(string) $hit->getKey()]);
});

it('finds a body containing a literal percent sign', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'discount 50% off');
    seedMessage($channel, 'no special characters at all');

    expect(searchIds($channel, '50%'))->toBe([(string) $hit->getKey()]);
});

it('finds a literal exclamation mark without matching an escaped-percent decoy', function (): void {
    $channel = searchChannel();

    $hit = seedMessage(channel: $channel, body: 'literal ! marker');
    $decoy = seedMessage(channel: $channel, body: 'literal marker%');
    $plain = seedMessage(channel: $channel, body: 'literal marker');

    expect(searchIds(channel: $channel, text: '!'))
        ->toContain((string) $hit->getKey())
        ->not->toContain((string) $decoy->getKey(), (string) $plain->getKey())
        ->toHaveCount(1);
});

it('matches combined literal exclamation percent and underscore characters without wildcard decoys', function (): void {
    $channel = searchChannel();

    $hit = seedMessage(channel: $channel, body: 'literal !%_ marker');
    $expandedPercent = seedMessage(channel: $channel, body: 'literal !expanded_ marker');
    $expandedUnderscore = seedMessage(channel: $channel, body: 'literal !%x marker');
    $missingExclamation = seedMessage(channel: $channel, body: 'literal %_ marker');

    expect(searchIds(channel: $channel, text: '!%_'))
        ->toContain((string) $hit->getKey())
        ->not->toContain((string) $expandedPercent->getKey(), (string) $expandedUnderscore->getKey(), (string) $missingExclamation->getKey())
        ->toHaveCount(1);
});

it('matches case-insensitively so a lowercase term hits a mixed-case body', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'Hello World');

    expect(searchIds($channel, 'hello'))->toBe([(string) $hit->getKey()]);
});

it('still finds a plain substring term after the escaping change', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'quick brown fox');
    seedMessage($channel, 'totally unrelated content');

    expect(searchIds($channel, 'brown fox'))->toBe([(string) $hit->getKey()]);
});

it('returns an empty result for a blank query', function (): void {
    $channel = searchChannel();
    seedMessage($channel, 'anything at all');

    $result = searchResult($channel, '   ');

    expect($result->messageIds)->toBe([])
        ->and($result->nextCursor)->toBeNull();
});

it('pages by the cursor of the previous answer, newest first, without repeating or skipping an id', function (): void {
    $channel = searchChannel();
    $ids = [];

    foreach (range(1, 5) as $i) {
        $ids[] = (string) seedMessage($channel, "match number {$i}")->getKey();
    }
    $newestFirst = array_reverse($ids);

    $first = searchResult($channel, 'match number', limit: 2);
    $second = searchResult($channel, 'match number', limit: 2, cursor: $first->nextCursor);
    $third = searchResult($channel, 'match number', limit: 2, cursor: $second->nextCursor);

    expect($first->messageIds)->toBe(array_slice($newestFirst, 0, 2))
        ->and($first->nextCursor)->not->toBeNull()
        ->and($second->messageIds)->toBe(array_slice($newestFirst, 2, 2))
        ->and($second->nextCursor)->not->toBeNull()
        ->and($third->messageIds)->toBe(array_slice($newestFirst, 4, 1))
        ->and($third->nextCursor)->toBeNull();
});

it('starts from the top for a cursor it did not issue', function (): void {
    $channel = searchChannel();
    $hit = seedMessage($channel, 'match number one');

    expect(searchIds($channel, 'match', cursor: 'not-a-cursor'))->toBe([(string) $hit->getKey()]);
});
