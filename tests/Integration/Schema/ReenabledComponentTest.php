<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/** D13: enabling a module whose steps already ran again finds its table and journal rows and repeats nothing. */
it('finds the installed component of an enabled module and runs none of its steps twice', function (): void {
    $before = DB::table('migrations')->pluck('migration')->all();

    Artisan::call('migrate');
    Artisan::call('chatom:schema:status', ['--json' => true]);
    $states = array_column(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'state', 'migration');

    expect(DB::table('migrations')->pluck('migration')->all())->toBe($before)
        ->and(Schema::hasTable('chatom_attachments'))->toBeTrue()
        ->and($states['2026_10_01_000101_chatom_default_attachments_create_attachments'])->toBe('applied')
        ->and(array_unique(array_values($states)))->toBe(['applied']);
    ConformanceProofControl::verify('tests/Integration/Schema/ReenabledComponentTest.php::finds the installed component of an enabled module and runs none of its steps twice', 'schema-reenabled-component/v1', [
        'journal_unchanged' => DB::table('migrations')->pluck('migration')->all() === $before, 'attachments_table' => Schema::hasTable('chatom_attachments'),
        'attachments_state' => $states['2026_10_01_000101_chatom_default_attachments_create_attachments'], 'distinct_states' => array_values(array_unique(array_values($states))),
        'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});
