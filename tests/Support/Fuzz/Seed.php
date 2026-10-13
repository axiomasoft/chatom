<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Fuzz;

/**
 * Environment seed and case count for the in-repo fuzz generator.
 *
 * The seed is fixed, so a run replays the same examples everywhere. A pull request runs the first PR_CASES of them;
 * the nightly run and the run before a release set CHATOM_FULL_SEEDS=1 for all FULL_CASES, a superset of the same
 * sequence. CHATOM_FUZZ_CASES overrides both.
 */
final class Seed
{
    public const int DEFAULT = 20261003;

    public const int PR_CASES = 100;

    public const int FULL_CASES = 300;

    public static function value(): int
    {
        $raw = getenv('CHATOM_FUZZ_SEED');

        if (! is_string($raw) || $raw === '' || ! preg_match('/^\d+$/', $raw)) {
            return self::DEFAULT;
        }

        return (int) $raw;
    }

    public static function cases(): int
    {
        $raw = getenv('CHATOM_FUZZ_CASES');

        if (! is_string($raw) || $raw === '' || ! preg_match('/^\d+$/', $raw)) {
            return getenv('CHATOM_FULL_SEEDS') === '1' ? self::FULL_CASES : self::PR_CASES;
        }

        return max(1, (int) $raw);
    }
}
