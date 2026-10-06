<?php

declare(strict_types=1);

use Chatom\Bench\Results\Budget;
use Chatom\Tests\Support\Performance\QueryBudget;

it('ceils the median times one and a half', function (): void {
    expect(Budget::ceiling([4]))->toBe(6)
        ->and(Budget::ceiling([3, 5]))->toBe(6)
        ->and(Budget::ceiling([0]))->toBe(1);
});

it('agrees with the performance suite formula', function (array $series): void {
    expect(Budget::ceiling($series))->toBe(QueryBudget::ceiling($series));
})->with([
    'single' => [[7]],
    'odd' => [[3, 9, 5]],
    'even' => [[2, 4, 6, 8]],
    'repeated' => [[5, 5, 5, 5, 5]],
    'wide' => [[1, 100, 3, 40, 12, 7]],
]);

it('rejects an empty series', function (): void {
    Budget::ceiling([]);
})->throws(InvalidArgumentException::class);
