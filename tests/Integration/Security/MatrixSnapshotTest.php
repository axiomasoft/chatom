<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixFixture;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

uses(DatabaseMigrations::class)->group('security');

it('orders receipts by composite identity and detects full-row changes with unchanged counts', function (): void {
    $row = array_find(MatrixRows::all(), static fn (array $row): bool => $row['op'] === 'channel.update');
    $fixture = new MatrixFixture($row, 'guest');
    $receipts = [];
    foreach (['b', 'a'] as $client) {
        $receipts[] = ['actor_type' => 'user', 'actor_id' => MatrixFixture::ACTOR, 'operation' => 'channel.update',
            'target_key' => MatrixFixture::CHANNEL, 'client_key' => $client, 'fingerprint_version' => 1,
            'fingerprint' => 'before', 'state' => 'committed', 'retention' => 'durable', 'attempt' => 1];
    }
    DB::table('chatom_receipts')->insert($receipts);
    $before = $fixture->snapshot();
    $rows = json_decode($before['default.receipts'], true);
    expect(array_column($rows, 'client_key'))->toBe(['a', 'b']);
    DB::table('chatom_receipts')->delete();
    DB::table('chatom_receipts')->insert(array_reverse($receipts));
    expect($fixture->snapshot())->toBe($before);
    DB::table('chatom_receipts')->where('client_key', 'a')->update(['fingerprint' => 'unauthorized-update']);
    expect($fixture->snapshot())->not->toBe($before)->and(DB::table('chatom_receipts')->count())->toBe(2);
});
