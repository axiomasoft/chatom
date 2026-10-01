<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const PROOF_MIGRATION = '2026_10_01_000601_chatom_sales_proof_create_proof';

const PROOF_OPTIONS = ['--space' => 'sales', '--component' => 'proof', '--step' => '2026_10_01_000601_create_proof'];

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app, CompilesTestSpaces::proofComponents());
    Harness::migrate($this->directory);
    DB::table('migrations')->where('migration', PROOF_MIGRATION)->delete();
});

afterEach(fn () => Harness::shutdown($this->directory));

it('records the journal row of a step whose provable objects all match', function (): void {
    [$code, $output] = Harness::command('chatom:schema:repair', PROOF_OPTIONS);
    $recorded = DB::table('migrations')->where('migration', PROOF_MIGRATION)->exists();

    if (Harness::provable()) {
        expect($code)->toBe(0)->and($recorded)->toBeTrue();
    } else {
        expect($code)->toBe(1)->and($output)->toContain('unverified')->and($recorded)->toBeFalse();
    }
});

it('refuses a column whose length differs and writes nothing', function (): void {
    if (! Harness::provable()) {
        $this->markTestSkipped('lengths are attested on PostgreSQL and MySQL only');
    }

    Schema::table('sales_proof', static fn (Blueprint $table) => $table->string('label', 64)->change());

    [$code, $output] = Harness::command('chatom:schema:repair', PROOF_OPTIONS);

    expect($code)->toBe(1)->and($output)->toContain('column-type sales_proof.label')
        ->and(DB::table('migrations')->where('migration', PROOF_MIGRATION)->exists())->toBeFalse();
});
