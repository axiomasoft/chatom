<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Attachments\Models\Attachment;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Direct\Profiles\Sweep;
use Chatom\Bench\Direct\Stage;
use Chatom\Configuration\Testing\ChatomConfig;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('records a nonzero sweep exit and original blobs separately from workload inputs', function (): void {
    ChatomConfig::override(['chatom.drivers.storage' => 'flysystem', 'chatom-attachments.disk' => 'bench-sweep-test']);
    $disk = Storage::fake(app(AttachmentSettings::class)->disk);
    Attachment::query()->create(['id' => fakeId('sweep-outcome'), 'type' => 'document', 'url' => '', 'size_bytes' => 5, 'name' => 'staging-0', 'state' => 'staging', 'created_at' => now()->subHours(2)]);
    $tier = Tier::mini();
    $profile = new Sweep($tier, new Layout($tier));
    $stage = new Stage('', 1, 0, null);
    $profile->prepare($stage);
    $profile->boot(0, $stage);
    $real = Artisan::getFacadeRoot();
    $kernel = Mockery::mock(Kernel::class);
    Artisan::swap($kernel);
    $kernel->shouldReceive('call')->once()->with('chatom:attachments:sweep', ['--minutes' => 60])->andReturn(1);

    try {
        expect($profile->iteration(0))->toBe('sweep');
    } finally {
        // Teardown rolls the schema back through the console kernel.
        Artisan::swap($real);
    }
    $profile->finish($stage);
    $outcome = $profile->outcome();
    expect($profile->params())->not->toHaveKey('pending_after_last_rep')
        ->and($outcome['command_exit'])->toBe(1)->and($outcome['pending'])->toBe(1)
        ->and($outcome['cleanup_status'])->toBe('failed')
        ->and($outcome['staging_keys'])->toHaveCount(1)
        ->and($outcome['remaining_keys'])->toBe($outcome['staging_keys'])
        ->and($disk->exists($outcome['staging_keys'][0]))->toBeTrue();
});
