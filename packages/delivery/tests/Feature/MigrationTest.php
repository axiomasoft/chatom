<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

it('runs the package migrations on a fresh database', function (): void {
    expect(Artisan::call('migrate:fresh'))->toBe(0);

    foreach (['chatom_outbox', 'chatom_webhook_deliveries', 'chatom_webhook_endpoints'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
});
