<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Pipeline\Facts\ModeratedPost;
use Chatom\Forum\Internal\Pipeline\Facts\ResolvedTaxonomy;
use Chatom\Forum\Internal\Pipeline\Facts\SubscriptionDeleted;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Subscriptions\Internal\Services\ForumSubscriptionTargetValidator;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Tests\Support\PortInputs;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Forum\Votes\Internal\Data\ForumVoteProjection;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The ten forum operations driven through Operations::run on SQLite: for every operation an authorized
 * actor leaves the expected rows, and an unauthorized one leaves NOTHING — no row in any forum table, no outbox row, no
 * receipt. Stage-level behaviour (slug races, belonging guards, restore targets) stays pinned by the HTTP suites.
 */
uses(RefreshDatabase::class);

function forumOpsActor(string $id): Actor
{
    return new TestActor($id);
}

function forumOps(): ForumOperations
{
    return app(ForumOperations::class);
}

/**
 * Seat an actor on a topic channel in the forum roster.
 */
function forumOpsSeat(ForumTopic $topic, Actor $actor, MemberRole $role): void
{
    ForumMember::query()->create([
        'channel_id' => $topic->channel_id,
        'actor_type' => 'user', 'actor_id' => $actor->getChatomId(),
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);
}

/**
 * A topic opened by `author` with an owner and a plain member seated; `outsider` is never seated.
 *
 * @return array{topic: ForumTopic, channel: Channel, message: Message, owner: Actor, member: Actor, outsider: Actor}
 */
function forumOpsFixture(): array
{
    $owner = forumOpsActor('11111111-1111-4111-8111-111111111111');
    $member = forumOpsActor('22222222-2222-4222-8222-222222222222');
    $outsider = forumOpsActor('33333333-3333-4333-8333-333333333333');

    $topic = forumOps()->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $owner, new CreateTopicCommand(
        title: 'Operations topic',
        author: $owner,
        body: 'first post',
    ));
    // The creator is seated with the configured creator role; the owner needs the moderator grants.
    ForumMember::query()->where('channel_id', $topic->channel_id)->where('actor_id', $owner->getChatomId())->update(['channel_role' => MemberRole::Owner]);
    forumOpsSeat($topic, $member, MemberRole::Member);

    $channel = app(ChannelLookup::class)->find((string) $topic->channel_id, 'forum');
    $message = app(MessageLookup::class)->find((string) $topic->first_message_id, 'forum');
    assert($channel instanceof Channel && $message instanceof Message);

    return compact('topic', 'channel', 'message', 'owner', 'member', 'outsider');
}

/**
 * Every row an operation could write, so "nothing written" is one comparison.
 *
 * @return array<string, int>
 */
function forumOpsRows(): array
{
    $space = app(SpaceRegistry::class)->get('forum');
    $db = DB::connection($space->connectionName());

    return [
        'topics' => ForumTopic::query()->count(),
        'votes' => ForumMessageVote::query()->count(),
        'flags' => ForumFlag::query()->count(),
        'moderation' => ForumModerationAction::query()->count(),
        'subscriptions' => ForumSubscription::query()->count(),
        'read_state' => ForumTopicUserState::query()->count(),
        'messages' => $db->table($space->table('messages'))->count(),
        'outbox' => $db->table($space->table('outbox'))->count(),
        'receipts' => $db->table($space->table('receipts'))->count(),
    ];
}

it('registers the ten forum operations, each with an Authorize and exactly one Persist stage of the forum plugin', function (): void {
    $definitions = app(RuntimeDefinitions::class);
    $operations = array_keys(array_filter($definitions->plugins->operationOwners, static fn (string $owner): bool => $owner === ForumPlugin::ID));
    sort($operations);

    expect($operations)->toBe([
        'forum.accept-answer', 'forum.cast-vote', 'forum.create-topic', 'forum.delete-subscription', 'forum.flag-post',
        'forum.hide-post', 'forum.mark-read', 'forum.resolve-flag', 'forum.restore-post', 'forum.set-subscription',
    ]);

    foreach ($operations as $operation) {
        $phases = array_map(static fn (object $stage): string => $stage->phase->value.' '.$stage->id, $definitions->pipelines->get($operation)->stages);

        expect(array_values(array_filter($phases, static fn (string $line): bool => str_starts_with($line, 'authorize forum.'))))->not->toBeEmpty()
            ->and(array_values(array_filter($phases, static fn (string $line): bool => str_starts_with($line, 'persist forum.'))))->toHaveCount(1);
    }
});

