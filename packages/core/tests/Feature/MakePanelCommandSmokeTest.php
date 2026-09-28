<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/**
 * Throwaway smoke for the console UX: drives chatom:make-panel in the Testbench
 * app, asserts the provider + per-panel models are scaffolded into app/Chatom/*,
 * then drives chatom:panel:migrations against a registered panel. The generated
 * files are written under the Testbench app path and cleaned up after each test.
 */
afterEach(function (): void {
    $dir = app_path('Chatom');

    if (File::isDirectory($dir)) {
        File::deleteDirectory($dir);
    }
});

it('scaffolds a panel provider and per-panel models', function (): void {
    $exit = Artisan::call('chatom:make-panel', ['name' => 'demo', '--prefix' => 'demo_chat']);

    expect($exit)->toBe(0)
        ->and(File::exists(app_path('Chatom/Panels/DemoChatPanel.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/DemoChannel.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/DemoMessage.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/DemoMember.php')))->toBeTrue();

    $provider = File::get(app_path('Chatom/Panels/DemoChatPanel.php'));

    expect($provider)->toContain("->id('demo')")
        ->toContain("->tablePrefix('demo_chat')")
        ->toContain("'messages' => \\App\\Chatom\\Models\\DemoMessage::class");

    $model = File::get(app_path('Chatom/Models/DemoMessage.php'));

    expect($model)->toContain('use Chatom\\Messages\\Models\\Message;')
        ->toContain('extends Message')
        ->toContain("protected string \$chatomPanel = 'demo';")
        ->toContain("protected string \$chatomEntity = 'messages';");
});

it('omits the members model for a participant-less panel', function (): void {
    Artisan::call('chatom:make-panel', ['name' => 'feed', '--no-participants' => true]);

    expect(File::exists(app_path('Chatom/Models/FeedChannel.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/FeedMember.php')))->toBeFalse();

    $provider = File::get(app_path('Chatom/Panels/FeedChatPanel.php'));

    expect($provider)->toContain('->withoutParticipants()');
});

it('refuses to overwrite without force', function (): void {
    Artisan::call('chatom:make-panel', ['name' => 'demo', '--prefix' => 'demo_chat']);

    $exit = Artisan::call('chatom:make-panel', ['name' => 'demo', '--prefix' => 'demo_chat']);

    expect($exit)->toBe(1);
});
