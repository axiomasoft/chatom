<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Fuzz;

/** Environment seed and case count for the in-repo fuzz generator. */
final class Seed
{
    public const int DEFAULT = 20261003;

    public const int DEFAULT_CASES = 300;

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
            return self::DEFAULT_CASES;
        }

        return max(1, (int) $raw);
    }
}
