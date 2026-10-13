<?php

declare(strict_types=1);

use Chatom\Tests\Support\Fuzz\Gen;
use Chatom\Tests\Support\Fuzz\Seed;

/** Runs the callback with the given environment, then puts the previous values back. */
function withFuzzEnvironment(array $values, callable $callback): mixed
{
    $previous = array_map(fn (string $name): string|false => getenv($name), array_keys($values));

    foreach ($values as $name => $value) {
        $value === null ? putenv($name) : putenv("{$name}={$value}");
    }

    try {
        return $callback();
    } finally {
        foreach (array_keys($values) as $index => $name) {
            $previous[$index] === false ? putenv($name) : putenv("{$name}={$previous[$index]}");
        }
    }
}

it('runs the first cases of the full sequence on a pull request, and all of them when the full seeds are asked for', function (): void {
    $builder = static fn (Gen $gen): array => [$gen->int(0, 1_000_000), $gen->int(0, 255)];
    $pullRequest = Gen::cases(Seed::DEFAULT, Seed::PR_CASES, $builder);
    $full = Gen::cases(Seed::DEFAULT, Seed::FULL_CASES, $builder);

    expect(array_slice($full, 0, Seed::PR_CASES, true))->toBe($pullRequest)
        ->and(Seed::PR_CASES)->toBeLessThan(Seed::FULL_CASES);
});

it('takes the case count from the environment: PR size, full size, or an explicit number', function (): void {
    expect(withFuzzEnvironment(['CHATOM_FUZZ_CASES' => null, 'CHATOM_FULL_SEEDS' => null], Seed::cases(...)))->toBe(Seed::PR_CASES)
        ->and(withFuzzEnvironment(['CHATOM_FUZZ_CASES' => null, 'CHATOM_FULL_SEEDS' => '1'], Seed::cases(...)))->toBe(Seed::FULL_CASES)
        ->and(withFuzzEnvironment(['CHATOM_FUZZ_CASES' => null, 'CHATOM_FULL_SEEDS' => '0'], Seed::cases(...)))->toBe(Seed::PR_CASES)
        ->and(withFuzzEnvironment(['CHATOM_FUZZ_CASES' => '7', 'CHATOM_FULL_SEEDS' => '1'], Seed::cases(...)))->toBe(7);
});
