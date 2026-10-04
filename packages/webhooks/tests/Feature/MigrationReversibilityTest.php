<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reversibility of the schema steps is checked WITHOUT RefreshDatabase on
 * purpose: that trait wraps each test in a transaction, and SQLite refuses to
 * VACUUM (which migrate:fresh issues) inside one. Here migrate runs outside any
 * transaction, so rollback/fresh exercise the real down() methods.
 */
function defaultSpaceTable(string $logical): string
{
    return app(CompiledSchema::class)->space('default')->table($logical);
}

it('rolls every default-space table back via down() then rebuilds via fresh', function (): void {
    $channels = defaultSpaceTable('channels');
    $deliveries = defaultSpaceTable('webhook_deliveries');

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
    $receipts = defaultSpaceTable('receipts');
    $messages = defaultSpaceTable('messages');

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

it('discards old private grants and never restores them when the egress step rolls back', function (): void {
    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    $runner = app(SchemaStepRunner::class);
    $step = '2026_10_03_000203_replace_private_network_flag';
    $table = defaultSpaceTable('webhook_endpoints');
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
        'signing_secret' => 'whsec_Ab8lCxVN4OFOpERvv975nwZZGTbZKmUIYkHT/ogXPE8=', 'egress_profile' => 'corp',
    ]);

    $runner->down('default', 'webhooks', $step);
    expect(Schema::hasColumn($table, 'egress_profile'))->toBeFalse()
        ->and((bool) DB::table($table)->where('id', $endpoint->getKey())->value('allow_private_network'))->toBeFalse();
    DB::table($table)->where('id', $endpoint->getKey())->update(['allow_private_network' => true]);

    $runner->up('default', 'webhooks', $step);
    expect(Schema::hasColumn($table, 'allow_private_network'))->toBeFalse()
        ->and(DB::table($table)->where('id', $endpoint->getKey())->value('egress_profile'))->toBeNull();
});
