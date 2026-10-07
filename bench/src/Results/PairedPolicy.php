<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use Chatom\Bench\Direct\ProfileCatalog;
use RuntimeException;

/** Shared fail-fast contract for the launcher, comparison CLI and saved qualification evidence. */
final class PairedPolicy
{
    public static function threshold(string $policy, mixed $value = null): float
    {
        if (! in_array($policy, ['pr', 'qualification'], true)) {
            throw new RuntimeException('Unknown paired policy. Use pr or qualification.');
        }
        $value ??= $policy === 'qualification' ? 0.05 : 0.20;

        if (! is_numeric($value) || ! is_finite((float) $value)
            || ($policy === 'pr' ? (float) $value < 0.20 : (float) $value !== 0.05)) {
            throw new RuntimeException('PR threshold must be finite >= 0.20; qualification requires exactly 0.05.');
        }

        return (float) $value;
    }

    /** @return list<string> */
    public static function profiles(?string $value = null): array
    {
        $profiles = $value === null ? Comparison::SMOKE_PROFILES : explode(',', $value);
        $direct = array_column(array_filter(ProfileCatalog::load()->all(), static fn (array $p): bool => $p['driver'] === 'direct'), 'id');

        if (count($profiles) !== count(array_unique($profiles)) || array_diff($profiles, $direct) !== []) {
            throw new RuntimeException('Profiles must be a nonempty explicit list of distinct known direct profiles.');
        }

        return $profiles;
    }
}
