<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests;

use Acme\ChatomBadge\BadgeServiceProvider;
use Acme\ChatomBadge\Events\BadgeAwarded;
use Acme\ChatomBadge\Tests\Support\BadgeActors;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\ChatomServiceProvider;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Testkit\Contracts\OperationContractTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

final class BadgeOperationTest extends OperationContractTestCase
{
    use RefreshDatabase;

    private string $channelId;

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, BadgeServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [BadgeActors::class]);
    }

    protected function prepareOperation(): void
    {
        Event::fake([BadgeAwarded::class]);
        $channel = $this->app->make(Channels::class)->create(new CreateChannel(
            type: 'messaging', createdBy: ActorRef::of('badge_user', 'owner'),
        ));
        $this->channelId = $channel->id->value;
    }

    protected function performUnauthorizedOperation(): TestResponse
    {
        return $this->withHeader('X-Badge-Actor', 'outsider')
            ->postJson('/api/v1/chatom/channels/'.$this->channelId.'/messages', ['body' => 'Unauthorized badge']);
    }

    protected function effects(): array
    {
        $space = $this->app->make(SpaceDefinitions::class)->default();
        $db = $this->app['db']->connection($space->connectionName());

        return [
            'awards' => $db->table($space->table('badge_awards'))->count(),
            'messages' => $db->table($space->table('messages'))->count(),
            'receipts' => $db->table($space->table('receipts'))->count(),
            'outbox' => $db->table($space->table('outbox'))->count(),
            'events' => Event::dispatched(BadgeAwarded::class)->count(),
        ];
    }
}
