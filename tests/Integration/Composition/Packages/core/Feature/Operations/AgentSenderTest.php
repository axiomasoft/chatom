<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once dirname(__DIR__, 7).'/packages/core/tests/Fixtures/AgentSenderTest.php';

uses(RefreshDatabase::class);

it('runs an agent through the same send authorization and records its origin after commit', function (): void {
    CaptureAgentOrigin::$observed = [];
    PipelineTesting::stage(app(), StageDefinition::make('test.capture-origin')->for('message.send')->in(Phase::AfterCommit)->after('core.dispatch-events')->effects(Effects::None)->handledBy(CaptureAgentOrigin::class));
    ChatomConfig::override(['chatom.actors.providers' => [PipelineBotProvider::class, TestActorProvider::class], 'chatom.drivers.broadcast' => 'null']);
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 'echo']);
    ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'bot', 'actor_id' => 'echo', 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    $service = app(Messages::class);
    $message = $service->send(SendMessage::text(ChannelId::from($channel->getKey()), ActorRef::of('bot', 'echo'), 'agent send'));
    expect(Message::query()->count())->toBe(1)
        ->and(CaptureAgentOrigin::$observed)->toBe([['origin' => ActorKind::Agent, 'actor' => 'bot:echo', 'message' => $message->message->id->value]]);
    expect(fn () => $service->send(SendMessage::text(ChannelId::from($channel->getKey()), ActorRef::of('bot', 'outsider'), 'denied')))->toThrow(NotAMemberException::class);
    expect(Message::query()->count())->toBe(1)->and(CaptureAgentOrigin::$observed)->toHaveCount(1);
});
