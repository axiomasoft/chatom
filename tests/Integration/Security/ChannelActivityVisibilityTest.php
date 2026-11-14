<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Tests\Golden\Support\GoldenWorld;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A channel's activity (last message and its time) is the latest message the stream shows (C4): hiding the latest post,
 * restoring it or deleting it recomputes the activity in the same transaction, so the time of a withheld or deleted
 * message is never what a channel list tells every member.
 */
uses(DatabaseMigrations::class);

afterEach(function (): void {
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

function activityOf(GoldenWorld $world): array
{
    $channel = ForumChannel::query()->findOrFail($world->topicChannel);

    return [(string) $channel->last_message_id, $channel->last_message_at?->toIso8601String()];
}

function createdAtOf(string $id): string
{
    return ForumMessage::query()->withTrashed()->findOrFail($id)->created_at->toIso8601String();
}

it('moves the activity of a channel back when its latest post is hidden and forward when it is restored', function (): void {
    $world = new GoldenWorld($this);
    [$first, $second, $latest] = $world->posts;

    expect(activityOf($world))->toBe([$latest, createdAtOf($latest)]);

    $world->request('chatom.forum.messages.hide', ['id' => $latest], ['revision' => $world->messageRevision($latest)])->assertSuccessful();

    expect(activityOf($world))->toBe([$second, createdAtOf($second)])
        ->and(activityOf($world)[1])->not->toBe(createdAtOf($latest));

    $world->request('chatom.forum.messages.restore', ['id' => $latest], ['revision' => $world->messageRevision($latest)])->assertSuccessful();

    expect(activityOf($world))->toBe([$latest, createdAtOf($latest)]);
});

it('moves the activity of a channel back when its latest post is deleted', function (): void {
    $world = new GoldenWorld($this);
    [, $second, $latest] = $world->posts;

    $world->request('chatom.messages.destroy', ['message' => $latest], ['revision' => $world->messageRevision($latest), 'space' => 'forum', 'scope' => 'everyone'])->assertSuccessful();

    expect(activityOf($world))->toBe([$second, createdAtOf($second)]);
});

it('leaves the activity alone when a post that is not the latest is hidden', function (): void {
    $world = new GoldenWorld($this);
    [, $second, $latest] = $world->posts;
    $before = activityOf($world);

    $world->request('chatom.forum.messages.hide', ['id' => $second], ['revision' => $world->messageRevision($second)])->assertSuccessful();

    expect(activityOf($world))->toBe($before)
        ->and($before[0])->toBe($latest);
});
