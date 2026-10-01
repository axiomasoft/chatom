<?php

declare(strict_types=1);

use Chatom\Tests\Fixtures\Schema\FailingStep;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const BROKEN_MIGRATION = '2026_10_01_000501_chatom_sales_broken_create_broken';

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app);
});

afterEach(function (): void {
    FailingStep::$failing = false;
    Harness::shutdown($this->directory);
});

it('leaves a predictable state when a step fails after creating its table', function (): void {
    FailingStep::$failing = true;
    $error = null;

    try {
        Harness::migrate($this->directory);
    } catch (Throwable $exception) {
        $error = $exception;
    }

    expect($error)->not->toBeNull()
        ->and(DB::table('migrations')->where('migration', BROKEN_MIGRATION)->exists())->toBeFalse();

    // Where Laravel wraps DDL in a transaction (PostgreSQL) the whole step rolls back; MySQL and SQLite keep the half-built table (E1/E2).
    expect(Schema::hasTable('sales_broken'))->toBe(! DB::connection('testing')->getSchemaGrammar()->supportsSchemaTransactions());
});

it('refuses repair of the half-built step and migrates again after the manual clean-up', function (): void {
    FailingStep::$failing = true;

    try {
        Harness::migrate($this->directory);
    } catch (Throwable) {
    }

    FailingStep::$failing = false;
    $options = ['--space' => 'sales', '--component' => 'broken', '--step' => '2026_10_01_000501_create_broken'];

    if (Schema::hasTable('sales_broken')) {
        $conflict = null;

        try {
            Harness::migrate($this->directory);
        } catch (Throwable $exception) {
            $conflict = $exception;
        }

        expect($conflict?->getMessage())->toContain('chatom:schema:repair');

        [$code, $output] = Harness::command('chatom:schema:repair', $options);

        expect($code)->toBe(1)->and($output)->toContain('does not match the database')
            ->and(DB::table('migrations')->where('migration', BROKEN_MIGRATION)->exists())->toBeFalse();

        Schema::drop('sales_broken');
    }

    expect(Harness::migrate($this->directory))->toBe(0)
        ->and(Schema::hasTable('sales_broken'))->toBeTrue()
        ->and(DB::table('migrations')->where('migration', BROKEN_MIGRATION)->exists())->toBeTrue()
        ->and(Harness::kinds())->toBe([]);
});