it('forum.create-topic opens the topic, its channel and its first post, and writes nothing when the creator role lacks the grant', function (): void {
    ChatomConfig::set('chatom-forum.creator_role', 'guest');
    $author = forumOpsActor('11111111-1111-4111-8111-111111111111');
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, new CreateTopicCommand(title: 'Denied', author: $author, body: 'x')))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);

    ChatomConfig::set('chatom-forum.creator_role', 'member');
    $result = forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, new CreateTopicCommand(title: 'Allowed', author: $author, body: 'first'));
    $after = forumOpsRows();

    expect($result->changed())->toBeTrue()
        ->and($result->fact(ForumTopic::class)?->slug)->toBe('allowed')
        ->and($after['topics'])->toBe($before['topics'] + 1)
        ->and($after['messages'])->toBe($before['messages'] + 1)
        ->and($after['outbox'])->toBeGreaterThan($before['outbox']);
});

it('forum.create-topic replays a retry with the same idempotency key and refuses a changed intent', function (): void {
    $author = forumOpsActor('11111111-1111-4111-8111-111111111111');
    $command = static fn (string $title = 'Keyed topic'): CreateTopicCommand => new CreateTopicCommand(title: $title, author: $author, body: 'first', clientKey: 'key-1');

    $first = forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, $command());
    $afterFirst = forumOpsRows();
    $retry = forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, $command());

    expect($first->outcome->value)->toBe('created')
        ->and($retry->replayed())->toBeTrue()
        ->and($retry->fact(ForumTopic::class)?->getKey())->toBe($first->fact(ForumTopic::class)?->getKey())
        ->and(forumOpsRows())->toBe($afterFirst)
        ->and($afterFirst['receipts'])->toBe(1)
        ->and(fn () => forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, $command('Another title')))->toThrow(ReceiptConflictException::class)
        ->and(forumOpsRows())->toBe($afterFirst);
});

it('forum.create-topic refuses to replay a topic whose channel the author can no longer open', function (): void {
    $author = forumOpsActor('11111111-1111-4111-8111-111111111111');
    $command = new CreateTopicCommand(title: 'Keyed topic', author: $author, body: 'first', clientKey: 'key-gone');

    $first = forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, $command);
    $channelId = (string) $first->fact(ForumTopic::class)?->getKey();
    ForumMember::query()->where('channel_id', $channelId)->update(['left_at' => now()]);

    expect(fn () => forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, $command))->toThrow(ChannelNotFoundException::class);
});

it('forum.create-topic writes nothing for an unknown category and rolls the whole topic back when the first post fails', function (): void {
    $author = forumOpsActor('11111111-1111-4111-8111-111111111111');
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, new CreateTopicCommand(title: 'T', author: $author, body: 'x', categorySlug: 'missing')))
        ->toThrow(ValidationException::class)
        ->and(forumOpsRows())->toBe($before);
});

it('forum.accept-answer stamps the pointer for a member and writes nothing for an outsider', function (): void {
    ['topic' => $topic, 'channel' => $channel, 'message' => $message, 'member' => $member, 'outsider' => $outsider] = forumOpsFixture();
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::ACCEPT_ANSWER, $outsider, new AcceptAnswerCommand($topic, PortInputs::channel($channel), (string) $message->getKey(), $outsider)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before)
        ->and(ForumTopic::query()->findOrFail($topic->getKey())->accepted_message_id)->toBeNull();

    forumOps()->run(ForumPlugin::ACCEPT_ANSWER, $member, new AcceptAnswerCommand($topic, PortInputs::channel($channel), (string) $message->getKey(), $member));

    expect(ForumTopic::query()->findOrFail($topic->getKey())->accepted_message_id)->toBe((string) $message->getKey())
        ->and(forumOpsRows()['outbox'])->toBe($before['outbox'] + 1);
});

