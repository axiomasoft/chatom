<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\Enums\PollProjection;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Internal\Repair\PollTallyRebuilder;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Repair\Data\RepairScope;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * MySQL JSON columns reorder object keys; compare maps by sorted keys while
 * the values keep their exact types ('0' vs 0 vs false vs null).
 *
 * @param  array<array-key, mixed>  $value
 * @return array<array-key, mixed>
 */
function pollTallyKeySorted(array $value): array
{
    foreach ($value as $key => $item) {
        if (is_array($item)) {
            $value[$key] = pollTallyKeySorted($item);
        }
    }

    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

test('poll repair compares unordered and scalar tallies without rewriting valid state', function (array $data, int $drifted, int $votes = 1): void {
    $actor = 'cccccccc-cccc-7ccc-8ccc-cccccccccccc';
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $actor]);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => $actor,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'poll',
    ]);
    $instance = PollExtension::query()->create([
        'message_id' => $message->getKey(), 'instance_id' => 'repair-poll', 'version' => 1, 'data' => $data,
    ]);

    for ($index = 0; $index < $votes; $index++) {
        PollVote::query()->create([
            'poll_instance_id' => $instance->getKey(), 'actor_type' => 'user', 'actor_id' => $actor.$index, 'option_id' => 'A',
        ]);
    }
    $space = app(SpaceDefinitions::class)->default();
    $scope = new RepairScope(
        spaceId: 'default', projection: PollProjection::Tally,
        ids: [(string) $instance->getKey()], actor: ActorRef::of('operator', 'repair'),
    );
    expect(app(PollTallyRebuilder::class)->inspect($space, $scope)->drifted)->toBe($drifted)
        ->and(pollTallyKeySorted($instance->fresh()->data))->toBe(pollTallyKeySorted($data));
})->with([
    [['tallies' => ['B' => 0, 'A' => 1], 'totalVotes' => 1], 0],
    [['tallies' => ['B' => '0', 'A' => '1'], 'totalVotes' => '1'], 0],
    [['tallies' => ['B' => false, 'A' => true], 'totalVotes' => true], 0],
    [['tallies' => ['B' => null, 'A' => 1], 'totalVotes' => 1], 0],
    [['tallies' => ['A' => 1.5], 'totalVotes' => 1], 1],
    [['tallies' => ['A' => 1], 'totalVotes' => 1.9], 1],
    [['tallies' => ['A' => true], 'totalVotes' => 2], 1, 2],
    [['tallies' => ['A' => 1], 'totalVotes' => null], 1],
    [['tallies' => ['A' => 1], 'totalVotes' => []], 1],
    [['tallies' => ['A' => 0], 'totalVotes' => []], 1, 0],
]);

test('poll repair uses the same option decoding as the vote handler', function (array $options): void {
    $actor = 'cccccccc-cccc-7ccc-8ccc-cccccccccccc';
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $actor]);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => $actor,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'poll',
        'content' => ['type' => 'doc', 'content' => [['type' => 'extension', 'attrs' => [
            'ext' => 'chatom.poll', 'instanceId' => 'decode-poll', 'version' => 1, 'fallbackText' => 'poll',
            'data' => ['question' => 'Choose', 'options' => $options],
        ]]]],
    ]);
    $instance = PollExtension::query()->create([
        'message_id' => $message->getKey(), 'instance_id' => 'decode-poll', 'version' => 1,
        'data' => ['tallies' => ['12' => 99], 'totalVotes' => 99],
    ]);
    PollVote::query()->create([
        'poll_instance_id' => $instance->getKey(), 'actor_type' => 'user', 'actor_id' => $actor, 'option_id' => '12',
    ]);
    $space = app(SpaceDefinitions::class)->default();
    $scope = new RepairScope('default', PollProjection::Tally, [(string) $instance->getKey()], ActorRef::of('operator', 'repair'));
    $rebuilder = app(PollTallyRebuilder::class);
    $expected = ['tallies' => array_fill_keys(PollData::fromArray(['options' => $options])->optionIds(), 0), 'totalVotes' => 0];

    $instance->getConnection()->transaction(fn () => $rebuilder->applyOne($space, (string) $instance->getKey()));
    expect(pollTallyKeySorted($instance->fresh()->data))->toBe(pollTallyKeySorted($expected))
        ->and($rebuilder->inspect($space, $scope)->drifted)->toBe(0)
        ->and(PollVote::query()->where('poll_instance_id', $instance->getKey())->count())->toBe(1);
})->with([
    'non-string id' => [[['id' => 12, 'label' => 'Malformed'], ['id' => 'A', 'label' => 'Apple']]],
    'empty authoritative option list' => [[]],
]);
