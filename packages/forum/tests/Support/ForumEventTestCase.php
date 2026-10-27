<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Tests\TestCase;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseMigrations;

abstract class ForumEventTestCase extends TestCase
{
    use DatabaseMigrations;

    protected TestActor $owner;

    protected TestActor $member;

    protected ForumTopic $topic;

    protected function setUp(): void
    {
        parent::setUp();
        ChatomConfig::override(['chatom.drivers.broadcast' => 'null']);
        $this->owner = new TestActor('11111111-1111-4111-8111-111111111111');
        $this->member = new TestActor('22222222-2222-4222-8222-222222222222');
    }

    public static function families(): array
    {
        return array_combine($keys = ['topic.created', 'answer.accepted', 'vote.changed', 'post.hidden', 'post.restored',
            'flag.created', 'flag.resolved', 'subscription.changed', 'subscription.deleted', 'read.advanced'],
            array_map(static fn ($key): array => [$key], $keys));
    }

    protected function createTopic(string $key = 'initial'): ForumTopic
    {
        $topic = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $this->owner,
            new CreateTopicCommand('Events '.$key, $this->owner, 'private body must never be in event', clientKey: $key));
        ForumMember::query()->where('channel_id', $topic->channel_id)->update(['channel_role' => 'owner']);
        ForumMember::query()->firstOrCreate(['channel_id' => $topic->channel_id, 'actor_type' => 'user', 'actor_id' => $this->member->getChatomId()],
            ['channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);

        return $topic;
    }

    protected function prepare(string $family): void
    {
        $this->topic = $this->createTopic();

        if ($family === 'post.restored') {
            $this->perform('post.hidden');
        }

        if ($family === 'flag.resolved') {
            $this->perform('flag.created');
        }

        if ($family === 'subscription.deleted') {
            $this->perform('subscription.changed');
        }
    }

    protected function channel(): ChannelSnapshot
    {
        return app(ChannelSnapshotReader::class)->find(SpaceId::from('forum'), ChannelId::from((string) $this->topic->channel_id));
    }

    protected function message(): MessageSnapshot
    {
        return app(MessageSnapshotReader::class)->find(SpaceId::from('forum'), MessageId::from((string) $this->topic->first_message_id));
    }

    protected function perform(string $family): void
    {
        if ($family === 'topic.created') {
            $this->createTopic('replay');

            return;
        }
        $channel = $this->channel();
        $message = $this->message();
        [$operation, $actor, $command] = match ($family) {
            'answer.accepted' => [ForumPlugin::ACCEPT_ANSWER, $this->owner, new AcceptAnswerCommand($this->topic, $channel, $message->id->value, $this->owner)],
            'vote.changed' => [ForumPlugin::CAST_VOTE, $this->member, new CastVoteCommand($message, $channel, $this->member, 1)],
            'post.hidden' => [ForumPlugin::HIDE_POST, $this->owner, new HidePostCommand($message, $channel, $this->owner, $message->revision, 'spam', 'private note')],
            'post.restored' => [ForumPlugin::RESTORE_POST, $this->owner, new RestorePostCommand($message, $channel, $this->owner, $message->revision)],
            'flag.created' => [ForumPlugin::FLAG_POST, $this->member, new FlagPostCommand($message, $channel, $this->member, 'secret reason')],
            'flag.resolved' => [ForumPlugin::RESOLVE_FLAG, $this->owner, new ResolveFlagCommand(ForumFlag::query()->where('message_id', $message->id->value)->firstOrFail(), $channel, $this->owner)],
            'subscription.changed' => [ForumPlugin::SET_SUBSCRIPTION, $this->member, new SetSubscriptionCommand($this->member, ForumSubscriptionTarget::Topic, $channel->id->value, ForumSubscriptionLevel::Watching)],
            'subscription.deleted' => [ForumPlugin::DELETE_SUBSCRIPTION, $this->member, new DeleteSubscriptionCommand($this->member, ForumSubscriptionTarget::Topic, $channel->id->value)],
            'read.advanced' => [ForumPlugin::MARK_READ, $this->member, new MarkTopicReadCommand($channel, $this->member, postNumber: 1)],
        };
        app(ForumOperations::class)->run($operation, $actor, $command);
    }

    protected function rows(string $table = 'outbox'): Builder
    {
        $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));

        return app(SpaceTransactions::class)->connection($space->spaceId())->table($space->table($table));
    }

    protected function facts(string $family): array
    {
        return $this->rows()->where('event', 'chatom.forum.'.$family)->orderBy('id')->get()->map(
            static fn ($row): array => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['envelope'])->all();
    }
}
