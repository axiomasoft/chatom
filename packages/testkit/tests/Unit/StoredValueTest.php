<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Support\StoredValue;

it('keeps scalar identifiers and refuses compound storage input', function (): void {
    expect(StoredValue::string(0))->toBe('0')
        ->and(StoredValue::integer('42'))->toBe(42)
        ->and(StoredValue::map(['cursor' => '42']))->toBe(['cursor' => '42'])
        ->and(fn () => StoredValue::string(['secret' => 'value']))->toThrow(UnexpectedValueException::class)
        ->and(fn () => StoredValue::map([0 => 'value']))->toThrow(UnexpectedValueException::class);
});
