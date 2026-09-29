<?php

declare(strict_types=1);

use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\Configuration\Testing\ChatomConfig;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

afterEach(function (): void {
    if (getenv('DB_CONNECTION') === 'pgsql') {
        Schema::connection('testing')->dropAllTables();
        Artisan::call('migrate', ['--database' => 'testing', '--force' => true]);
    }
});

it('rechecks a locked staging row before deleting its blob', function (): void {
    if (getenv('DB_CONNECTION') !== 'pgsql') {
        test()->markTestSkipped('Requires two PostgreSQL connections.');
    }

    Schema::connection('testing')->dropAllTables();
    expect(Artisan::call('migrate', ['--database' => 'testing', '--force' => true]))->toBe(0);

    ChatomConfig::set('chatom-attachments.disk', 'sweep-race-test');
    $disk = Storage::fake('sweep-race-test');
    $key = 'chatom/default/sweep-race/blob';
    $disk->put($key, 'blob');
    $row = Attachment::query()->create([
        'type' => AttachmentType::Image,
        'url' => 'staging-token',
        'size_bytes' => 4,
        'state' => MediaState::Staging,
        'storage_driver' => 'flysystem',
        'storage_key' => $disk->url($key),
    ]);

    config()->set('database.connections.sweep_competitor', config('database.connections.testing'));
    $competitor = DB::connection('sweep_competitor');
    $competitor->beginTransaction();
    $competitor->table($row->getTable())->where('id', $row->getKey())->lockForUpdate()->first();
    DB::connection('testing')->statement("SET lock_timeout TO '300ms'");

    try {
        expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(1);
        $disk->assertExists($key);
        $competitor->table($row->getTable())->where('id', $row->getKey())
            ->update(['state' => MediaState::Validated->value]);
    } finally {
        $competitor->commit();
        DB::connection('testing')->statement('SET lock_timeout TO DEFAULT');
    }

    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(0)
        ->and($row->fresh()->state)->toBe(MediaState::Validated);
    $disk->assertExists($key);

    $row->fresh()->update(['state' => MediaState::Failed]);
    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(0)
        ->and($row->fresh()->state)->toBe(MediaState::Deleted);
    $disk->assertMissing($key);
});
