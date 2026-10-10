<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\OpenDirectChannel;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

final readonly class ChannelCreateResponseProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public function resolveById(string|int $id): Actor
    {
        return new TestActor((string) $id);
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new TestActor($id) : null;
    }
}

beforeEach(function (): void {
    ChatomConfig::set('chatom.actors.providers', [ChannelCreateResponseProvider::class]);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

it('answers channel create with the same body a show returns', function (): void {
    $headers = ['X-Chatom-Actor' => '6a1d1f3e-7c55-4b1f-9a51-000000000001'];

    $created = $this->postJson(route('chatom.channels.store'), [
        'type' => 'messaging',
        'name' => 'create-matches-show',
        'member_ids' => ['6a1d1f3e-7c55-4b1f-9a51-000000000002'],
    ], $headers)->assertCreated();

    $shown = $this->getJson(route('chatom.channels.show', ['channel' => $created->json('data.id')]), $headers)->assertOk();

    expect($created->json('data'))->toBe($shown->json('data'))
        ->and($created->json('data.member_count'))->toBe(2);
});

it('reports the seated roster on a new direct channel and in ChannelCreated', function (): void {
    Event::fake([ChannelCreated::class]);

    $view = app(Chatom\Chatom::class)->channels()->openDirect(new OpenDirectChannel(
        ActorRef::of('user', '6a1d1f3e-7c55-4b1f-9a51-000000000003'),
        ActorRef::of('user', '6a1d1f3e-7c55-4b1f-9a51-000000000004'),
    ));

    expect($view->memberCount)->toBe(2);
    Event::assertDispatched(
        ChannelCreated::class,
        static fn (ChannelCreated $event): bool => $event->channel->memberCount === 2,
    );
});
