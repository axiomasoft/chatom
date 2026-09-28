<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * Reversibility of the package migrations is checked WITHOUT RefreshDatabase on
 * purpose: that trait wraps each test in a transaction, and SQLite refuses to
 * VACUUM (which migrate:fresh issues) inside one. Here migrate runs outside any
 * transaction, so rollback/fresh exercise the real down() methods.
 */
it('rolls every default-space table back via down() then rebuilds via fresh', function (): void {
    $channels = config('chatom.table_names.channels');
    $deliveries = config('chatom.table_names.webhook_deliveries');

    Artisan::call('migrate', ['--database' => 'testing']);
    expect(Schema::hasTable($channels))->toBeTrue()
        ->and(Schema::hasTable($deliveries))->toBeTrue();

    Artisan::call('migrate:rollback', ['--database' => 'testing']);
    expect(Schema::hasTable($channels))->toBeFalse()
        ->and(Schema::hasTable($deliveries))->toBeFalse();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    expect(Schema::hasTable($channels))->toBeTrue()
        ->and(Schema::hasTable($deliveries))->toBeTrue();
});

it('rolls the receipt migration back without dropping messages', function (): void {
    $receipts = config('chatom.table_names.receipts');
    $messages = config('chatom.table_names.messages');

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    expect(Schema::hasTable($receipts))->toBeTrue()
        ->and(Schema::hasTable($messages))->toBeTrue();

    $migration = require dirname((new ReflectionClass(ChatomServiceProvider::class))->getFileName(), 2).'/database/migrations/2024_01_01_000012_create_chatom_receipts_table.php';
    $migration->down();

    expect(Schema::hasTable($receipts))->toBeFalse()
        ->and(Schema::hasTable($messages))->toBeTrue()
        ->and(collect(Schema::getIndexes($messages))->contains(
            fn (array $index): bool => ($index['unique'] ?? false) === true
                && in_array('client_message_id', $index['columns'], true),
        ))->toBeTrue();

    $migration->up();

    expect(Schema::hasTable($receipts))->toBeTrue()
        ->and(Schema::hasTable($messages))->toBeTrue();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});
