<?php

declare(strict_types=1);

namespace Chatom\Testkit\Tests\Contract;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Contracts\HandlerContractTestCase;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Contracts\DatabaseEffects;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Chatom\Testkit\Tests\Contract\Support\ContractActorProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Support/ContractActorProvider.php';

/**
 * R7: the green fixture of the default branch of HandlerContractTestCase. The refused caller sits in the channel as a
 * guest of a support channel — an active seat sees the channel but holds no InteractWithExtension grant — so the
 * handler must answer 403, not the 404 an invisible channel gets (which the poll fixture covers).
 */
final class VisibleChannelHandlerContractTest extends HandlerContractTestCase
{
    use RefreshDatabase;

    private const string AUTHORIZED = '136304e6-b54e-b7f0-ba31-897fcb5d783a';

    private const string REFUSED = '636304e6-b54e-b7f0-ba31-897fcb5d783a';

    private Message $message;

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [ContractActorProvider::class]);
        $app['config']->set('chatom.drivers.broadcast', 'null');
    }

    protected function tearDown(): void
    {
        CounterExtensionFixture::uninstall();

        parent::tearDown();
    }

    protected function prepareAction(): void
    {
        CounterExtensionFixture::install();
        $author = new TestActor(self::AUTHORIZED);
        $channel = Channel::query()->create(['type' => 'support', 'created_by_type' => 'user', 'created_by_id' => self::AUTHORIZED]);

        foreach ([[self::AUTHORIZED, MemberRole::Member], [self::REFUSED, MemberRole::Guest]] as [$id, $role]) {
            ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $id, 'channel_role' => $role, 'joined_at' => now()]);
        }

        $sent = $this->app->make(Messages::class)->send(new SendMessage(
            channel: ChannelId::from((string) $channel->getKey()),
            sender: ActorRef::of(ActorRef::USER, $author->getChatomId()),
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [[
                'type' => 'extension',
                'attrs' => ['ext' => CounterExtensionFixture::SLUG, 'instanceId' => 'visible-1', 'version' => 1, 'fallbackText' => '[counter]', 'data' => ['label' => 'Votes', 'count' => 0]],
            ]]]),
        ));
        $this->message = Message::query()->findOrFail($sent->message->id->value);
    }

    protected function performAction(string $key, bool $authorized): TestResponse
    {
        return $this->postJson(
            route('chatom.nodes.actions', ['message' => $this->message->getKey(), 'instance' => 'visible-1']),
            ['action_id' => 'increment', 'idempotency_key' => $key],
            ['X-Contract-Actor' => $authorized ? self::AUTHORIZED : self::REFUSED],
        );
    }

    protected function effects(): array
    {
        return DatabaseEffects::snapshot($this->app['db']->connection());
    }

    public function test_the_refused_caller_sees_the_channel(): void
    {
        $this->prepareAction();

        $this->getJson(route('chatom.channels.show', ['channel' => $this->message->channel_id]), ['X-Contract-Actor' => self::REFUSED])->assertOk();
        self::assertTrue($this->unauthorizedCallerCanViewChannel());
    }
}
