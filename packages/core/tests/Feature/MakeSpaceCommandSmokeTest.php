<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/**
 * Throwaway smoke for the console UX: drives chatom:make-space in the Testbench
 * app, asserts the provider + per-space models are scaffolded into app/Chatom/*,
 * then drives chatom:schema:sync --space= against a registered space. The generated
 * files are written under the Testbench app path and cleaned up after each test.
 */
afterEach(function (): void {
    $dir = app_path('Chatom');

    if (File::isDirectory($dir)) {
        File::deleteDirectory($dir);
    }
});

it('scaffolds a space provider and per-space models', function (): void {
    $exit = Artisan::call('chatom:make-space', ['name' => 'demo', '--prefix' => 'demo_chat']);

    expect($exit)->toBe(0)
        ->and(File::exists(app_path('Chatom/Spaces/DemoChatSpace.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/DemoChannel.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/DemoMessage.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/DemoMember.php')))->toBeTrue();

    $provider = File::get(app_path('Chatom/Spaces/DemoChatSpace.php'));

    expect($provider)->toContain("->id('demo')")
        ->toContain("->tablePrefix('demo_chat')")
        ->toContain("'message' => \\App\\Chatom\\Models\\DemoMessage::class");

    $model = File::get(app_path('Chatom/Models/DemoMessage.php'));

    expect($model)->toContain('use Chatom\\Messages\\Models\\Message;')
        ->toContain('extends Message')
        ->toContain("protected string \$chatomSpace = 'demo';")
        ->toContain("protected string \$chatomEntity = 'messages';");
});

it('omits the members model for a member-less space', function (): void {
    Artisan::call('chatom:make-space', ['name' => 'feed', '--no-members' => true]);

    expect(File::exists(app_path('Chatom/Models/FeedChannel.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/FeedMember.php')))->toBeFalse();

    $provider = File::get(app_path('Chatom/Spaces/FeedChatSpace.php'));

    expect($provider)->toContain('->withoutMembers()');
});

it('refuses to overwrite without force', function (): void {
    Artisan::call('chatom:make-space', ['name' => 'demo', '--prefix' => 'demo_chat']);

    $exit = Artisan::call('chatom:make-space', ['name' => 'demo', '--prefix' => 'demo_chat']);

    expect($exit)->toBe(1);
});

it('preflights provider collisions upfront without writing orphaned model files', function (): void {
    $providerPath = app_path('Chatom/Spaces/OrphanCheckChatSpace.php');
    File::ensureDirectoryExists(dirname($providerPath));
    File::put($providerPath, "<?php\n// pre-existing space provider\n");

    $exit = Artisan::call('chatom:make-space', ['name' => 'orphan_check']);

    expect($exit)->toBe(1)
        ->and(File::get($providerPath))->toBe("<?php\n// pre-existing space provider\n")
        ->and(File::exists(app_path('Chatom/Models/OrphanCheckChannel.php')))->toBeFalse()
        ->and(File::exists(app_path('Chatom/Models/OrphanCheckMessage.php')))->toBeFalse()
        ->and(File::exists(app_path('Chatom/Models/OrphanCheckMember.php')))->toBeFalse()
        ->and(File::isDirectory(app_path('Chatom/Models')))->toBeFalse();
});

it('generates a provider whose models resolve to the space tables', function (): void {
    Artisan::call('chatom:make-space', ['name' => 'wired', '--prefix' => 'wired_chat']);

    foreach (['Channel', 'Member', 'Message', 'Reaction', 'Pin', 'Mention'] as $suffix) {
        require_once app_path("Chatom/Models/Wired{$suffix}.php");
    }
    require_once app_path('Chatom/Spaces/WiredChatSpace.php');

    // The class exists only after the command ran, so it is named as a string, not imported.
    $class = 'App\\Chatom\\Spaces\\WiredChatSpace';
    $provider = new $class;
    expect($provider)->toBeInstanceOf(ChatSpaceProvider::class);
    assert($provider instanceof ChatSpaceProvider);
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $provider->space(new Space))->get('wired');

    foreach (['channel' => 'channels', 'member' => 'members', 'message' => 'messages', 'reaction' => 'reactions', 'pin' => 'pins', 'mention' => 'mentions'] as $key => $table) {
        $class = $space->model($key);

        expect($class)->toStartWith('App\\Chatom\\Models\\Wired')
            ->and((new $class)->getTable())->toBe("wired_chat_{$table}");
    }
});

it('refuses a space model key the runtime does not read', function (): void {
    $space = (new Space)->id('typo')->tablePrefix('typo_chat')->models(['messages' => Message::class]);

    expect(fn () => spaceRegistryFixture(app(SpaceRegistry::class), $space))
        ->toThrow(InvalidConfigurationException::class, 'Space [typo] models() has unknown key(s) [messages]');
});
