<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Support\StoredValue;

it('preserves scalar driver coercions including zero false and null', function (mixed $input, string $string, int $integer): void {
    expect(StoredValue::string($input))->toBe($string)
        ->and(StoredValue::integer($input))->toBe($integer);
})->with([
    'null' => [null, '', 0],
    'false' => [false, '', 0],
    'true' => [true, '1', 1],
    'integer zero' => [0, '0', 0],
    'string zero' => ['0', '0', 0],
    'numeric string' => ['42', '42', 42],
    'negative' => [-5, '-5', -5],
    'decimal' => [2.5, '2.5', 2],
]);

it('preserves stringable identifiers', function (): void {
    $id = new class implements Stringable
    {
        public function __toString(): string
        {
            return '42';
        }
    };
    expect(StoredValue::string($id))->toBe('42');
});

it('refuses nonscalar driver data rather than creating an identifier from an array', function (mixed $value): void {
    expect(fn () => StoredValue::string($value))->toThrow(UnexpectedValueException::class)
        ->and(fn () => StoredValue::integer($value))->toThrow(UnexpectedValueException::class);
})->with(['array' => [[]], 'object' => [new stdClass]]);

it('retains the native model key type when building typed identifiers', function (): void {
    expect(StoredValue::key(42))->toBe(42)
        ->and(StoredValue::key('42'))->toBe('42')
        ->and(fn () => StoredValue::key(null))->toThrow(TypeError::class)
        ->and(fn () => StoredValue::key(false))->toThrow(TypeError::class);
});
