<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use Closure;
use RuntimeException;

/** A healthy sweep proves deletion of its original blobs, as well as cleanup of staging rows. */
final class SweepEvidence
{
    /** @param array<string, mixed> $result
     * @param  Closure(string): bool  $exists
     */
    public static function check(array $result, Closure $exists): void
    {
        ResultFile::assertValid($result);

        if ($result['profile']['id'] !== 'D-SWEEP' || ResultFile::cleanup($result) === null
            || ResultFile::cleanup($result)['cleanup_status'] !== 'healthy') {
            throw new RuntimeException('Sweep requires a healthy command exit, pending and cleanup outcome.');
        }
        foreach ($result['reps'] as $rep) {
            $keys = $rep['outcome']['staging_keys'] ?? [];

            if (count($keys) !== ($result['profile']['params']['staging_rows'] ?? null) || $keys === [] || count(array_unique($keys)) !== count($keys)) {
                throw new RuntimeException('Missing or incomplete original staging blob inventory.');
            }
            foreach ($keys as $key) {
                if (! is_string($key) || ! str_starts_with($key, 'chatom/bench-staging/') || str_contains($key, '..') || str_contains($key, '\\')) {
                    throw new RuntimeException('Unsafe staging inventory key.');
                }

                if ($exists($key)) {
                    throw new RuntimeException('Original staging blob still exists: '.$key);
                }
            }
        }
    }
}
