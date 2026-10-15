<?php

declare(strict_types=1);

namespace Chatom\Poll\Tests\Contract;

use Chatom\Channels\Models\Channel;
use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Poll\PollServiceProvider;
use Chatom\Poll\Tests\Contract\Support\PollActorProvider;
use Chatom\Testkit\Contracts\HandlerContractTestCase;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Contracts\DatabaseEffects;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/Support/PollActorProvider.php';

final class PollHandlerContractTest extends HandlerContractTestCase
{
    use RefreshDatabase;

    private Message $message;

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, PollServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [PollActorProvider::class]);
    }

    protected function prepareAction(): void
    {
        $actor = new TestActor('136304e6-b54e-b7f0-ba31-897fcb5d783a');
        $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $actor->getChatomId()]);
        ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $actor->getChatomId(), 'channel_role' => MemberRole::Member, 'joined_at' => now()]);
        $this->message = $this->app->make(MessageService::class)->send(new SendMessageInput(
            channelId: (string) $channel->getKey(), sender: $actor, body: '',
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [[
                'type' => 'extension', 'attrs' => ['ext' => 'chatom.poll', 'instanceId' => '01304e6b-54eb-7f0b-a318-97fcb5d783a1', 'version' => 1, 'fallbackText' => '[poll]', 'data' => ['question' => 'Pick', 'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']], 'allowMultiselect' => true]],
            ]]]),
        ));
    }

    protected function unauthorizedCallerCanViewChannel(): bool
    {
        return false;
    }

    protected function performAction(string $key, bool $authorized): TestResponse
    {
        return $this->postJson(route('chatom.nodes.actions', ['message' => $this->message->getKey(), 'instance' => '01304e6b-54eb-7f0b-a318-97fcb5d783a1']),
            ['action_id' => 'vote', 'value' => ['a'], 'idempotency_key' => $key],
            ['X-Contract-Actor' => $authorized ? '136304e6-b54e-b7f0-ba31-897fcb5d783a' : '636304e6-b54e-b7f0-ba31-897fcb5d783a']);
    }

    public function test_receipt_points_to_a_bounded_unique_outbox_id(): void
    {
        $this->prepareAction();
        foreach (['first', 'second'] as $key) {
            $this->performAction($key, true)->assertSuccessful();
            $receipt = $this->app['db']->table('chatom_receipts')->where('operation', 'extension.act')->where('client_key', $key)->first();
            self::assertNotNull($receipt);
            self::assertLessThanOrEqual(64, strlen($receipt->delivery_intent_id));
            self::assertSame(1, $this->app['db']->table('chatom_outbox')->where('event_id', $receipt->delivery_intent_id)->count());
        }
        self::assertSame(2, $this->app['db']->table('chatom_outbox')->where('event', 'extension.updated')->count());
    }

    public function test_nested_vote_values_return_422_without_vote_or_outbox_writes(): void
    {
        $this->prepareAction();
        $before = $this->effects();
        $this->postJson(route('chatom.nodes.actions', [
            'message' => $this->message->getKey(), 'instance' => '01304e6b-54eb-7f0b-a318-97fcb5d783a1',
        ]), ['action_id' => 'vote', 'value' => [['a']], 'idempotency_key' => 'nested'],
            ['X-Contract-Actor' => '136304e6-b54e-b7f0-ba31-897fcb5d783a'])->assertStatus(422);
        $after = $this->effects();
        self::assertSame('rolled_back', $after['chatom_receipts'][0]['state']);
        self::assertNull($after['chatom_receipts'][0]['delivery_intent_id']);
        unset($before['chatom_receipts'], $after['chatom_receipts']);
        self::assertSame($before, $after);
    }

    protected function effects(): array
    {
        return DatabaseEffects::snapshot($this->app['db']->connection());
    }
}
