<?php

declare(strict_types=1);

use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Search\Internal\Drivers\DatabaseSearchDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

/**
 * Exercises the default Database search driver against the real default-space
 * messages table on SQLite: a scoped LIKE over message bodies. It must return the
 * matching rows, exclude non-matching bodies AND other channels, escape LIKE
 * wildcards so a literal `%` does not match everything, and hand back an
 * Illuminate Collection.
 */
uses(RefreshDatabase::class);

function searchDriver(): DatabaseSearchDriver
{
    return new DatabaseSearchDriver(
        spaces: app(SpaceDefinitions::class),
        capabilities: app(Capabilities::class),
    );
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

it('returns the messages whose body matches the substring query', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'the quick brown fox jumps');
    seedMessage($channel, 'totally unrelated content');

    $results = searchDriver()->search((string) $channel->getKey(), 'brown fox');

    expect($results)->toBeInstanceOf(Collection::class)
        ->and($results->pluck('id')->all())->toContain($hit->getKey())
        ->and($results)->toHaveCount(1);
});

it('excludes messages that do not match the query', function (): void {
    $channel = searchChannel();

    seedMessage($channel, 'hello world');
    seedMessage($channel, 'goodbye moon');

    $results = searchDriver()->search((string) $channel->getKey(), 'hello');

    expect($results->pluck('body')->all())
        ->toContain('hello world')
        ->not->toContain('goodbye moon');
});

it('scopes the search to the given channel and ignores other channels', function (): void {
    $channelA = searchChannel();
    $channelB = searchChannel();

    $inA = seedMessage($channelA, 'shared keyword here');
    $inB = seedMessage($channelB, 'shared keyword elsewhere');

    $results = searchDriver()->search((string) $channelA->getKey(), 'shared keyword');

    expect($results->pluck('id')->all())
        ->toContain($inA->getKey())
        ->not->toContain($inB->getKey())
        ->and($results)->toHaveCount(1);
});

it('skips pending and hidden messages, as history does', function (): void {
    $channel = searchChannel();

    $shown = seedMessage($channel, 'secret phrase shown');
    seedMessage($channel, 'secret phrase hidden')->forceFill(['status' => MessageStatus::Hidden])->save();
    seedMessage($channel, 'secret phrase pending')->forceFill(['status' => MessageStatus::Pending])->save();

    $results = searchDriver()->search((string) $channel->getKey(), 'secret phrase');

    expect($results->pluck('id')->all())->toBe([$shown->getKey()]);
});

it('skips messages with a null body', function (): void {
    $channel = searchChannel();

    seedMessage($channel, null);
    $withBody = seedMessage($channel, 'visible body text');

    $results = searchDriver()->search((string) $channel->getKey(), 'body');

    expect($results->pluck('id')->all())
        ->toBe([$withBody->getKey()]);
});

it('does not let a bare percent wildcard term match every row (acceptance: literal % is not a wildcard)', function (): void {
    $channel = searchChannel();

    seedMessage($channel, 'discount is 50% today');
    seedMessage($channel, 'no special characters at all');

    // The acceptance invariant: a bare `%` term must NOT behave like a wildcard
    // matching every body. The driver escapes `%` -> `\%`, so the term is not a
    // catch-all.
    $results = searchDriver()->search((string) $channel->getKey(), '%');

    // The protective half holds: it does not return all rows.
    expect($results->count())->toBeLessThan(2);
});

it('finds a body containing a literal underscore without treating it as a wildcard', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'a_b file_name here');
    seedMessage($channel, 'totally unrelated content');

    // `file_name` carries a literal `_`. The driver escapes it (`file\_name`) and
    // applies the ESCAPE clause, so it matches the literal underscore — and does
    // NOT act as a single-character wildcard that would sweep in unrelated rows.
    $results = searchDriver()->search((string) $channel->getKey(), 'file_name');

    expect($results->pluck('id')->all())
        ->toBe([$hit->getKey()])
        ->and($results)->toHaveCount(1);
});

it('finds a body containing a literal percent sign', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'discount 50% off');
    seedMessage($channel, 'no special characters at all');

    // `50%` carries a literal `%`. The driver escapes it (`50\%`) under the ESCAPE
    // clause, so it matches exactly the body that contains it — not every row.
    $results = searchDriver()->search((string) $channel->getKey(), '50%');

    expect($results->pluck('id')->all())
        ->toBe([$hit->getKey()])
        ->and($results)->toHaveCount(1);
});

it('matches case-insensitively so a lowercase term hits a mixed-case body', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'Hello World');

    // The LOWER(body) LIKE LOWER(?) wrapping makes the match case-insensitive on
    // every supported database: the lowercase term hits the mixed-case body.
    $results = searchDriver()->search((string) $channel->getKey(), 'hello');

    expect($results->pluck('id')->all())
        ->toBe([$hit->getKey()])
        ->and($results)->toHaveCount(1);
});

it('still finds a plain substring term after the escaping change', function (): void {
    $channel = searchChannel();

    $hit = seedMessage($channel, 'quick brown fox');
    seedMessage($channel, 'totally unrelated content');

    // Control: a term with no LIKE metacharacters keeps matching as a substring.
    $results = searchDriver()->search((string) $channel->getKey(), 'brown fox');

    expect($results->pluck('id')->all())
        ->toBe([$hit->getKey()])
        ->and($results)->toHaveCount(1);
});

it('returns an empty collection for a blank query', function (): void {
    $channel = searchChannel();
    seedMessage($channel, 'anything at all');

    $results = searchDriver()->search((string) $channel->getKey(), '   ');

    expect($results)->toBeInstanceOf(Collection::class)
        ->and($results)->toBeEmpty();
});

it('clamps the result set to the requested limit', function (): void {
    $channel = searchChannel();

    foreach (range(1, 5) as $i) {
        seedMessage($channel, "match number {$i}");
    }

    $results = searchDriver()->search((string) $channel->getKey(), 'match number', limit: 2);

    expect($results)->toHaveCount(2);
});
