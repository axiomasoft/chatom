<?php

declare(strict_types=1);

use Chatom\Repair\Internal\Services\RestoreRehearsal;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedSpaceDatabase::tearDown();
});

it('inventories a disposable connection and never migrates down', function (): void {
    IsolatedSpaceDatabase::register('restore_rehearse');
    $connection = DB::connection('restore_rehearse');
    Schema::connection('restore_rehearse')->create('chatom_restore_probe', function ($table): void {
        $table->string('id')->primary();
    });

    expect(Artisan::call('chatom:restore-rehearse', [
        '--database' => 'restore_rehearse',
        '--space' => 'default',
    ]))->toBe(0);

    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['connection'])->toBe('restore_rehearse')
        ->and($payload['tables'])->toContain('chatom_restore_probe')
        ->and(Schema::connection('restore_rehearse')->hasTable('chatom_restore_probe'))->toBeTrue();
});

it('refuses the live space connection', function (): void {
    $space = app(SpaceRegistry::class)->get('default');
    $live = DB::connection($space->connectionName());

    expect(fn () => app(RestoreRehearsal::class)->assertDisposable($space, $live))
        ->toThrow(InvalidArgumentException::class, 'restore_not_disposable');

    expect(Artisan::call('chatom:restore-rehearse', [
        '--database' => $space->connectionName(),
        '--space' => 'default',
    ]))->toBe(1);
});
