<?php

declare(strict_types=1);

use Chatom\Testkit\ContractSchema;

it('accepts JSON scalar, collection and object payloads at the schema boundary', function (mixed $value): void {
    ContractSchema::assertDefinition(true, $value);
    expect(fn () => ContractSchema::assertDefinition(false, $value))->toThrow(RuntimeException::class);
})->with([null, true, 42, 'text', [[1, ['nested' => false]]], [(object) ['nested' => null]]]);

it('reports a malformed schema separately from an invalid payload', function (): void {
    expect(fn () => ContractSchema::assertDefinition([], null))
        ->toThrow(RuntimeException::class, 'invalid schema definition');
});
