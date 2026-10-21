<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * Reversibility of the schema steps is checked WITHOUT RefreshDatabase on
 * purpose: that trait wraps each test in a transaction, and SQLite refuses to
 * VACUUM (which migrate:fresh issues) inside one. Here migrate runs outside any
 * transaction, so rollback/fresh exercise the real down() methods.
 */
function webhooksMigrationTable(string $logical): string
{
    return app(CompiledSchema::class)->space('default')->table($logical);
}

it('rolls every default-space table back via down() then rebuilds via fresh', function (): void {
    $channels = webhooksMigrationTable('channels');
    $deliveries = webhooksMigrationTable('webhook_deliveries');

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

it('rolls the receipt step back without dropping messages', function (): void {
    $receipts = webhooksMigrationTable('receipts');
    $messages = webhooksMigrationTable('messages');

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    expect(Schema::hasTable($receipts))->toBeTrue()
        ->and(Schema::hasTable($messages))->toBeTrue();

    $step = collect(app(CompiledSchema::class)->plan('default'))->first(static fn ($planned): bool => str_ends_with($planned->step, '_create_receipts'));
    $runner = app(SchemaStepRunner::class);
    $runner->down($step->space, $step->component, $step->step);

    expect(Schema::hasTable($receipts))->toBeFalse()
        ->and(Schema::hasTable($messages))->toBeTrue()
        ->and(collect(Schema::getIndexes($messages))->contains(
            fn (array $index): bool => ($index['unique'] ?? false) === true
                && in_array('client_message_id', $index['columns'], true),
        ))->toBeTrue();

    $runner->up($step->space, $step->component, $step->step);

    expect(Schema::hasTable($receipts))->toBeTrue()
        ->and(Schema::hasTable($messages))->toBeTrue();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

it('creates endpoints with a nullable egress profile and no private-network flag', function (): void {
    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    $table = webhooksMigrationTable('webhook_endpoints');

    expect(Schema::hasColumn($table, 'egress_profile'))->toBeTrue()
        ->and(Schema::hasColumn($table, 'allow_private_network'))->toBeFalse();
});
