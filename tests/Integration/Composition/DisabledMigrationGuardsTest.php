<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Migrations\StepMigration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('still rejects an unknown migration identity with an unrelated disabled plugin', function (string $space, string $component, string $step, SchemaStateException $expected): void {
    ChatomConfig::set('chatom.plugins.disabled', ['chatom.webhooks']);
    $journal = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
    $migration = new class($space, $component, $step) extends StepMigration
    {
        public function __construct(string $space, string $component, string $step)
        {
            $this->space = $space;
            $this->component = $component;
            $this->step = $step;
        }
    };

    expect(fn () => $migration->up())->toThrow(SchemaStateException::class, $expected->getMessage())
        ->and(DB::table('migrations')->orderBy('migration')->pluck('migration')->all())->toBe($journal);
})->with([
    'unknown space' => ['ghost', 'core', 'typo', SchemaStateException::unknownSpace('ghost', 'core/typo')],
    'unknown component' => ['default', 'ghost', 'typo', SchemaStateException::componentUnavailable('default', 'ghost', 'typo')],
    'unknown step' => ['default', 'core', 'typo', SchemaStateException::unknownStep('core', 'typo')],
]);
