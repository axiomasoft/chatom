<?php

declare(strict_types=1);

use Chatom\Testkit\ContractSchema;
use Chatom\Tests\Fixtures\Contracts\WireNormalizer;

test('shared contract fixtures normalize identically on PHP (P02.4)', function (): void {
    $root = __DIR__.'/../Fixtures/Contracts';
    /** @var array{schema_version: string, fixtures: list<array{id: string, file: string, case: string}>, negative_controls?: list<array<string, mixed>>} $manifest */
    $manifest = json_decode((string) file_get_contents($root.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['schema_version'])->toBe('1');

    foreach ($manifest['fixtures'] as $entry) {
        $file = $root.'/'.$entry['file'];
        /** @var array{cases: array<string, array{input: array<string, mixed>, expected: array<string, mixed>}>} $document */
        $document = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $case = $document['cases'][$entry['case']] ?? null;
        expect($case)->not->toBeNull("Missing fixture case {$entry['case']} in {$entry['file']}");

        $actual = WireNormalizer::normalize($case['input']);
        expect($actual)->toEqual($case['expected'], $entry['id']);
    }
});

test('contract fixture negative control fails when expectation is mutated (P02.4)', function (): void {
    $root = __DIR__.'/../Fixtures/Contracts';
    /** @var array{negative_controls: list<array{mutate: array<string, mixed>, file: string, case: string}>} $manifest */
    $manifest = json_decode((string) file_get_contents($root.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $control = $manifest['negative_controls'][0];
    $file = $root.'/'.$control['file'];
    /** @var array{cases: array<string, array{input: array<string, mixed>, expected: array<string, mixed>}>} $document */
    $document = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $case = $document['cases'][$control['case']];
    $mutated = $case['expected'];
    foreach ($control['mutate'] as $key => $value) {
        $mutated[$key] = $value;
    }

    $actual = WireNormalizer::normalize($case['input']);
    expect($actual)->not->toEqual($mutated);
});

it('validates shared message fixtures as complete owned resources', function (): void {
    /** @var array{cases: array<string, array{expected: array<string, mixed>}>} $document */
    $document = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/Contracts/messages.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($document['cases'] as $case) {
        ContractSchema::assert('message', $case['expected']);
        $incomplete = $case['expected'];
        unset($incomplete['status']);
        expect(fn () => ContractSchema::assert('message', $incomplete))->toThrow(RuntimeException::class);
    }
});
