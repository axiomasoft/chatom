<?php

declare(strict_types=1);

use Chatom\Support\Internal\Values;
use Illuminate\Container\Container;

it('preserves scalar and null string conversions at framework boundaries', function (mixed $input, string $output): void {
    expect(Values::string($input))->toBe($output);
})->with([
    'null' => [null, ''], 'false' => [false, ''], 'true' => [true, '1'],
    'zero' => [0, '0'], 'string zero' => ['0', '0'], 'empty' => ['', ''],
    'numeric string' => ['01', '01'], 'float' => [1.5, '1.5'],
]);

it('preserves integer conversions of numeric strings, null and boolean flags', function (): void {
    expect(Values::integer('01'))->toBe(1)
        ->and(Values::integer('-2'))->toBe(-2)
        ->and(Values::integer(false))->toBe(0)
        ->and(Values::integer(null))->toBe(0);
});

it('preserves open nested records and numeric PHP array keys', function (): void {
    $record = ['nested' => ['opaque' => false], 'zero' => 0, 7 => null];
    expect(Values::record($record))->toBe($record);
});

it('refuses structured values where a scalar is required', function (): void {
    expect(fn () => Values::string(['unexpected']))->toThrow(UnexpectedValueException::class)
        ->and(fn () => Values::integer(new stdClass))->toThrow(UnexpectedValueException::class)
        ->and(fn () => Values::record(false))->toThrow(UnexpectedValueException::class);
});

it('allows a replacement implementation of the same container contract', function (): void {
    $container = new Container;
    $replacement = new DateTime('2026-10-07');
    $container->instance(DateTimeImmutable::class, $replacement);

    expect(Values::makeAs($container, DateTimeImmutable::class, DateTimeInterface::class))->toBe($replacement);
    $container->instance(DateTimeImmutable::class, new stdClass);
    expect(fn () => Values::makeAs($container, DateTimeImmutable::class, DateTimeInterface::class))
        ->toThrow(UnexpectedValueException::class);
});
