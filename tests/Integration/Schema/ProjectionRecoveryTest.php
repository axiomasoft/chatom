<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Enums\ForumProjection;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Members\Models\ChannelMember;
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
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Telemetry\Enums\ProjectionCode;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Composition\PollStateFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function recoveryScope(Projection $projection, string $space, string $id, ?string $digest = null): RepairScope
{
    return new RepairScope($space, $projection, [$id], ActorRef::of('operator', 'projection-recovery'), expectedDigest: $digest);
}

/** @return array{ForumChannel, ForumMessage, ForumTopic} */
function recoveryForum(): array
{
    $actor = fakeId('recovery-author');
    $channel = ForumChannel::query()->create(['type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => $actor]);
    ForumMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $actor,
        'channel_role' => 'owner', 'joined_at' => now(), 'notifications' => true]);
    $message = ForumMessage::query()->create(['channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => $actor,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'authoritative post',
        'position' => 1, 'position_source' => 'commit', 'revision' => 1]);
    $topic = ForumTopic::query()->create(['channel_id' => $channel->getKey(), 'slug' => 'recovery-topic',
        'first_message_id' => $message->getKey(), 'forum_mode' => 'flat', 'hot_score' => 12.5, 'top_score' => 3.25,
        'hot_rank_key' => ForumRankKey::zero(), 'top_rank_key' => ForumRankKey::zero()]);

    return [$channel, $message, $topic];
}

/** Ignore audit intents: repair itself is audited, but it must never stage another business effect. */
function recoveryEffects(): array
{
    $result = [];
    foreach (['chatom', 'chatom_forum'] as $prefix) {
        foreach (['outbox', 'outbox_deliveries'] as $logical) {
            $query = DB::table($prefix.'_'.$logical)->orderBy('id');

            if ($logical === 'outbox_deliveries') {
                $query->where('consumer_key', '!=', 'core.audit');
            }
            $result[$prefix.'.'.$logical] = $query->get()->all();
        }
    }

    return $result;
}

/** Assert drift before repair, exact semantic output afterwards and stable repeated application. */
function recoverExactly(Projection $projection, string $space, string $id, Closure $snapshot, mixed $expected, array &$observed = []): void
{
    Http::preventStrayRequests();
    $repair = app(RepairService::class);
    $effects = recoveryEffects();
    $preview = $repair->dryRun(recoveryScope($projection, $space, $id));
    expect($preview->drifted)->toBe(1);
    $scope = recoveryScope($projection, $space, $id, $preview->digest);
    $first = $repair->apply($scope)->outcome;
    $afterFirst = json_encode($snapshot(), JSON_THROW_ON_ERROR) === json_encode($expected, JSON_THROW_ON_ERROR);
    $driftAfter = $repair->dryRun(recoveryScope($projection, $space, $id))->drifted;
    expect($first)->toBe(RepairOutcome::Applied)
        ->and($snapshot())->toEqual($expected)
        ->and($driftAfter)->toBe(0);
    $second = $repair->apply($scope)->outcome;
    $afterSecond = json_encode($snapshot(), JSON_THROW_ON_ERROR) === json_encode($expected, JSON_THROW_ON_ERROR);
    $effectsUnchanged = json_encode(recoveryEffects(), JSON_THROW_ON_ERROR) === json_encode($effects, JSON_THROW_ON_ERROR);
    $observed[] = ['projection' => $projection->name, 'space' => $space, 'drifted_before' => $preview->drifted, 'first_apply' => $first->value,
        'snapshot_matches_after_first' => $afterFirst, 'drifted_after' => $driftAfter, 'second_apply' => $second->value,
        'snapshot_matches_after_second' => $afterSecond, 'effects_unchanged' => $effectsUnchanged];
    expect($second)->toBe(RepairOutcome::Applied)
        ->and($snapshot())->toEqual($expected)
        ->and(recoveryEffects())->toEqual($effects);
}

