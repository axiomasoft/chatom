<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Attachments\Contracts\AttachmentStoreRepository;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Plugins;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\Fixtures\Modules\WithoutModules;
use Chatom\Tests\Support\AllModulesProvider;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class, WithoutModules::class);

/**
 * O2.4 in the repository (D8): with `chatom.modules` empty every installed module provider registers and boots
 * nothing, while send, history and read keep working. Listing an id nobody offers, or one that is also disabled,
 * fails the compile.
 */
const MODULE_ACTIVATION_ACTOR = 'e0c6f1d2-3b4a-4c5d-8e9f-0a1b2c3d4e5f';

function moduleActivationActor(): ActorProvider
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

it('registers no module route, command, binding, config root, migration path or contribution', function (): void {
    $uris = collect(Route::getRoutes()->getRoutes())->map(static fn ($route): string => $route->uri())->implode(' ');
    $commands = array_keys(app(Kernel::class)->all());
    $paths = array_map(static fn (string $path): string => str_replace('\\', '/', $path), app(Migrator::class)->paths());

    expect($uris)->not->toContain('attachments')->not->toContain('polls')->not->toContain('forum')->not->toContain('webhooks')
        ->and(array_filter($commands, static fn (string $name): bool => preg_match('/^chatom:(attachments|forum|webhooks)/', $name) === 1))->toBe([])
        ->and(array_intersect($commands, array_map(static fn (string $name): string => "chatom:webhooks:{$name}", ['register', 'list', 'show', 'rotate', 'disable'])))->toBe([])
        ->and(app()->bound(WebhookEndpoints::class))->toBeFalse()
        ->and(app()->bound(AttachmentStoreRepository::class))->toBeFalse()
        ->and(config('chatom-attachments'))->toBeNull()
        ->and(config('chatom-webhooks'))->toBeNull()
        ->and(config('chatom-forum'))->toBeNull()
        ->and(config('chatom-voice-message'))->toBeNull()
        ->and(array_filter($paths, static fn (string $path): bool => array_any(
            OwnersCatalogue::repository()->directories('database'),
            static fn (string $directory, string $unit): bool => ! in_array($unit, ['core', 'testkit'], true) && str_starts_with($path, $directory.'/'),
        )))->toBe([])
        ->and(array_values(array_filter(app(PluginContributions::class)->graph()->order, static fn (string $id): bool => in_array($id, AllModulesProvider::moduleIds(), true))))->toBe([])
        ->and(array_values(array_filter(Plugins::registered(app()), static fn (string $class): bool => in_array((new $class)->manifest()->id, AllModulesProvider::moduleIds(), true))))->toBe([])
        ->and(Plugins::offered(app()))->toEqualCanonicalizing(AllModulesProvider::moduleIds());
});

it('keeps send, history and read working in the core-only host', function (): void {
    ChatomConfig::set('chatom.actors.providers', [moduleActivationActor()::class]);
    app()->instance(moduleActivationActor()::class, moduleActivationActor());
    $headers = ['X-Chatom-Actor' => MODULE_ACTIVATION_ACTOR];

    $channel = $this->postJson(route('chatom.channels.store'), ['type' => 'messaging', 'name' => 'Core only'], $headers)->assertCreated()->json('data.id');
    $this->postJson(route('chatom.messages.store', ['channel' => $channel]), ['body' => 'hello'], $headers)->assertCreated();

    $this->getJson(route('chatom.messages.index', ['channel' => $channel]), $headers)
        ->assertOk()
        ->assertJsonPath('data.0.body', 'hello');
});

it('fails the compile for an id no installed module offers', function (): void {
    ChatomConfig::set('chatom.modules', ['chatom.unknown']);

    expect(fn () => app(DefinitionsLoader::class)->load())
        ->toThrow(InvalidPluginGraphException::class, 'MODULE_UNKNOWN chatom.unknown');
});

it('fails the compile for an id that is both a module and disabled', function (): void {
    ChatomConfig::set('chatom.modules', ['chatom.poll']);
    ChatomConfig::set('chatom.plugins.disabled', ['chatom.poll']);

    expect(fn () => app(DefinitionsLoader::class)->load())
        ->toThrow(InvalidPluginGraphException::class, 'MODULE_DISABLED_CONFLICT chatom.poll');
});
