<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Composition;

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Topics\Internal\Data\CreateTopicCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Actors\TestActor;
use Illuminate\Http\Request;

final class ForumPortFixture
{
    public const string OWNER = '11111111-1111-4111-8111-111111111111';

    public const string MEMBER = '22222222-2222-4222-8222-222222222222';

    public static function request(string $viewer, array $query = []): Request
    {
        $request = Request::create('https://example.test/forum/topics', 'GET', $query);
        $request->attributes->set(ResolveChatomUser::ATTRIBUTE, new TestActor($viewer));
        app()->instance('request', $request);

        return $request;
    }

    public static function configure(): void
    {
        ChatomConfig::override(['chatom.drivers.broadcast' => 'null', 'chatom.channel_types' => ['forum_topic' => [
            'slow_mode_seconds' => 0, 'grants' => ForumPlugin::channelType()->grants,
            'typing_events' => true, 'read_events' => true, 'reactions' => true, 'threads' => true,
        ]]]);
    }

    public static function topic(string $title = 'Owner ports'): ForumTopic
    {
        $actor = new TestActor(self::OWNER);
        $topic = app(ForumOperations::class)->runFor(ForumTopic::class, ForumPlugin::CREATE_TOPIC, $actor, new CreateTopicCommand($title, $actor, 'first'));
        ForumMember::query()->where('channel_id', $topic->channel_id)->where('actor_id', self::OWNER)->update(['channel_role' => 'owner']);
        ForumMember::query()->create(['channel_id' => $topic->channel_id, 'actor_type' => 'user', 'actor_id' => self::MEMBER,
            'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);

        return $topic;
    }

    public static function post(ForumTopic $topic, string $body, string $status = 'sent', ?string $createdAt = null): ForumMessage
    {
        $result = app(Messages::class)->send(new SendMessage(ChannelId::from((string) $topic->channel_id), ActorRef::of('user', self::OWNER), MessageDocument::fromPlainText($body), space: SpaceId::from('forum')));
        $message = ForumMessage::query()->findOrFail($result->message->id->value);
        $message->forceFill(['status' => $status, ...($createdAt === null ? [] : ['created_at' => $createdAt])])->save();

        return $message;
    }
}
