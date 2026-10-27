<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Enums\ForumProjection;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Pipeline\ProjectSearchDocument;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Enums\PollProjection;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Internal\Services\RepairService;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\Services\LabelGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

function companionRepairActor(): ActorRef
{
    return ActorRef::of(type: 'operator', id: 'ops-companion');
}

function companionRepair(Projection $code, string $space, array $ids, ?string $digest = null): RepairScope
{
    return new RepairScope(
        spaceId: $space,
        projection: $code,
        ids: $ids,
        actor: companionRepairActor(),
        expectedDigest: $digest,
    );
}

function companionForumPost(): array
{
    $actor = 'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa';
    $channel = ForumChannel::query()->create([
        'type' => 'forum_topic',
        'created_by_type' => 'user', 'created_by_id' => $actor,
    ]);
    ForumMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actor,
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);
    $message = ForumMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => $actor,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'live post body',
    ]);
    ForumTopic::query()->create([
        'channel_id' => $channel->getKey(),
        'slug' => 'repair-topic',
        'first_message_id' => $message->getKey(),
        'forum_mode' => 'flat',
        'hot_score' => 12.5,
        'top_score' => 3.25,
        'hot_rank_key' => ForumRankKey::zero(),
        'top_rank_key' => ForumRankKey::zero(),
    ]);

    return [$channel, $message];
}

it('rebuilds forum vote stats from ballots and refuses the default space', function (): void {
    [, $message] = companionForumPost();
    $messageId = (string) $message->getKey();
    $memberId = 'bbbbbbbb-bbbb-7bbb-8bbb-bbbbbbbbbbbb';

    ForumMessageVote::query()->create([
        'message_id' => $messageId,
        'member_type' => 'user', 'member_id' => $memberId,
        'vote' => ForumMessageVote::UP,
    ]);
    ForumMessageVoteStat::query()->create([
        'message_id' => $messageId,
        'up_count' => 9,
        'down_count' => 0,
        'score' => 9,
        'wilson' => 0.1,
        'needs_rerank' => false,
    ]);

    $service = app(RepairService::class);
    $preview = $service->dryRun(companionRepair(ForumProjection::Vote, 'forum', [$messageId]));
    expect($preview->drifted)->toBe(1);

    $wrongPreview = $service->dryRun(companionRepair(ForumProjection::Vote, 'default', [$messageId]));
    $wrong = $service->apply(companionRepair(
        ForumProjection::Vote,
        'default',
        [$messageId],
        $wrongPreview->digest,
    ));
    expect($wrong->outcome)->toBe(RepairOutcome::Refused)
        ->and($wrong->reason)->toBe('wrong_space')
        ->and((int) ForumMessageVoteStat::query()->whereKey($messageId)->value('score'))->toBe(9);

    $applied = $service->apply(companionRepair(ForumProjection::Vote, 'forum', [$messageId], $preview->digest));
    expect($applied->outcome)->toBe(RepairOutcome::Applied)
        ->and((int) ForumMessageVoteStat::query()->whereKey($messageId)->value('score'))->toBe(1)
        ->and(ForumMessageVote::query()->where('message_id', $messageId)->count())->toBe(1);
});

it('rebuilds forum rank keys from stored scores without inventing scores', function (): void {
    [$channel] = companionForumPost();
    $id = (string) $channel->getKey();
    $topic = ForumTopic::query()->whereKey($id)->first();
    $hot = (float) $topic->hot_score;
    $service = app(RepairService::class);
    $preview = $service->dryRun(companionRepair(ForumProjection::Rank, 'forum', [$id]));
    $applied = $service->apply(companionRepair(ForumProjection::Rank, 'forum', [$id], $preview->digest));

    $topic->refresh();
    expect($applied->outcome)->toBe(RepairOutcome::Applied)
        ->and((float) $topic->hot_score)->toBe($hot)
        ->and((string) $topic->hot_rank_key)->toBe(ForumRankKey::fromFloat($hot))
        ->and((string) $topic->top_rank_key)->toBe(ForumRankKey::fromFloat((float) $topic->top_score));
});

it('rebuilds forum search documents from the post body', function (): void {
    [, $message] = companionForumPost();
    $messageId = (string) $message->getKey();
    ForumSearchDocument::query()->create([
        'message_id' => $messageId,
        'channel_id' => $message->channel_id,
        'author_type' => 'user', 'author_id' => $message->sender_id,
        'body_text' => 'stale',
        'created_at' => now(),
    ]);

    // A singleton rebuilder must never retain an operation runner or its scoped handles.
    app()->bind(Messages::class, static fn () => throw new LogicException('Repair must use snapshots.'));
    app()->bind(ProjectSearchDocument::class, static fn () => throw new LogicException('Repair must not construct operation stages.'));

    $service = app(RepairService::class);
    $preview = $service->dryRun(companionRepair(ForumProjection::Search, 'forum', [$messageId]));
    expect($service->apply(companionRepair(ForumProjection::Search, 'forum', [$messageId], $preview->digest))->outcome)
        ->toBe(RepairOutcome::Applied)
        ->and((string) ForumSearchDocument::query()->whereKey($messageId)->value('body_text'))->toBe('live post body')
        ->and((string) $message->fresh()->body)->toBe('live post body');
});

it('rebuilds poll tallies from ballots and keeps closed without storing viewer votes', function (): void {
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => 'cccccccc-cccc-7ccc-8ccc-cccccccccccc',
    ]);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => 'cccccccc-cccc-7ccc-8ccc-cccccccccccc',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'poll',
    ]);
    $instance = PollExtension::query()->create([
        'message_id' => $message->getKey(),
        'instance_id' => 'poll-1',
        'version' => 1,
        'data' => [
            'tallies' => ['A' => 99, 'B' => 0],
            'totalVotes' => 99,
            'closed' => true,
        ],
    ]);
    PollVote::query()->create([
        'poll_instance_id' => $instance->getKey(),
        'actor_type' => 'user', 'actor_id' => 'dddddddd-dddd-7ddd-8ddd-dddddddddddd',
        'option_id' => 'A',
    ]);

    $service = app(RepairService::class);
    $id = (string) $instance->getKey();
    $preview = $service->dryRun(companionRepair(PollProjection::Tally, 'default', [$id]));
    $applied = $service->apply(companionRepair(PollProjection::Tally, 'default', [$id], $preview->digest));

    $data = $instance->fresh()->data;
    expect($applied->outcome)->toBe(RepairOutcome::Applied)
        ->and($data['tallies']['A'])->toBe(1)
        ->and($data['totalVotes'])->toBe(1)
        ->and($data['closed'])->toBeTrue()
        ->and($data)->not->toHaveKey('voted');
});

it('accepts plugin projections in chatom:repair and the drift label once the plugins are enabled', function (): void {
    foreach ([ForumProjection::Vote, ForumProjection::Rank, ForumProjection::Search, PollProjection::Tally] as $projection) {
        expect(LabelGuard::metric(SignalName::ProjDrift, ['projection' => $projection->value]))->toBe(['projection' => $projection->value]);
    }

    Artisan::call('chatom:repair', ['projection' => 'PRJ-NOPE', '--id' => ['1']]);

    expect(Artisan::output())->toContain(ForumProjection::Vote->value)->toContain(PollProjection::Tally->value);
});