it('detects every corrupted vote statistic even when the net score is unchanged', function (): void {
    $proofObservations = [];
    [, $message] = recoveryForum();
    ForumMessageVote::query()->create(['message_id' => $message->getKey(), 'member_type' => 'user',
        'member_id' => fakeId('recovery-voter'), 'vote' => ForumMessageVote::UP]);
    $repair = app(RepairService::class);
    $scope = recoveryScope(ForumProjection::Vote, 'forum', (string) $message->getKey());
    $repair->apply(recoveryScope(ForumProjection::Vote, 'forum', (string) $message->getKey(), $repair->dryRun($scope)->digest));
    $stat = ForumMessageVoteStat::query()->findOrFail($message->getKey());
    $expected = $stat->only(['up_count', 'down_count', 'score', 'wilson', 'last_vote_at']);
    $ballots = ForumMessageVote::query()->get()->toArray();
    // Net score stays +1; checking only score used to miss all this damage.
    foreach ([['up_count' => 8, 'down_count' => 7], ['wilson' => $expected['wilson'] + 0.0000000001], ['last_vote_at' => null]] as $corruption) {
        $stat->forceFill($corruption)->save();
        recoverExactly(ForumProjection::Vote, 'forum', (string) $message->getKey(),
            fn () => $stat->fresh()->only(array_keys($expected)), $expected, $proofObservations);
        $stat->refresh();
    }
    expect(ForumMessageVote::query()->get()->toArray())->toBe($ballots);
    $stat->delete();
    recoverExactly(ForumProjection::Vote, 'forum', (string) $message->getKey(),
        fn () => ForumMessageVoteStat::query()->findOrFail($message->getKey())->only(array_keys($expected)), $expected, $proofObservations);
    ConformanceProofControl::verify('tests/Integration/Schema/ProjectionRecoveryTest.php::detects every corrupted vote statistic even when the net score is unchanged', 'projection-recovery/v1', [
        'recoveries' => $proofObservations, 'ballots_unchanged' => ForumMessageVote::query()->get()->toArray() === $ballots,
        'outcome' => array_filter($proofObservations, static fn (array $row): bool => $row['drifted_before'] !== 1) === [] ? 'rejected' : 'accepted',
        'diagnostic' => implode("\n", array_map(static fn (array $row): string => $row['projection'].' drifted='.$row['drifted_before'], $proofObservations)),
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('compares Wilson scores independently of the PHP precision used to persist them', function (int $writerPrecision, int $readerPrecision): void {
    [, $message] = recoveryForum();
    ForumMessageVote::query()->create(['message_id' => $message->getKey(), 'member_type' => 'user',
        'member_id' => fakeId('precision-voter'), 'vote' => ForumMessageVote::UP]);
    $repair = app(RepairService::class);
    $id = (string) $message->getKey();
    $scope = recoveryScope(ForumProjection::Vote, 'forum', $id);
    $original = ini_get('precision');

    try {
        ini_set('precision', (string) $writerPrecision);
        expect($repair->apply(recoveryScope(ForumProjection::Vote, 'forum', $id, $repair->dryRun($scope)->digest))->outcome)->toBe(RepairOutcome::Applied);
        ini_set('precision', (string) $readerPrecision);
        expect($repair->dryRun($scope)->drifted)->toBe(0);
        $stat = ForumMessageVoteStat::query()->findOrFail($id);
        $stat->forceFill(['wilson' => $stat->wilson + 1.0e-10])->save();
        expect($repair->dryRun($scope)->drifted)->toBe(1);
    } finally {
        ini_set('precision', $original);
    }
})->with([[14, 17], [17, 14]]);

it('reconstructs all search document fields after corruption and deletion without changing the post', function (): void {
    $proofObservations = [];
    [$channel, $message] = recoveryForum();
    $repair = app(RepairService::class);
    $id = (string) $message->getKey();
    $preview = $repair->dryRun(recoveryScope(ForumProjection::Search, 'forum', $id));
    $repair->apply(recoveryScope(ForumProjection::Search, 'forum', $id, $preview->digest));
    $doc = ForumSearchDocument::query()->findOrFail($id);
    $expected = $doc->getAttributes();
    $authoritative = $message->fresh()->getAttributes();
    $doc->forceFill(['author_id' => fakeId('wrong-search-author')])->save();
    recoverExactly(ForumProjection::Search, 'forum', $id, fn () => $doc->fresh()->getAttributes(), $expected, $proofObservations);
    $doc->delete();
    recoverExactly(ForumProjection::Search, 'forum', $id, fn () => ForumSearchDocument::query()->findOrFail($id)->getAttributes(), $expected, $proofObservations);
    expect($message->fresh()->getAttributes())->toBe($authoritative)
        ->and((string) ForumSearchDocument::query()->findOrFail($id)->channel_id)->toBe((string) $channel->getKey());
    ConformanceProofControl::verify('tests/Integration/Schema/ProjectionRecoveryTest.php::reconstructs all search document fields after corruption and deletion without changing the post', 'projection-recovery/v1', [
        'recoveries' => $proofObservations, 'post_unchanged' => $message->fresh()->getAttributes() === $authoritative,
        'document_channel_matches' => (string) ForumSearchDocument::query()->findOrFail($id)->channel_id === (string) $channel->getKey(),
        'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('rebuilds core projections exactly and repeatedly while retaining authoritative rows and effects', function (string $damage): void {
    $proofObservations = [];
    $actor = fakeId('recovery-member');
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $actor, 'member_count' => 1]);
    $member = ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $actor,
        'channel_role' => 'owner', 'joined_at' => now(), 'last_read_position' => 1]);
    $root = Message::query()->create(['channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => $actor,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'root', 'position' => 1, 'position_source' => 'commit', 'revision' => 1]);
    $reply = Message::query()->create(['channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => $actor,
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'reply', 'position' => 2, 'position_source' => 'commit',
        'revision' => 1, 'parent_id' => $root->getKey(), 'thread_root_id' => $root->getKey()]);
    DB::table('chatom_reactions')->insert(['id' => fakeId('recovery-reaction'), 'message_id' => $reply->getKey(),
        'actor_type' => 'user', 'actor_id' => $actor, 'emoji' => 'x', 'created_at' => now()]);
    $memberBefore = $member->fresh()->getAttributes();
    $rootBefore = $root->fresh()->getAttributes();
    $replyBefore = $reply->fresh()->only(['body', 'content', 'sender_type', 'sender_id', 'revision', 'position', 'parent_id']);
    $broken = $damage === 'deleted' ? null : 'corrupt';
    DB::table('chatom_channels')->where('id', $channel->getKey())->update(['member_count' => $damage === 'deleted' ? 0 : 99,
        'last_message_id' => null, 'last_message_at' => null]);
    DB::table('chatom_messages')->where('id', $reply->getKey())->update(['reaction_summary' => $broken === null ? null : '{"bogus":99}',
        'thread_root_id' => $broken === null ? null : $reply->getKey()]);
    recoverExactly(ProjectionCode::MemberCount, 'default', (string) $channel->getKey(), fn () => (int) $channel->fresh()->member_count, 1, $proofObservations);
    recoverExactly(ProjectionCode::Activity, 'default', (string) $channel->getKey(),
        fn () => $channel->fresh()->only(['last_message_id', 'last_message_at']),
        ['last_message_id' => (string) $reply->getKey(), 'last_message_at' => $reply->created_at], $proofObservations);
    recoverExactly(ProjectionCode::Reaction, 'default', (string) $reply->getKey(), fn () => $reply->fresh()->reaction_summary, ['x' => 1], $proofObservations);
    recoverExactly(ProjectionCode::ThreadRoot, 'default', (string) $reply->getKey(), fn () => (string) $reply->fresh()->thread_root_id, (string) $root->getKey(), $proofObservations);
    $repair = app(RepairService::class);
    $scope = recoveryScope(ProjectionCode::PublicRead, 'default', (string) $channel->getKey());
    $digest = $repair->dryRun($scope)->digest;
    $publicRead = [];
    foreach (range(1, 2) as $_) {
        $applied = $repair->apply(recoveryScope(ProjectionCode::PublicRead, 'default', (string) $channel->getKey(), $digest))->outcome;
        $publicRead[] = $applied->value;
        expect($applied)->toBe(RepairOutcome::Applied);
    }
    expect($member->fresh()->getAttributes())->toBe($memberBefore)
        ->and($root->fresh()->getAttributes())->toBe($rootBefore)
        ->and($reply->fresh()->only(['body', 'content', 'sender_type', 'sender_id', 'revision', 'position', 'parent_id']))
        ->toBe($replyBefore);
    ConformanceProofControl::verify('tests/Integration/Schema/ProjectionRecoveryTest.php::rebuilds core projections exactly and repeatedly while retaining authoritative rows and effects', 'projection-recovery/v1', [
        'recoveries' => $proofObservations, 'public_read_applies' => $publicRead,
        'authoritative_unchanged' => ['member' => $member->fresh()->getAttributes() === $memberBefore, 'root' => $root->fresh()->getAttributes() === $rootBefore,
            'reply' => $reply->fresh()->only(['body', 'content', 'sender_type', 'sender_id', 'revision', 'position', 'parent_id']) === $replyBefore],
        'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
})->with(['corrupted', 'deleted']);

it('refuses to regenerate authoritative position revision receipt and attempt identities', function (ProjectionCode $projection): void {
    $id = fakeId('authoritative-row');
    $before = recoveryEffects();
    $repair = app(RepairService::class);
    $preview = $repair->dryRun(recoveryScope($projection, 'default', $id));
    $result = $repair->apply(recoveryScope($projection, 'default', $id, $preview->digest));
    expect($result->outcome)->toBe(RepairOutcome::Refused)->and($result->reason)->toBe('verify_only')
        ->and(recoveryEffects())->toEqual($before);
})->with([ProjectionCode::Position, ProjectionCode::Revision, ProjectionCode::Receipt, ProjectionCode::Attempt]);

it('rebuilds rank keys and poll tallies repeatedly without altering their authoritative choices', function (): void {
    [$channel, $message, $topic] = recoveryForum();
    recoverExactly(ForumProjection::Rank, 'forum', (string) $channel->getKey(), fn () => $topic->fresh()->only(['hot_rank_key', 'top_rank_key']),
        ['hot_rank_key' => ForumRankKey::fromFloat(12.5), 'top_rank_key' => ForumRankKey::fromFloat(3.25)]);
    expect($topic->fresh()->hot_score)->toBe(12.5)->and($topic->fresh()->top_score)->toBe(3.25);
    $core = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => fakeId('poll-owner')]);
    $post = Message::query()->create(['channel_id' => $core->getKey(), 'sender_type' => 'user', 'sender_id' => fakeId('poll-owner'),
        'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'poll']);
    $poll = PollExtension::query()->create(['message_id' => $post->getKey(), 'instance_id' => 'recovery-poll', 'version' => 1,
        'data' => ['tallies' => ['A' => 99, 'B' => 5], 'totalVotes' => 104, 'closed' => true]]);
    PollVote::query()->create(['poll_instance_id' => $poll->getKey(), 'actor_type' => 'user', 'actor_id' => fakeId('poll-voter'), 'option_id' => 'A']);
    $ballots = PollVote::query()->get()->toArray();
    recoverExactly(PollProjection::Tally, 'default', (string) $poll->getKey(), fn () => $poll->fresh()->data,
        ['tallies' => ['A' => 1, 'B' => 0], 'totalVotes' => 1, 'closed' => true]);
    expect(PollVote::query()->get()->toArray())->toBe($ballots)->and($message->fresh()->body)->toBe('authoritative post');
    ConformanceProofControl::verify('tests/Integration/Schema/ProjectionRecoveryTest.php::rebuilds rank keys and poll tallies repeatedly without altering their authoritative choices', 'projection-recovery-twin/v1', ['poll' => CanonicalJson::of($poll->fresh()->data), 'hot_rank_key' => $topic->fresh()->hot_rank_key, 'top_rank_key' => $topic->fresh()->top_rank_key, 'ballots_unchanged' => PollVote::query()->get()->toArray() === $ballots, 'body' => $message->fresh()->body, 'outcome' => 'accepted', 'diagnostic' => '']);
});

it('restores deleted zero-vote option tallies from the authoritative document and removes invented projection keys', function (): void {
    $message = PollStateFixture::message();
    PollStateFixture::act($message, ['A'], 'recovery-vote');
    $poll = PollExtension::query()->where('message_id', $message->id->value)->firstOrFail();
    $expected = ['tallies' => ['A' => 1, 'B' => 0], 'totalVotes' => 1, 'closed' => true];
    $ballots = PollVote::query()->get()->toArray();
    foreach ([['closed' => true], ['closed' => true, 'tallies' => ['A' => 99, 'invented' => 7], 'totalVotes' => 106]] as $damage) {
        $poll->forceFill(['data' => $damage])->save();
        recoverExactly(PollProjection::Tally, 'default', (string) $poll->getKey(), fn () => $poll->fresh()->data, $expected);
    }
    expect(PollVote::query()->get()->toArray())->toBe($ballots);
    ConformanceProofControl::verify('tests/Integration/Schema/ProjectionRecoveryTest.php::restores deleted zero-vote option tallies from the authoritative document and removes invented projection keys', 'poll-projection-recovery/v1', ['restored' => CanonicalJson::of($poll->fresh()->data), 'ballots_unchanged' => PollVote::query()->get()->toArray() === $ballots, 'outcome' => 'rejected', 'diagnostic' => 'invented projection keys removed']);
});

it('ignores orphan ballots after a poll option edit and agrees with the next production vote', function (): void {
    $message = PollStateFixture::message();
    PollStateFixture::act($message, ['B'], 'before-option-edit');
    $row = Message::query()->findOrFail($message->id->value);
    $document = PollStateFixture::document()->toArray();
    $document['content'][0]['attrs']['data']['options'] = [['id' => 'A', 'label' => 'Apple'], ['id' => 'C', 'label' => 'Cherry']];
    $row->forceFill(['content' => $document])->save();
    $poll = PollExtension::query()->where('message_id', $message->id->value)->firstOrFail();
    $ballots = PollVote::query()->get()->toArray();
    recoverExactly(PollProjection::Tally, 'default', (string) $poll->getKey(), fn () => $poll->fresh()->data,
        ['tallies' => ['A' => 0, 'C' => 0], 'totalVotes' => 0]);
    expect(PollVote::query()->get()->toArray())->toBe($ballots)
        ->and($row->fresh()->content)->toBeSameJson($document);
    PollStateFixture::act($message, ['A'], 'after-option-edit', PollStateFixture::B);
    expect($poll->fresh()->data)->toBeSameJson(['tallies' => ['A' => 1, 'C' => 0], 'totalVotes' => 1])
        ->and(PollVote::query()->count())->toBe(2)
        ->and(app(RepairService::class)->dryRun(recoveryScope(PollProjection::Tally, 'default', (string) $poll->getKey()))->drifted)->toBe(0);
});
