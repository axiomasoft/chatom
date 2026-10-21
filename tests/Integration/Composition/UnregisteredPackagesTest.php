<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Tests\Fixtures\Packages\WithoutPackages;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class, WithoutPackages::class);

/**
 * A host that installed every first-party package and discovers none of them (`dont-discover`): the packages are out of
 * the compiled graph, routes and commands, and the core still sends, reads and lists messages.
 */
const UNREGISTERED_PACKAGES_ACTOR = 'e0c6f1d2-3b4a-4c5d-8e9f-0a1b2c3d4e5f';

const UNREGISTERED_PACKAGE_IDS = [
    'chatom.attachments',
    'chatom.voice-message',
    'chatom.poll',
    'chatom.webhooks',
    'chatom.forum',
];

function unregisteredPackagesActor(): ActorProvider
{
    return new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return is_string($id) && $id !== '' ? $this->resolveById($id) : null;
        }

        public function resolveById(string|int $id): Actor
        {
            return new class((string) $id) implements Actor
            {
                public function __construct(private readonly string $id) {}

                public function getChatomId(): string|int
                {
                    return $this->id;
                }

                public function getChatomName(): string
                {
                    return $this->id;
                }

                public function getChatomAvatar(): ?string
                {
                    return null;
                }
            };
        }
    };
}

it('leaves an unregistered package out of the graph and out of routes and commands', function (): void {
    $uris = collect(Route::getRoutes()->getRoutes())->map(static fn ($route): string => $route->uri())->implode(' ');
    $commands = array_keys(app(Kernel::class)->all());

    expect(array_values(array_intersect(app(PluginContributions::class)->graph()->order, UNREGISTERED_PACKAGE_IDS)))->toBe([])
        ->and($uris)->not->toContain('forum')
        ->and(array_filter($commands, static fn (string $name): bool => preg_match('/^chatom:(attachments|forum|webhooks)/', $name) === 1))->toBe([])
        ->and(array_intersect($commands, array_map(static fn (string $name): string => "chatom:webhooks:{$name}", ['register', 'list', 'show', 'rotate', 'disable'])))->toBe([]);
});

it('keeps send, history and read working in the core-only host', function (): void {
    ChatomConfig::set('chatom.actors.providers', [unregisteredPackagesActor()::class]);
    app()->instance(unregisteredPackagesActor()::class, unregisteredPackagesActor());
    $headers = ['X-Chatom-Actor' => UNREGISTERED_PACKAGES_ACTOR];

    $channel = $this->postJson(route('chatom.channels.store'), ['type' => 'messaging', 'name' => 'Core only'], $headers)->assertCreated()->json('data.id');
    $this->postJson(route('chatom.messages.store', ['channel' => $channel]), ['body' => 'hello'], $headers)->assertCreated();

    $this->getJson(route('chatom.messages.index', ['channel' => $channel]), $headers)
        ->assertOk()
        ->assertJsonPath('data.0.body', 'hello');
});
