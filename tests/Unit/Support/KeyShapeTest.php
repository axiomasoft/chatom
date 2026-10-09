<?php

declare(strict_types=1);

use Chatom\Support\Internal\KeyShape;

it('bounds numeric lookup keys before PostgreSQL can reject the bigint parameter', function (string $id, bool $accepted): void {
    expect(KeyShape::accepts('bigint', $id))->toBe($accepted);
})->with([
    ['0', true],
    ['1', true],
    ['9223372036854775807', true],
    ['0009223372036854775807', true],
    ['9223372036854775808', false],
    ['18446744073709551615', false],
    [str_repeat('9', 128), false],
    ['', false],
    ['-1', false],
    ['1e2', false],
]);
