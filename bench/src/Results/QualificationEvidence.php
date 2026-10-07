<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use RuntimeException;

/** Recompute the release qualification verdict and bind it to the real comparator exit and selected revisions. */
final class QualificationEvidence
{
    /** @return list<float> */
    private static function samples(mixed $value): array
    {
        if (! is_array($value)) {
            throw new RuntimeException('Qualification samples must be an array.');
        }
        $samples = [];
        foreach ($value as $sample) {
            if (! is_numeric($sample)) {
                throw new RuntimeException('Qualification samples must be numeric.');
            }
            $samples[] = (float) $sample;
        }

        return $samples;
    }

    public const array PROFILES = ['D-UNREAD', 'D-REACTION-STORM', 'D-SEND-MANY', 'D-HISTORY'];

    /** @param array<string, mixed> $evidence */
    public static function check(array $evidence, int $actualExit, string $policy, string $base, string $head): void
    {
        $threshold = PairedPolicy::threshold($policy);
        $expected = self::PROFILES;
        sort($expected);
        $selected = is_array($evidence['selected_profiles'] ?? null) ? $evidence['selected_profiles'] : [];
        $profiles = is_array($evidence['profiles'] ?? null) ? $evidence['profiles'] : [];
        $found = array_keys($profiles);
        sort($selected);
        sort($found);

        if (($evidence['gate'] ?? null) !== 'pr' || ($evidence['policy'] ?? null) !== $policy
            || ($evidence['threshold'] ?? null) !== $threshold || $selected !== $expected || $found !== $expected
            || preg_match('/^[0-9a-f]{40}$/', $base) !== 1 || preg_match('/^[0-9a-f]{40}$/', $head) !== 1) {
            throw new RuntimeException('Qualification identity/policy/threshold/profiles mismatch.');
        }
        $exit = 0;
        foreach ($profiles as $id => $report) {
            $report = Values::record($report);
            $id = (string) $id;

            if (($report['commits'] ?? null) !== [$base, $head]) {
                throw new RuntimeException($id.': qualification revisions mismatch.');
            }
            $computed = Comparison::paired(self::samples($report['base_p95_ms'] ?? null), self::samples($report['head_p95_ms'] ?? null), $threshold, $policy);
            foreach (['ratio', 'delta_ms', 'spread'] as $field) {
                if (! isset($report[$field]) || ! is_numeric($report[$field]) || ! is_finite((float) $report[$field])
                    || abs($computed[$field] - (float) $report[$field]) > 1e-9) {
                    throw new RuntimeException($id.': inconsistent '.$field);
                }
            }

            if (count(is_array($report['outcomes'] ?? null) ? $report['outcomes'] : []) !== 7) {
                throw new RuntimeException($id.': seven outcome pairs required.');
            }
            foreach (is_array($report['outcomes'] ?? null) ? $report['outcomes'] : [] as $pair) {
                $pair = Values::record($pair);

                if (array_keys($pair) !== ['base', 'head']) {
                    throw new RuntimeException($id.': incomplete outcome pair.');
                }

                if ((is_array($pair['base']) ? ($pair['base']['cleanup_status'] ?? 'healthy') : 'healthy') !== 'healthy' || (is_array($pair['head']) ? ($pair['head']['cleanup_status'] ?? 'healthy') : 'healthy') !== 'healthy') {
                    $computed['status'] = 'FAIL';
                    $computed['exit'] = 1;
                }
            }

            if (($report['status'] ?? null) !== $computed['status'] || ($report['exit'] ?? null) !== $computed['exit']) {
                throw new RuntimeException($id.': inconsistent status/exit.');
            }

            if ($computed['exit'] === 1 || ($exit === 0 && $computed['exit'] === 78)) {
                $exit = $computed['exit'];
            }
        }

        if (($evidence['exit'] ?? null) !== $actualExit || $actualExit !== $exit) {
            throw new RuntimeException('Saved comparator exit differs from the real exit/verdict.');
        }

        if ($exit === 1) {
            throw new RuntimeException('Qualification rejected: regression or failed operation.');
        }
    }
}
