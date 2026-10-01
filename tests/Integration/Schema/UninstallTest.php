<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app);
    Harness::migrate($this->directory);
});

afterEach(fn () => Harness::shutdown($this->directory));

it('refuses to uninstall a component an applied component depends on', function (): void {
    [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'core', '--force' => true]);

    expect($code)->toBe(1)->and($output)->toContain('depends on [core]')->and(Schema::hasTable('sales_fixture'))->toBeTrue();
});

it('refuses without --force when the run is not interactive', function (): void {
    [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'notes', '--no-interaction' => true]);

    expect($code)->toBe(1)->and($output)->toContain('pass --force')->and(Schema::hasTable('sales_notes'))->toBeTrue();
});

it('drops only the tables of the component and forgets its journal rows', function (): void {
    [$code] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'rich', '--force' => true]);

    expect($code)->toBe(0)
        ->and(Schema::hasTable('sales_rich'))->toBeFalse()
        ->and(Schema::hasTable('sales_fixture'))->toBeTrue()
        ->and(DB::table('migrations')->where('migration', 'like', '%_chatom_sales_rich_%')->count())->toBe(0)
        ->and(DB::table('migrations')->where('migration', 'like', '%_chatom_sales_core_%')->count())->toBe(2);
});

it('uninstalls the core last: its steps go down in reverse order once no dependent is applied', function (): void {
    Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'notes', '--force' => true]);
    Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'rich', '--force' => true]);
    Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'broken', '--force' => true]);
    [$code] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'core', '--force' => true]);

    expect($code)->toBe(0)
        ->and(Schema::hasTable('sales_fixture'))->toBeFalse()
        ->and(Schema::hasTable('sales_space_state'))->toBeFalse()
        ->and(DB::table('migrations')->where('migration', 'like', '%_chatom_sales_%')->count())->toBe(0);
});

it('succeeds with nothing to do for a component without applied steps', function (): void {
    Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'rich', '--force' => true]);
    [$code, $output] = Harness::command('chatom:schema:uninstall', ['--space' => 'sales', '--component' => 'rich', '--force' => true]);

    expect($code)->toBe(0)->and($output)->toContain('no applied steps');
});