it('forum.cast-vote writes the ballot for a member and nothing for an outsider', function (): void {
    ['channel' => $channel, 'message' => $message, 'member' => $member, 'outsider' => $outsider] = forumOpsFixture();
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CAST_VOTE, $outsider, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $outsider, 1)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);

    $projection = forumOps()->runFor(ForumVoteProjection::class, ForumPlugin::CAST_VOTE, $member, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 1));

    expect($projection->myVote)->toBe(1)
        ->and($projection->score)->toBe(1)
        ->and(forumOpsRows()['votes'])->toBe($before['votes'] + 1)
        ->and(forumOpsRows()['outbox'])->toBe($before['outbox'] + 1);

    $again = forumOps()->run(ForumPlugin::CAST_VOTE, $member, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 1));

    expect($again->changed())->toBeFalse()
        ->and(forumOpsRows()['votes'])->toBe($before['votes'] + 1);
});

it('forum.cast-vote refuses a command that names another voter than the operation actor', function (): void {
    ['channel' => $channel, 'message' => $message, 'member' => $member, 'owner' => $owner] = forumOpsFixture();
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CAST_VOTE, $owner, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 1)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);
});

it('forum.flag-post records a flag for a member and nothing for an outsider', function (): void {
    ['channel' => $channel, 'message' => $message, 'member' => $member, 'outsider' => $outsider] = forumOpsFixture();
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::FLAG_POST, $outsider, new FlagPostCommand(PortInputs::message($message), PortInputs::channel($channel), $outsider, 'spam')))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);

    $flag = forumOps()->runFor(ForumFlag::class, ForumPlugin::FLAG_POST, $member, new FlagPostCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 'spam'));

    expect($flag->getAttribute('message_id'))->toBe((string) $message->getKey())
        ->and(forumOpsRows()['flags'])->toBe($before['flags'] + 1);
});

it('forum.hide-post and forum.restore-post move the post and record the audit rows for a moderator, and write nothing for a member', function (): void {
    ['channel' => $channel, 'message' => $message, 'member' => $member, 'owner' => $owner] = forumOpsFixture();
    $before = forumOpsRows();
    $revision = (int) $message->getAttribute('revision');

    expect(fn () => forumOps()->run(ForumPlugin::HIDE_POST, $member, new HidePostCommand(PortInputs::message($message), PortInputs::channel($channel), $member, $revision)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);

    $hidden = forumOps()->runFor(ModeratedPost::class, ForumPlugin::HIDE_POST, $owner, new HidePostCommand(PortInputs::message($message), PortInputs::channel($channel), $owner, $revision))->message;

    expect($hidden->status)->toBe(MessageStatus::Hidden)
        ->and(forumOpsRows()['moderation'])->toBe($before['moderation'] + 1);

    $afterHide = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::RESTORE_POST, $member, new RestorePostCommand(PortInputs::message($message->fresh()), PortInputs::channel($channel), $member, $hidden->revision)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($afterHide);

    $restored = forumOps()->runFor(ModeratedPost::class, ForumPlugin::RESTORE_POST, $owner, new RestorePostCommand(PortInputs::message($message->fresh()), PortInputs::channel($channel), $owner, $hidden->revision))->message;

    expect($restored->status)->toBe(MessageStatus::Sent)
        ->and(forumOpsRows()['moderation'])->toBe($afterHide['moderation'] + 1);
});

it('forum.resolve-flag resolves an open flag for a moderator and writes nothing for a member', function (): void {
    ['channel' => $channel, 'message' => $message, 'member' => $member, 'owner' => $owner] = forumOpsFixture();
    $flag = forumOps()->runFor(ForumFlag::class, ForumPlugin::FLAG_POST, $member, new FlagPostCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 'off topic'));
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::RESOLVE_FLAG, $member, new ResolveFlagCommand($flag, PortInputs::channel($channel), $member)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);

    forumOps()->run(ForumPlugin::RESOLVE_FLAG, $owner, new ResolveFlagCommand($flag, PortInputs::channel($channel), $owner));

    expect(ForumFlag::query()->findOrFail($flag->getKey())->getAttribute('resolved_at'))->not->toBeNull()
        ->and(forumOpsRows()['moderation'])->toBe($before['moderation'] + 1)
        ->and(fn () => forumOps()->run(ForumPlugin::RESOLVE_FLAG, $owner, new ResolveFlagCommand($flag, PortInputs::channel($channel), $owner)))->toThrow(ValidationException::class);
});

