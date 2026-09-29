<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * The default-space migrations are id-strategy agnostic: ChatomSchema resolves
 * config('chatom.ids.default') at build time. Here we flip the default BEFORE
 * running migrations to prove the same schema builds under ulid and bigint, not
 * just the uuid7 default exercised by DefaultSpaceMigrationsTest.
 *
 * RefreshDatabase is intentionally absent: the config override must land before
 * the migration runs, and migrate must run outside the trait's wrapping
 * transaction (SQLite cannot VACUUM inside one on the rebuild path).
 */
$allTables = [
    'channels',
    'members',
    'messages',
    'reactions',
    'attachments',
    'pins',
    'mentions',
    'outbox',
    'webhook_endpoints',
    'webhook_deliveries',
];

/**
 * Without RefreshDatabase, migrate:fresh here is a REAL, uncommitted-by-transaction
 * schema change — it outlives this test file unless undone. Restore the default
 * (uuid7) schema afterward so a sibling test file relying on RefreshDatabase's
 * "already migrated" cache doesn't silently inherit ulid/bigint-typed columns.
 */
afterEach(function (): void {
    ChatomConfig::set('chatom.ids.default', 'uuid7');

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

it('builds the full default-space schema under an alternative id strategy', function (string $strategy) use ($allTables): void {
    ChatomConfig::set('chatom.ids.default', $strategy);

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    foreach ($allTables as $key) {
        $table = config("chatom.table_names.{$key}");

        expect(Schema::hasTable($table))->toBeTrue("table {$table} missing under [{$strategy}]");
    }

    // Reference columns must still exist whatever the key type resolves to.
    expect(Schema::hasColumn(config('chatom.table_names.messages'), 'channel_id'))->toBeTrue()
        ->and(Schema::hasColumn(config('chatom.table_names.members'), 'channel_id'))->toBeTrue()
        ->and(Schema::hasColumn(config('chatom.table_names.channels'), 'last_message_id'))->toBeTrue();
})->with([
    'ulid' => 'ulid',
    'bigint' => 'bigint',
]);
