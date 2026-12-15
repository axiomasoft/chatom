<?php

declare(strict_types=1);

namespace Chatom\Poll\Tests\Contract;

use Chatom\Channels\Models\Channel;
use Chatom\ChatomServiceProvider;
use Chatom\Messages\Models\Message;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Poll\PollServiceProvider;
use Chatom\Testkit\Contracts\ProjectionContractTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

final class PollProjectionContractTest extends ProjectionContractTestCase
{
    use RefreshDatabase;

    private string $messageId;

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, PollServiceProvider::class];
    }

    protected function prepareProjection(): void
    {
        [$first, $second] = $this->viewers();
        $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $first]);
        $message = Message::query()->create(['channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => $first, 'type' => 'regular', 'status' => 'sent', 'body' => 'poll']);
        $this->messageId = (string) $message->getKey();
        $instance = PollExtension::query()->create(['message_id' => $message->getKey(), 'instance_id' => 'contract-poll', 'version' => 1, 'data' => []]);

        foreach ([$first => 'a', $second => 'b'] as $viewer => $option) {
            PollVote::query()->create(['poll_instance_id' => $instance->getKey(), 'actor_type' => 'user', 'actor_id' => $viewer, 'option_id' => $option]);
        }
    }

    protected function viewers(): array
    {
        return ['136304e6-b54e-b7f0-ba31-897fcb5d783a', '636304e6-b54e-b7f0-ba31-897fcb5d783a'];
    }

    protected function projection(string $viewer): array
    {
        return app(PollHandler::class)->projectForViewer($viewer, [['messageId' => $this->messageId, 'instanceId' => 'contract-poll', 'space' => 'default', 'actorType' => 'user']]);
    }

    protected function expectedProjection(string $viewer): array
    {
        return [$this->messageId => ['contract-poll' => ['voted' => true, 'option_ids' => [$viewer === $this->viewers()[0] ? 'a' : 'b']]]];
    }
}