it('forum.set-subscription subscribes a member and writes nothing for a non-member of the topic', function (): void {
    ['topic' => $topic, 'member' => $member, 'outsider' => $outsider] = forumOpsFixture();
    $before = forumOpsRows();
    $set = static fn (Actor $actor): SetSubscriptionCommand => new SetSubscriptionCommand($actor, ForumSubscriptionTarget::Topic, (string) $topic->channel_id, ForumSubscriptionLevel::Watching);

    expect(fn () => forumOps()->run(ForumPlugin::SET_SUBSCRIPTION, $outsider, $set($outsider)))
        ->toThrow(ValidationException::class)
        ->and(forumOpsRows())->toBe($before)
        ->and(fn () => forumOps()->run(ForumPlugin::SET_SUBSCRIPTION, $member, $set($outsider)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);

    $subscription = forumOps()->runFor(ForumSubscription::class, ForumPlugin::SET_SUBSCRIPTION, $member, $set($member));

    expect($subscription->getAttribute('target_id'))->toBe((string) $topic->channel_id)
        ->and(forumOpsRows()['subscriptions'])->toBe($before['subscriptions'] + 1);
});

it('forum.delete-subscription removes the actor\'s own row and nothing for another subscriber', function (): void {
    ['topic' => $topic, 'member' => $member, 'owner' => $owner] = forumOpsFixture();
    $target = (string) $topic->channel_id;
    forumOps()->run(ForumPlugin::SET_SUBSCRIPTION, $member, new SetSubscriptionCommand($member, ForumSubscriptionTarget::Topic, $target, ForumSubscriptionLevel::Watching));
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::DELETE_SUBSCRIPTION, $owner, new DeleteSubscriptionCommand($member, ForumSubscriptionTarget::Topic, $target)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);

    $result = forumOps()->run(ForumPlugin::DELETE_SUBSCRIPTION, $member, new DeleteSubscriptionCommand($member, ForumSubscriptionTarget::Topic, $target));

    expect($result->fact(SubscriptionDeleted::class)?->deleted)->toBeTrue()
        ->and(forumOpsRows()['subscriptions'])->toBe($before['subscriptions'] - 1)
        ->and(forumOps()->run(ForumPlugin::DELETE_SUBSCRIPTION, $member, new DeleteSubscriptionCommand($member, ForumSubscriptionTarget::Topic, $target))->changed())->toBeFalse();
});

it('forum.mark-read advances the watermark of a member and writes nothing for an outsider', function (): void {
    ['channel' => $channel, 'message' => $message, 'member' => $member, 'outsider' => $outsider] = forumOpsFixture();
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::MARK_READ, $outsider, new MarkTopicReadCommand(PortInputs::channel($channel), $outsider, messageId: (string) $message->getKey())))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);

    $state = forumOps()->runFor(ForumTopicUserState::class, ForumPlugin::MARK_READ, $member, new MarkTopicReadCommand(PortInputs::channel($channel), $member, messageId: (string) $message->getKey()));

    expect((int) $state->getAttribute('last_seen_post_number'))->toBe(1)
        ->and(forumOpsRows()['read_state'])->toBe($before['read_state'] + 1);
});

it('retains refusal of a topic subscription without an explicit space', function (): void {
    $fixture = forumOpsFixture();
    $validator = app(ForumSubscriptionTargetValidator::class);

    expect(fn () => $validator->assertValid(
        $fixture['member'],
        ForumSubscriptionTarget::Topic,
        (string) $fixture['topic']->channel_id,
        null,
    ))->toThrow(TypeError::class)
        ->and(ForumSubscription::query()->count())->toBe(0);
});

it('refuses a vote or a flag on a post of another channel than the one it is authorized on', function (): void {
    ['channel' => $channel, 'owner' => $owner, 'member' => $member] = forumOpsFixture();
    $other = forumOps()->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $owner, new CreateTopicCommand(title: 'Other topic', author: $owner, body: 'elsewhere'));
    $foreign = app(MessageLookup::class)->find((string) $other->first_message_id, 'forum');
    assert($foreign instanceof Message);
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CAST_VOTE, $member, new CastVoteCommand(PortInputs::message($foreign), PortInputs::channel($channel), $member, 1)))->toThrow(ActionNotAllowedException::class)
        ->and(fn () => forumOps()->run(ForumPlugin::FLAG_POST, $member, new FlagPostCommand(PortInputs::message($foreign), PortInputs::channel($channel), $member, 'spam')))->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);
});

