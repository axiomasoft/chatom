<?php

declare(strict_types=1);

use Chatom\Tests\Golden\Support\GoldenWorld;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A withheld or deleted row of a recovery snapshot is a tombstone (C3): it keeps its place in the stream and says nothing
 * of who sent it, what kind it was, when it was edited or whether it was silent — and nothing of its content.
 */
uses(DatabaseMigrations::class);

afterEach(function (): void {
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

it('strips sender, type, edit time, silence and references from the row of a hidden post', function (): void {
    $world = new GoldenWorld($this);
    [, $post] = $world->posts;
    $world->request('chatom.forum.messages.hide', ['id' => $post], ['revision' => $world->messageRevision($post)])->assertSuccessful();

    $snapshot = $world->request('chatom.channels.recovery', ['channel' => $world->topicChannel, 'space' => 'forum'])->assertOk()->json();
    $rows = collect($snapshot['messages'])->keyBy('id');
    $tomb = $rows[$post];

    expect($tomb['visible'])->toBeFalse()
        ->and($tomb['sender'])->toBeNull()
        ->and($tomb['sender_kind'])->toBeNull()
        ->and($tomb['type'])->toBeNull()
        ->and($tomb['edited_at'])->toBeNull()
        ->and($tomb['silent'])->toBeNull()
        ->and($tomb['reply_to_id'])->toBeNull()
        ->and($tomb['parent_id'])->toBeNull()
        ->and($tomb['body'])->toBeNull()
        ->and($tomb['content'])->toBeNull()
        ->and($tomb['client_message_id'])->toBeNull()
        ->and($tomb['position'])->toBeInt();

    $shown = $rows[$world->posts[2]];

    expect($shown['visible'])->toBeTrue()
        ->and($shown['sender'])->toBeArray()
        ->and($shown['type'])->toBe('regular')
        ->and($shown['silent'])->toBeBool();
});
