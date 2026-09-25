<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$idStrategy = getenv('CHATOM_ID_STRATEGY') ?: 'uuid7';
$attachmentId = match ($idStrategy) {
    'uuid7' => '01970524-0000-7000-8000-000000000001',
    'ulid' => (string) Str::ulid(),
    'bigint' => null,
};
$outboxId = match ($idStrategy) {
    'uuid7' => '01970524-0000-7000-8000-000000000002',
    'ulid' => (string) Str::ulid(),
    'bigint' => null,
};
$now = now();
$mode = $argv[1] ?? '';

if ($mode === 'seed') {
    DB::table('chatom_attachments')->insert(array_filter([
        'id' => $attachmentId,
        'message_id' => null,
        'type' => 'document',
        'url' => 'https://legacy.test/document.pdf',
        'size_bytes' => 10,
        'name' => 'document.pdf',
        'meta' => json_encode(['pages' => 1], JSON_THROW_ON_ERROR),
        'state' => 'finalized',
        'storage_key' => null,
        'actor_namespace' => null,
        'actor_id' => null,
        'created_at' => $now,
        'updated_at' => $now,
    ], static fn (mixed $value): bool => $value !== null || $idStrategy !== 'bigint'));
    DB::table('chatom_outbox')->insert(array_filter([
        'id' => $outboxId,
        'event_id' => 'a06-upgrade-event',
        'panel' => 'default',
        'event' => 'a06.upgrade',
        'payload' => json_encode(['legacy' => true], JSON_THROW_ON_ERROR),
        'available_at' => $now,
        'status' => 'pending',
        'created_at' => $now,
        'updated_at' => $now,
    ], static fn (mixed $value): bool => $value !== null || $idStrategy !== 'bigint'));

    exit(0);
}

if ($mode === 'verify') {
    $attachment = DB::table('chatom_attachments')->where('url', 'https://legacy.test/document.pdf')->first();
    $outbox = DB::table('chatom_outbox')->where('event_id', 'a06-upgrade-event')->first();

    if ($attachment === null || $attachment->url !== 'https://legacy.test/document.pdf'
        || $attachment->state !== 'finalized' || $outbox === null
        || ! Schema::hasColumn('chatom_attachments', 'channel_id')
        || ! Schema::hasColumn('chatom_attachments', 'storage_driver')) {
        fwrite(STDERR, "Populated extraction upgrade did not preserve the attachment/outbox rows and staging schema.\n");
        exit(1);
    }

    exit(0);
}

fwrite(STDERR, "Usage: php upgrade.php seed|verify\n");
exit(2);
