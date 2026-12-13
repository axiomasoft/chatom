<?php

declare(strict_types=1);

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('sweeps more than one chunk of abandoned attachments cleanly', function (): void {
    ChatomConfig::set('chatom-attachments.disk', 'sweep-chunked-test');
    $disk = Storage::fake('sweep-chunked-test');
    $total = 205;

    for ($i = 0; $i < $total; $i++) {
        $key = 'chatom/default/sweep-chunked/blob-'.$i;
        $disk->put($key, 'blob-'.$i);
        Attachment::query()->create([
            'type' => MediaKind::Image,
            'url' => 'staging-token-'.$i,
            'size_bytes' => 10,
            'state' => MediaState::Staging,
            'storage_driver' => 'flysystem',
            'storage_key' => $key,
        ]);
    }

    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(0)
        ->and(Attachment::query()->where('state', MediaState::Deleted)->count())->toBe($total)
        ->and(Attachment::query()->where('state', MediaState::Staging)->count())->toBe(0);

    $disk->assertMissing('chatom/default/sweep-chunked/blob-0');
    $disk->assertMissing('chatom/default/sweep-chunked/blob-204');
});
