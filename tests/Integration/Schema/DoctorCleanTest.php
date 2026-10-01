<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->directory = Harness::boot($this->app);
    Harness::migrate($this->directory);
});

afterEach(fn () => Harness::shutdown($this->directory));

it('reports no structural finding after a clean migrate on any driver', function (): void {
    [$code, $lines] = Harness::doctor();

    expect(Harness::kinds())->toBe([]);

    if (! Harness::provable()) {
        // DA-03: shapes without catalog proof are reported as unverified and never count as doctor = 0.
        expect($code)->toBe(1)->and($lines)->not->toBe([]);
    }
});

it('proves the provable table clean (no finding for it, none unverified) where the catalog is covered', function (): void {
    Harness::shutdown($this->directory);
    $this->directory = Harness::boot($this->app, CompilesTestSpaces::proofComponents());
    Harness::migrate($this->directory);

    [, $lines] = Harness::doctor();
    $proof = array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, 'sales_proof')));

    // SQLite cannot attest varchar lengths or index modifiers: only those two unverified findings remain there.
    expect($proof)->toBe(Harness::provable() ? [] : [
        'column-definition-unverified sales_proof.label',
        'index-definition-unverified sales_proof.sales_proof_label_idx',
    ])->and(Harness::kinds())->toBe([]);
});

it('never reports findings=0 for a space with a primary key until its modifiers are proven', function (): void {
    [$code, $output] = Harness::command('chatom:schema:doctor', ['--space' => 'sales']);

    expect($code)->toBe(1)->and($output)->toContain('index-definition-unverified')->and($output)->not->toContain('findings=0');
});

it('is read-only', function (): void {
    $writes = [];
    DB::listen(static function ($query) use (&$writes): void {
        if (! preg_match('/^\s*(select|pragma|with|show|set\s+search_path)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    Harness::doctor();

    expect($writes)->toBe([]);
});