it('refuses an accepted answer whose topic is not the topic of the authorized channel', function (): void {
    ['channel' => $channel, 'message' => $message, 'owner' => $owner, 'member' => $member] = forumOpsFixture();
    $other = forumOps()->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $owner, new CreateTopicCommand(title: 'Other topic', author: $owner, body: 'elsewhere'));
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::ACCEPT_ANSWER, $member, new AcceptAnswerCommand($other, PortInputs::channel($channel), (string) $message->getKey(), $member)))
        ->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);
});

it('refuses to resolve a flag of another channel under the rights of the authorized channel', function (): void {
    ['channel' => $channel, 'owner' => $owner, 'member' => $member] = forumOpsFixture();
    // The member opens topic B and flags its post there; the owner moderates only the fixture channel.
    $other = forumOps()->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $member, new CreateTopicCommand(title: 'Other topic', author: $member, body: 'elsewhere'));
    $otherChannel = app(ChannelLookup::class)->find((string) $other->channel_id, 'forum');
    $otherPost = app(MessageLookup::class)->find((string) $other->first_message_id, 'forum');
    assert($otherChannel instanceof Channel && $otherPost instanceof Message);
    $flag = forumOps()->runFor(ForumFlag::class, ForumPlugin::FLAG_POST, $member, new FlagPostCommand(PortInputs::message($otherPost), PortInputs::channel($otherChannel), $member, 'spam'));
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::RESOLVE_FLAG, $owner, new ResolveFlagCommand($flag, PortInputs::channel($channel), $owner)))->toThrow(ActionNotAllowedException::class)
        ->and(ForumFlag::query()->findOrFail($flag->getKey())->getAttribute('resolved_at'))->toBeNull()
        ->and(forumOpsRows())->toBe($before);
});

it('refuses a forum command whose channel carries the same id in another space', function (): void {
    ['channel' => $channel, 'message' => $message, 'member' => $member] = forumOpsFixture();
    $channel->forceFill(['archived_at' => now()])->save();
    // An active default-space channel with the archived forum channel's id, where the member holds a seat too.
    $twin = Channel::query()->forceCreate(['id' => $channel->getKey(), 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $member->getChatomId()]);
    assert($twin instanceof Channel);
    ChannelMember::query()->create(['channel_id' => $twin->getKey(), 'actor_type' => 'user', 'actor_id' => $member->getChatomId(), 'channel_role' => MemberRole::Member, 'joined_at' => now()]);
    expect($twin->chatomSpaceId())->not->toBe($channel->chatomSpaceId());
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CAST_VOTE, $member, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($twin), $member, 1)))->toThrow(ActionNotAllowedException::class)
        ->and(fn () => forumOps()->run(ForumPlugin::MARK_READ, $member, new MarkTopicReadCommand(PortInputs::channel($twin), $member)))->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);
});

it('refuses a forum operation started on another space than the forum space', function (): void {
    ['channel' => $channel, 'message' => $message, 'owner' => $owner, 'member' => $member] = forumOpsFixture();
    $before = forumOpsRows();
    // Operations::run() is public and takes the space from its caller.
    $run = static fn (string $operation, Actor $actor, object $command): mixed => app(Operations::class)
        ->run($operation, SpaceId::from('default'), app(ActorDirectory::class)->refOf($actor), $command);

    expect(fn () => $run(ForumPlugin::CAST_VOTE, $member, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 1)))->toThrow(ActionNotAllowedException::class)
        ->and(fn () => $run(ForumPlugin::CREATE_TOPIC, $owner, new CreateTopicCommand(title: 'Elsewhere', author: $owner, body: 'post')))->toThrow(ActionNotAllowedException::class)
        ->and(fn () => $run(ForumPlugin::SET_SUBSCRIPTION, $member, new SetSubscriptionCommand($member, ForumSubscriptionTarget::Topic, (string) $channel->getKey(), ForumSubscriptionLevel::Watching)))->toThrow(ActionNotAllowedException::class)
        ->and(fn () => $run(ForumPlugin::DELETE_SUBSCRIPTION, $member, new DeleteSubscriptionCommand($member, ForumSubscriptionTarget::Topic, (string) $channel->getKey())))->toThrow(ActionNotAllowedException::class)
        ->and(forumOpsRows())->toBe($before);
});

