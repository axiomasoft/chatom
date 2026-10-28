<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require_once dirname(__DIR__, 2).'/Support/Security/VisibilityMatrix.php';

/**
 * The visibility oracle matrix (D18): every reader-facing route × the status of one target message (visible, hidden,
 * pending, deleted) × the reader (its author, a member, a moderator of the channel, an outsider). A reader that
 * MessageVisibility does not show the target gets exactly the answer it would get if the target had never existed:
 * the response with the target in place equals, byte for byte, the response after the target and every row naming it
 * (reactions, pins, mentions, flags, votes, search documents, topic pointers) are removed and the scores recomputed.
 * So no id, body, counter, pointer, rank, facet or 404-versus-403 tells it apart. A reader that is shown the target
 * gets a different answer. A route reaching a message that is not in this matrix fails the registry check.
 *
 * Documented exceptions, asserted on their own below: recovery returns a withheld or deleted row as a content-free
 * tombstone (its place in the stream, by protocol), and reply_to_id/parent_id stay structural.
 */
uses(RefreshDatabase::class);

afterEach(function (): void {
    visibilityMatrixUninstall();
});

beforeEach(function (): void {
    visibilityMatrixBoot($this);
});

// Shard 0 of 4 of the matrix cases; VisibilityMatrixShard{1,2,3}Test hold the rest so parallel workers share them.
it('answers a reader the target is not shown to exactly as if it never existed', function (string $route, string $space, string $status): void {
    visibilityMatrixCheck($route, $space, $status);
})->with(MatrixRows::shard(iterator_to_array(visibilityMatrixCases()), 0, 4));

