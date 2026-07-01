<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * Reversibility of the package migrations is checked WITHOUT RefreshDatabase on
 * purpose: that trait wraps each test in a transaction, and SQLite refuses to
 * VACUUM (which migrate:fresh issues) inside one. Here migrate runs outside any
 * transaction, so rollback/fresh exercise the real down() methods.
 */
it('rolls every default-panel table back via down() then rebuilds via fresh', function (): void {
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
