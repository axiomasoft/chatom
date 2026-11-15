<?php

declare(strict_types=1);

use Chatom\Support\Internal\KeyShape;

it('binds bigint keys exactly without normalizing a noncanonical spelling', function (): void {
    expect(KeyShape::bind('bigint', '9007199254740993'))->toBe(9007199254740993)
        ->and(KeyShape::bind('bigint', '+1'))->toBe('+1')
        ->and(KeyShape::bind('bigint', ' 1'))->toBe(' 1')
        ->and(KeyShape::bind('bigint', '01'))->toBe('01')
        ->and(KeyShape::bind('uuid7', '1'))->toBe('1');
});

it('accepts only the canonical, in-range spelling of a bigint key', function (string $id, bool $accepted): void {
    expect(KeyShape::accepts('bigint', $id))->toBe($accepted);
})->with([
    ['0', true],
    ['1', true],
    ['9223372036854775807', true],
    ['0009223372036854775807', false],
    ['01', false],
    ['00', false],
    ['+1', false],
    ['1abc', false],
    [' 1', false],
    ["1\n", false],
    ['9223372036854775808', false],
    ['18446744073709551615', false],
    [str_repeat('9', 128), false],
    ['', false],
    ['-1', false],
    ['1e2', false],
]);

it('accepts uuid and ulid keys by shape and canonical case only', function (string $strategy, string $id, bool $accepted): void {
    expect(KeyShape::accepts($strategy, $id))->toBe($accepted);
})->with([
    ['uuid7', '0192f3a4-5b6c-7d8e-9f01-23456789abcd', true],
    ['uuid7', '0192f3a4-5b6c-7d8e-9f01-23456789abc', false],
    ['uuid7', '1', false],
    ['uuid7', '0192F3A4-5B6C-7D8E-9F01-23456789ABCD', false],
    ['uuid7', '0192f3a4-5b6c-7d8e-9f01-23456789abcD', false],
    ['ulid', '01J9Z3QK8M4N5P6Q7R8S9T0V1W', true],
    ['ulid', '01J9Z3QK8M4N5P6Q7R8S9T0V1', false],
    ['ulid', '1', false],
    ['ulid', '01j9z3qk8m4n5p6q7r8s9t0v1w', false],
    ['ulid', '01J9Z3QK8M4N5P6Q7R8S9T0V1w', false],
]);