it('lists only open flags of the selected topic whose messages the moderator can see', function (string $status): void {
    $world = visibilityMatrixWorld('forum', $status);
    $otherChannel = ForumChannel::query()->create(['type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => MATRIX_MODERATOR]);
    $otherMessage = ForumMessage::query()->create([
        'channel_id' => $otherChannel->getKey(), 'sender_type' => 'user', 'sender_id' => MATRIX_AUTHOR,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'other topic',
    ]);
    ForumFlag::query()->create([
        'message_id' => $otherMessage->getKey(), 'flagger_member_type' => 'user', 'flagger_member_id' => MATRIX_MEMBER, 'reason' => 'Other topic',
    ]);
    ForumFlag::query()->create([
        'message_id' => $world['target'], 'flagger_member_type' => 'user', 'flagger_member_id' => MATRIX_MODERATOR,
        'reason' => 'Resolved', 'resolved_at' => now(),
    ]);

    $response = test()->getJson(route('chatom.forum.topics.flags', ['slug' => $world['slug'], 'space' => 'forum']), ['X-Chatom-Actor' => MATRIX_MODERATOR])->assertOk();

    expect(array_column($response->json('data'), 'id'))->toBe($status === 'deleted' ? [] : [$world['flag']]);
})->with(['visible', 'hidden', 'pending', 'deleted']);

it('scopes solved search to the accepted answer visibility of the exact viewer', function (string $status): void {
    $world = visibilityMatrixWorld('forum', $status);
    $search = visibilityMatrixRoutes()['forum.search solved']['call'];
    $member = visibilityMatrixAsk($search, $world, MATRIX_MEMBER);
    $moderator = visibilityMatrixAsk($search, $world, MATRIX_MODERATOR);
    $accepted = array_values(array_filter($moderator['body']['data'], static fn (array $hit): bool => $hit['is_accepted']));

    expect($member['status'])->toBe(200)
        ->and($member['body']['data'])->toBe([])
        ->and($member['raw'])->not->toContain(MATRIX_CANARY, $world['target'])
        ->and($moderator['status'])->toBe(200);

    if ($status === 'deleted') {
        expect($moderator['body']['data'])->toBe([]);
    } else {
        expect(array_column($accepted, 'message_id'))->toBe([$world['target']])
            ->and($moderator['raw'])->toContain(MATRIX_CANARY);
    }
})->with(['hidden', 'pending', 'deleted']);

it('covers every registered chatom route, in the matrix or as a route that reaches no message', function (): void {
    $registered = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = $route->getName();

        if (is_string($name) && str_starts_with($name, 'chatom.')) {
            $registered[] = substr($name, strlen('chatom.'));
        }
    }

    $covered = array_merge(
        array_map(static fn (string $key): string => explode(' ', $key)[0], array_keys(visibilityMatrixRoutes())),
        array_keys(visibilityMatrixRoutesWithoutMessages()),
    );
    sort($registered);
    $covered = array_values(array_unique($covered));
    sort($covered);

    expect($registered)->toBe($covered);
});

it('keeps reply_to_id and parent_id structural: a visible reply names a withheld target, which answers like a missing one', function (string $status): void {
    $world = visibilityMatrixWorld('default', $status);
    $reply = Message::query()->create([
        'channel_id' => $world['channel'], 'sender_type' => 'user', 'sender_id' => MATRIX_MEMBER,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'a reply',
        'silent' => false, 'position' => 4, 'position_source' => 'commit',
        'reply_to_id' => $world['target'], 'parent_id' => $world['target'], 'thread_root_id' => $world['target'],
    ]);
    $headers = ['X-Chatom-Actor' => MATRIX_MEMBER];
    $history = test()->getJson(route('chatom.messages.index', ['channel' => $world['channel']]), $headers)->assertOk();
    $row = collect($history->json('data'))->firstWhere('id', (string) $reply->getKey());
    $show = static function (string $id) use ($headers): array {
        $response = test()->getJson(route('chatom.messages.show', ['message' => $id]), $headers);

        return [$response->status(), visibilityMatrixWithoutVolatile(json_decode(str_replace($id, '<id>', (string) $response->getContent()), true))];
    };
    $target = $show($world['target']);

    expect([$row['reply_to_id'], $row['parent_id']])->toBe([$world['target'], $world['target']])
        ->and((string) $history->getContent())->not->toContain(MATRIX_CANARY)
        ->and($target[0])->toBe(404)
        ->and($target)->toBe($show('0192f3a4-5b6c-7d8e-9f01-23456789abcd'));
})->with(['hidden', 'pending', 'deleted']);

it('answers a new reply or parent naming a target the sender is not shown exactly like a missing id (D19)', function (string $status): void {
    $world = visibilityMatrixWorld('default', $status);
    $send = static function (string $actor, string $field, string $target) use ($world): array {
        $response = test()->postJson(route('chatom.messages.store', ['channel' => $world['channel']]), ['body' => 'a reply', $field => $target], ['X-Chatom-Actor' => $actor]);

        return [$response->status(), visibilityMatrixWithoutVolatile(json_decode(str_replace($target, '<id>', (string) $response->getContent()), true))];
    };
    $missing = '0192f3a4-5b6c-7d8e-9f01-23456789abcd';

    foreach ([MATRIX_MEMBER, MATRIX_AUTHOR] as $actor) {
        $answer = $send($actor, 'reply_to_id', $world['target']);

        expect($answer[0])->toBe(422)
            ->and($answer)->toBe($send($actor, 'reply_to_id', $missing))
            ->and(json_encode($answer, JSON_THROW_ON_ERROR))->not->toContain(MATRIX_CANARY);
    }

    // A moderator of the channel is shown a withheld target and may answer it; a deleted one is shown to nobody. The
    // world wrote positions 1-3 by hand: the commit counter continues after them.
    DB::table('chatom_channels')->where('id', $world['channel'])->update(['next_message_position' => 3]);

    expect($send(MATRIX_MODERATOR, 'reply_to_id', $world['target'])[0])->toBe($status === 'deleted' ? 422 : 201);
})->with(['hidden', 'pending', 'deleted']);
