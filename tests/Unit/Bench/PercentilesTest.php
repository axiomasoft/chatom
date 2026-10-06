<?php

declare(strict_types=1);

use Chatom\Bench\Results\Percentiles;

it('computes the nearest-rank percentile', function (): void {
    expect(Percentiles::of([5, 1, 4, 2, 3], 50))->toBe(3.0)
        ->and(Percentiles::of(range(1, 100), 95))->toBe(95.0)
        ->and(Percentiles::of(range(1, 100), 99))->toBe(99.0)
        ->and(Percentiles::of([7], 99))->toBe(7.0)
        ->and(Percentiles::of([3, 9], 0))->toBe(3.0)
        ->and(Percentiles::of([3, 9], 100))->toBe(9.0);
});

it('does not depend on input order', function (): void {
    $values = range(1, 100);
    shuffle($values);

    expect(Percentiles::of($values, 95))->toBe(95.0);
});

it('rejects an empty series', function (): void {
    Percentiles::of([], 50);
})->throws(InvalidArgumentException::class);

it('computes the median of odd and even series', function (): void {
    expect(Percentiles::median([3, 1, 2]))->toBe(2.0)
        ->and(Percentiles::median([4, 1, 3, 2]))->toBe(2.5);
});

it('rejects an empty median series', function (): void {
    Percentiles::median([]);
})->throws(InvalidArgumentException::class);
