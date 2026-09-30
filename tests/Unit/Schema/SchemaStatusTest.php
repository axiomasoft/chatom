<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaStatus;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Chatom\Tests\Fixtures\Schema\FixtureStep;

it('classifies every step by journal and files and reports orphaned chatom migrations', function (): void {
    $compiled = (new SchemaCompiler)->compile(
        array_map(
            static fn (int $n): FixtureComponent => new FixtureComponent("c{$n}", ["t{$n}"], ["2026_10_01_00000{$n}_create_t{$n}" => FixtureStep::class]),
            [1, 2, 3, 4],
        ),
        [new SchemaSpace('crm', false, 'app', '', IdStrategy::Uuid7, 'crm')],
        ['app' => 'sqlite::memory:@app'],
    );
    [$s1, $s2, $s3, $s4] = array_map(static fn ($step): string => $step->migration, $compiled->plan('crm'));
    $orphan = '2026_10_01_000099_chatom_old_core_create_legacy';

    $rows = (new SchemaStatus)->rows($compiled, [$s1, $s2, $orphan], [$s1 => 'f', $s3 => 'f', $orphan => 'f']);
    $states = array_column($rows, 'state', 'migration');

    expect($states[$s1])->toBe('applied')
        ->and($states[$s2])->toBe('applied-without-file')
        ->and($states[$s3])->toBe('pending')
        ->and($states[$s4])->toBe('missing-file')
        ->and($states[$orphan])->toBe('orphaned');
});
