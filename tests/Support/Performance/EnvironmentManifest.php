<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Performance;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

/**
 * Pin of the run that produced a QRY-* number. Absolute SLOs are not stored here.
 *
 * @phpstan-type Manifest array{
 *     commit: string,
 *     php: string,
 *     laravel: string,
 *     driver: string,
 *     database: string,
 *     id_strategy: string,
 *     package_profile: string,
 *     dataset: string
 * }
 */
final class EnvironmentManifest
{
    /**
     * @return Manifest
     */
    public static function capture(string $dataset): array
    {
        $commit = trim((string) shell_exec('git rev-parse HEAD 2>/dev/null'));

        return [
            'commit' => $commit !== '' ? $commit : 'unknown',
            'php' => PHP_VERSION,
            'laravel' => Application::VERSION,
            'driver' => DB::getDriverName(),
            'database' => (string) (DB::connection()->getDatabaseName() ?? ''),
            'id_strategy' => (string) config('chatom.ids.default', 'uuid7'),
            'package_profile' => 'chatom-full-testbench',
            'dataset' => $dataset,
        ];
    }
}
