<?php

declare(strict_types=1);

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

it('sweeps 200 expired staging rows in O(1) batched SQL statements instead of per-row transactions', function (): void {
    ChatomConfig::set('chatom-attachments.disk', 'sweep-budget-test');
    $disk = Storage::fake('sweep-budget-test');
    $total = 200;

    for ($i = 0; $i < $total; $i++) {
        $key = 'chatom/default/sweep-budget/blob-'.$i;
        $disk->put($key, 'blob-'.$i);
        Attachment::query()->create([
            'type' => MediaKind::Image,
            'url' => 'staging-budget-'.$i,
            'size_bytes' => 10,
            'state' => MediaState::Staging,
            'storage_driver' => 'flysystem',
            'storage_key' => $key,
        ]);
    }

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $exit = Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]);
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
    }

    $attachmentSql = array_values(array_filter(
        array_map(static fn (array $q): string => str_replace(['"', '`'], '', strtolower((string) $q['query'])), $queries),
        static fn (string $sql): bool => str_contains($sql, 'chatom_attachments') && ! str_contains($sql, 'sqlite_master'),
    ));

    // Phase 1 claim SELECT + claim UPDATE + Phase 3 deleted UPDATE + trailing empty check SELECT <= 5 statements.
    expect($exit)->toBe(0)
        ->and(count($attachmentSql))->toBeLessThanOrEqual(5)
        ->and(Attachment::query()->where('state', MediaState::Deleted)->count())->toBe($total)
        ->and($disk->allFiles())->toBe([]);
});
