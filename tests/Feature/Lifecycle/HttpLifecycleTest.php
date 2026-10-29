<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\ChatManager;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Facades\Chatom as ChatomFacade;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\PresenceOf;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

uses(DatabaseMigrations::class);

final class LifecycleActorProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public function fromRequest(Request $request): ?TestActor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new TestActor($id) : null;
    }

    public function resolveById(string|int $id): TestActor
    {
        return new TestActor((string) $id);
    }
}

final class LifecycleSupportSpace extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('support')->tablePrefix('support_chat')->channelType('messaging');
    }
}

it('isolates actors spaces and the public realtime state across two request scopes', function (): void {
    ChatomConfig::override([
        'chatom.actors.providers' => [LifecycleActorProvider::class],
        'chatom.spaces' => [LifecycleSupportSpace::class],
        'chatom.drivers.presence' => 'array',
        'chatom.plugins.disabled' => ['chatom.presence'],
    ]);
    $actorA = fakeId('lifecycle:A');
    $actorB = fakeId('lifecycle:B');
    $definitions = app(RuntimeDefinitions::class);
    (new SchemaFixtures)->migrate($definitions->spaces->get('support'));
    $manager = app(ChatManager::class);
    ChatomFacade::realtime()->heartbeat(new Heartbeat(ActorRef::of('user', $actorA)));

    $channel = $this->postJson(route('chatom.channels.store'), ['type' => 'messaging', 'name' => 'A private channel'], ['X-Chatom-Actor' => $actorA])
        ->assertCreated()->json('data.id');
    $this->postJson(route('chatom.messages.store', ['channel' => $channel]), ['body' => 'A secret message'], ['X-Chatom-Actor' => $actorA])->assertCreated();

    $this->app->forgetScopedInstances();
    Facade::clearResolvedInstances();

    $this->getJson(route('chatom.channels.index', ['space' => 'support']), ['X-Chatom-Actor' => $actorB])
        ->assertOk()->assertJsonPath('data', [])->assertDontSee('A private channel')->assertDontSee('A secret message');
    $this->getJson(route('chatom.messages.index', ['channel' => $channel]), ['X-Chatom-Actor' => $actorB])->assertNotFound();
    expect(app(RuntimeDefinitions::class) === $definitions)->toBeTrue()
        ->and(app(ChatManager::class) !== $manager)->toBeTrue()
        ->and(ChatomFacade::realtime()->isOnline(new PresenceOf(ActorRef::of('user', $actorA))))->toBeFalse();
});

it('retains test database ownership through definitions and request scope resets', function (): void {
    IsolatedSpaceDatabase::register('lifecycle_resources');
    $sqlite = IsolatedSpaceDatabase::ownsSqlite('lifecycle_resources');
    $path = config('database.connections.lifecycle_resources.database');
    expect(config('database.connections.lifecycle_resources'))->toBeArray()
        ->and($sqlite ? is_file($path) : true)->toBeTrue();

    try {
        ChatomConfig::set('chatom.drivers.presence', 'array');
        $this->app->forgetScopedInstances();
        expect(config('database.connections.lifecycle_resources'))->toBeArray();
    } finally {
        IsolatedSpaceDatabase::tearDown();
    }
    expect(config('database.connections.lifecycle_resources'))->toBeNull()
        ->and($sqlite ? is_file($path) : false)->toBeFalse();
});