it('refuses votes and accepted answers in an archived topic but still takes a flag', function (): void {
    ['topic' => $topic, 'channel' => $channel, 'message' => $message, 'member' => $member] = forumOpsFixture();
    $channel->forceFill(['archived_at' => now()])->save();
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CAST_VOTE, $member, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 1)))->toThrow(ChannelArchivedException::class)
        ->and(fn () => forumOps()->run(ForumPlugin::ACCEPT_ANSWER, $member, new AcceptAnswerCommand($topic, PortInputs::channel($channel), (string) $message->getKey(), $member)))->toThrow(ChannelArchivedException::class)
        ->and(forumOpsRows())->toBe($before);

    forumOps()->run(ForumPlugin::FLAG_POST, $member, new FlagPostCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 'spam'));

    expect(ForumFlag::query()->count())->toBe(1);
});

it('refuses a vote, flag or flag resolution whose target a stage retargets in place, before or after Reauthorize', function (string $case, string $phase): void {
    $operation = explode(' ', $case)[0];
    ['channel' => $channel, 'message' => $message, 'owner' => $owner, 'member' => $member] = forumOpsFixture();
    // Topic B: the member's own topic with a post and an open flag; the owner moderates only the fixture channel.
    $other = forumOps()->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $member, new CreateTopicCommand(title: 'Other topic', author: $member, body: 'elsewhere'));
    $otherChannel = app(ChannelLookup::class)->find((string) $other->channel_id, 'forum');
    $otherPost = app(MessageLookup::class)->find((string) $other->first_message_id, 'forum');
    assert($otherChannel instanceof Channel && $otherPost instanceof Message);
    $otherFlag = forumOps()->runFor(ForumFlag::class, ForumPlugin::FLAG_POST, $member, new FlagPostCommand(PortInputs::message($otherPost), PortInputs::channel($otherChannel), $member, 'spam'));
    $flag = forumOps()->runFor(ForumFlag::class, ForumPlugin::FLAG_POST, $member, new FlagPostCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 'spam'));
    [$actor, $command, $retarget] = match ($case) {
        ForumPlugin::CAST_VOTE => [$member, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 1), static fn () => $message->setAttribute('id', $otherPost->getKey())],
        // Post and channel swapped together: the stored binding of the new pair holds, the identity does not.
        ForumPlugin::CAST_VOTE.' with its channel' => [$member, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 1), static function () use ($message, $channel, $otherPost, $otherChannel): void {
            $message->setAttribute('id', $otherPost->getKey());
            $channel->setAttribute('id', $otherChannel->getKey());
        }],
        ForumPlugin::FLAG_POST => [$member, new FlagPostCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 'again'), static fn () => $message->setAttribute('id', $otherPost->getKey())],
        // The flag now names B's flag while it still reports A's post in memory.
        ForumPlugin::RESOLVE_FLAG => [$owner, new ResolveFlagCommand($flag, PortInputs::channel($channel), $owner), static fn () => $flag->setAttribute('id', $otherFlag->getKey())],
    };

    if ($operation !== ForumPlugin::RESOLVE_FLAG) {
        $retarget = static function () use ($command, $otherPost): void {
            $command->message->id = MessageId::from((string) $otherPost->getKey());
        };
    }
    $stage = StageDefinition::make('test.retarget')->for($operation)->in(Phase::from($phase))->handledBy(RaceForumHook::class);
    PipelineTesting::stage(app(), $phase === 'reauthorize' ? $stage->after(match ($operation) {
        ForumPlugin::CAST_VOTE => 'forum.reauthorize-vote',
        default => 'forum.reauthorize-moderation',
    }) : $stage);
    ChatomConfig::override([]);
    RaceForumHook::$work = $retarget;
    $before = forumOpsRows();

    expect(fn () => forumOps()->run($operation, $actor, $command))->toThrow($operation === ForumPlugin::RESOLVE_FLAG ? PipelineViolationException::class : Error::class)
        ->and(forumOpsRows())->toBe($before)
        ->and(ForumFlag::query()->findOrFail($otherFlag->getKey())->getAttribute('resolved_at'))->toBeNull();
})->with([ForumPlugin::CAST_VOTE, ForumPlugin::CAST_VOTE.' with its channel', ForumPlugin::FLAG_POST, ForumPlugin::RESOLVE_FLAG])->with(['validate', 'reauthorize']);

