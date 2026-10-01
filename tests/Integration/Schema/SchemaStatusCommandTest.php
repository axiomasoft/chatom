<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    CompilesTestSpaces::reset();
    CompilesTestSpaces::bind($this->app);
    $this->directory = CompilesTestSpaces::directory($this->app);
    $this->app['migrator']->path($this->directory);
});

afterEach(function (): void {
    CompilesTestSpaces::reset();
    (new Filesystem)->deleteDirectory($this->directory);
});

/** @return array{0: int, 1: array<string, string>} exit code and migration => state */
function schemaStatus(array $options = []): array
{
    $code = Artisan::call('chatom:schema:status', ['--json' => true, '--space' => 'sales', ...$options]);
    $rows = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    return [$code, array_column($rows, 'state', 'migration')];
}

const SALES_STEP_NAMES = [
    'state' => '2026_10_01_000001_chatom_sales_core_create_space_state',
    'fixture' => '2026_10_01_000002_chatom_sales_core_create_fixture',
    'notes' => '2026_10_01_000301_chatom_sales_notes_create_notes',
];

it('reports missing files until sync, then pending, then applied', function (): void {
    [$code, $states] = schemaStatus();

    expect($code)->toBe(1)->and(array_unique($states))->toBe([SALES_STEP_NAMES['state'] => 'missing-file']);

    Artisan::call('chatom:schema:sync');
    [$code, $states] = schemaStatus();

    expect($code)->toBe(0)->and(array_unique(array_values($states)))->toBe(['pending']);

    Artisan::call('migrate', ['--path' => $this->directory, '--realpath' => true]);
    [$code, $states] = schemaStatus();

    expect($code)->toBe(0)->and(array_unique(array_values($states)))->toBe(['applied']);
});

it('reports a table dropped by hand as missing-object', function (): void {
    Artisan::call('chatom:schema:sync');
    Artisan::call('migrate', ['--path' => $this->directory, '--realpath' => true]);
    Schema::drop('sales_fixture');

    [$code, $states] = schemaStatus(['--space' => 'sales']);

    expect($code)->toBe(1)
        ->and($states[SALES_STEP_NAMES['fixture']])->toBe('missing-object')
        ->and($states[SALES_STEP_NAMES['state']])->toBe('applied');
});

it('reports a table created by hand under a pending step as unexpected-object', function (): void {
    Artisan::call('chatom:schema:sync');
    Schema::create('sales_notes', static function (Blueprint $table): void {
        $table->string('id');
    });

    [$code, $states] = schemaStatus(['--space' => 'sales']);

    expect($code)->toBe(1)
        ->and($states[SALES_STEP_NAMES['notes']])->toBe('unexpected-object')
        ->and($states[SALES_STEP_NAMES['state']])->toBe('pending');
});

it('reports a deleted file as applied-without-file and a stray chatom file as orphaned', function (): void {
    Artisan::call('chatom:schema:sync');
    Artisan::call('migrate', ['--path' => $this->directory, '--realpath' => true]);
    unlink($this->directory.'/'.SALES_STEP_NAMES['notes'].'.php');
    file_put_contents($this->directory.'/2026_10_01_000999_chatom_sales_ghost_create_x.php', '<?php return null;');

    [$code, $states] = schemaStatus(['--space' => null]);

    expect($code)->toBe(1)
        ->and($states[SALES_STEP_NAMES['notes']])->toBe('applied-without-file')
        ->and($states['2026_10_01_000999_chatom_sales_ghost_create_x'])->toBe('orphaned');
});
