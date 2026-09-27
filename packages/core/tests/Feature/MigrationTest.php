<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

it('runs the package migrations on a fresh database', function (): void {
    expect(Artisan::call('migrate:fresh'))->toBe(0);

    foreach (['chatom_audit_records', 'chatom_channels', 'chatom_members', 'chatom_mentions', 'chatom_messages', 'chatom_pins', 'chatom_reactions', 'chatom_receipts'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
});
