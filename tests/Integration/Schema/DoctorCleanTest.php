<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Services\ColumnShape;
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

    // SQLite cannot attest varchar lengths, decimals, indexes or foreign keys: only unverified findings remain there.
    $unverified = array_values(array_filter($proof, static fn (string $line): bool => preg_match('/^(column|index|foreign-key|object)-definition-unverified /', $line) === 1));

    expect(Harness::provable() ? $proof : array_diff($proof, $unverified))->toBe([])
        ->and(Harness::kinds())->toBe([]);
});

it('reports a matching schema for the complete fixture on supported catalogs', function (): void {
    [$code, $output] = Harness::command('chatom:schema:doctor', ['--space' => 'sales']);

    if (Harness::provable()) {
        expect($code)->toBe(0)->and($output)->toContain('The schema matches the applied migrations.');
    } else {
        expect($code)->toBe(1)->and($output)->toContain('unverified')
            ->toContain('the database cannot report (expected on SQLite)')
            ->not->toContain('schema difference');
    }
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

it('treats a column attribute outside the known set as unverified', function (): void {
    expect(ColumnShape::unsupported(['name' => 'x', 'type' => 'string', 'nullable' => false, 'virtualAs' => 'a + b']))->toBe(['virtualAs' => 'a + b'])
        ->and(ColumnShape::unsupported(['name' => 'x', 'type' => 'string', 'nullable' => false, 'length' => 8]))->toBe([]);
});
