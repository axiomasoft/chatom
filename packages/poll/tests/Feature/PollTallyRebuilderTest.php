<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Internal\Repair\PollTallyRebuilder;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Repair\Data\RepairScope;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Telemetry\Enums\ProjectionCode;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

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

    if ($votes > 0) {
        PollVote::query()->create([
            'poll_instance_id' => $instance->getKey(), 'actor_type' => 'user', 'actor_id' => $actor, 'option_id' => 'A',
        ]);
    }
    $space = app(SpaceDefinitions::class)->default();
    $scope = new RepairScope(
        spaceId: 'default', projection: ProjectionCode::PollTally,
        ids: [(string) $instance->getKey()], actor: ActorRef::of('operator', 'repair'),
    );
    expect((new PollTallyRebuilder)->inspect($space, $scope)->drifted)->toBe($drifted)
        ->and($instance->fresh()->data)->toBe($data);
})->with([
    [['tallies' => ['B' => 0, 'A' => 1], 'totalVotes' => 1], 0],
    [['tallies' => ['B' => '0', 'A' => '1'], 'totalVotes' => '1'], 0],
    [['tallies' => ['B' => false, 'A' => true], 'totalVotes' => true], 0],
    [['tallies' => ['B' => null, 'A' => 1], 'totalVotes' => 1], 0],
    [['tallies' => ['A' => 1.5], 'totalVotes' => 1], 1],
    [['tallies' => ['A' => 1], 'totalVotes' => null], 1],
    [['tallies' => ['A' => 1], 'totalVotes' => []], 1],
    [['tallies' => ['A' => 0], 'totalVotes' => []], 1, 0],
]);