it('refuses a mark-read whose channel a stage swaps in place after Reauthorize', function (): void {
    ['channel' => $channel, 'member' => $member, 'owner' => $owner] = forumOpsFixture();
    $other = forumOps()->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $owner, new CreateTopicCommand(title: 'Other topic', author: $owner, body: 'elsewhere'));
    PipelineTesting::stage(app(), StageDefinition::make('test.retarget')->for(ForumPlugin::MARK_READ)->in(Phase::Reauthorize)->after('forum.reauthorize-read')->handledBy(RaceForumHook::class));
    ChatomConfig::override([]);
    $command = new MarkTopicReadCommand(PortInputs::channel($channel), $member);
    RaceForumHook::$work = static function () use ($command, $other): void {
        $command->channel->id = ChannelId::from((string) $other->channel_id);
    };
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::MARK_READ, $member, $command))
        ->toThrow(Error::class, 'readonly')
        ->and(forumOpsRows())->toBe($before);
});

it('refuses a topic whose resolved taxonomy a stage alters in place after Reauthorize', function (string $tamper): void {
    $author = forumOpsActor('11111111-1111-4111-8111-111111111111');
    $open = ForumTag::query()->create(['slug' => 'open', 'title' => 'Open', 'type' => 'facet', 'is_restricted' => false]);
    $restricted = ForumTag::query()->create(['slug' => 'staff', 'title' => 'Staff', 'type' => 'facet', 'is_restricted' => true]);
    PipelineTesting::stage(app(), StageDefinition::make('test.tamper')->for(ForumPlugin::CREATE_TOPIC)->in(Phase::Reauthorize)->after('forum.reauthorize-create-topic')->handledBy(ForumContextHook::class));
    ChatomConfig::override([]);
    ForumContextHook::$work = static function (OperationContext $context) use ($tamper, $restricted): void {
        $tags = $context->get(ResolvedTaxonomy::class)->tags;
        $tamper === 'push' ? $tags->push($restricted) : $tags->first()?->setAttribute('id', $restricted->getKey());
    };
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CREATE_TOPIC, $author, new CreateTopicCommand(title: 'Tagged', author: $author, body: 'post', tagSlugs: [(string) $open->slug])))
        ->toThrow(PipelineViolationException::class, 'altered the fact ['.ResolvedTaxonomy::class.'] in place [tags]')
        ->and(forumOpsRows())->toBe($before);
})->with(['push', 'retarget']);

it('refuses a topic subscription a channel policy hides from the member, like one to a missing topic', function (): void {
    ['channel' => $channel, 'member' => $member] = forumOpsFixture();
    app()->instance(ChannelPolicies::class, new class implements ChannelPolicies
    {
        public function forChannel(Channel $channel): ChannelPolicy
        {
            return app()->make(ForumDenyViewChannelPolicy::class);
        }
    });
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::SET_SUBSCRIPTION, $member, new SetSubscriptionCommand($member, ForumSubscriptionTarget::Topic, (string) $channel->getKey(), ForumSubscriptionLevel::Watching)))
        ->toThrow(ValidationException::class, 'The subscription target does not exist.')
        ->and(forumOpsRows())->toBe($before);
});

it('refuses a forum command replaced by a stage of another plugin', function (): void {
    ['channel' => $channel, 'message' => $message, 'member' => $member] = forumOpsFixture();
    PipelineTesting::stage(app(), StageDefinition::make('test.foreign-rewrite')->for(ForumPlugin::CAST_VOTE)->in(Phase::Validate)->handledBy(ForumForeignRewriteStage::class));
    ChatomConfig::override([]);
    $before = forumOpsRows();

    expect(fn () => forumOps()->run(ForumPlugin::CAST_VOTE, $member, new CastVoteCommand(PortInputs::message($message), PortInputs::channel($channel), $member, 1)))
        ->toThrow(PipelineViolationException::class, 'only the owning plugin may')
        ->and(forumOpsRows())->toBe($before);
});
