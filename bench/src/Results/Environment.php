<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use Illuminate\Database\Connection;
use Throwable;

/**
 * The measurement environment.
 *
 * @phpstan-import-type ResultEnvironment from ResultFile
 */
final class Environment
{
    /** @return ResultEnvironment */
    public static function collect(Connection $db, int $workers): array
    {
        $environment = [
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'postgres' => self::server($db),
            'host' => self::host(),
            'limits' => getenv('BENCH_LIMITS_MODE') === 'service'
                ? ['runner' => ['cpus' => self::host()['cpus'], 'mem' => 'shared host; service containers without compose quotas']]
                : ComposeLimits::read(),
            'workers' => $workers,
            'opcache' => (bool) ini_get('opcache.enable_cli'),
            'profiler' => getenv('BENCH_PROFILE') === '1' ? 'excimer' : null,
        ];

        $children = getenv('PHP_FPM_PM_MAX_CHILDREN');

        if (is_string($children) && ctype_digit($children)) {
            $environment['fpm_max_children'] = (int) $children;
        }

        $valkey = self::valkey();

        if ($valkey !== null) {
            $environment['valkey'] = $valkey;
        }

        return $environment;
    }

    /** @return array{commit: string, dirty: bool} */
    public static function commit(): array
    {
        $commit = getenv('BENCH_COMMIT');
        $dirty = getenv('BENCH_DIRTY');
        $root = dirname(__DIR__, 3);

        if (! is_string($commit) || preg_match('/^[0-9a-f]{7,40}$/', $commit) !== 1) {
            $commit = trim((string) shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD 2>/dev/null'));
        }

        if (! is_string($dirty) || $dirty === '') {
            $status = shell_exec('git -C '.escapeshellarg($root)." status --porcelain -- . ':(exclude)plans' ':(exclude)bench/baselines' 2>/dev/null");
            $dirty = trim((string) $status) === '' ? '0' : '1';
        }

        return [
            'commit' => preg_match('/^[0-9a-f]{7,40}$/', $commit) === 1 ? $commit : str_repeat('0', 7),
            'dirty' => $dirty === '1',
        ];
    }

    private static function server(Connection $db): string
    {
        try {
            return $db->getDriverName() === 'pgsql'
                ? Values::string($db->scalar("SELECT current_setting('server_version')"))
                : $db->getDriverName().' '.$db->getServerVersion();
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /** @return array{cpu_model: string, cpus: int, mem_gib: float|int} */
    public static function host(): array
    {
        $cpuinfo = is_readable('/proc/cpuinfo') ? (string) file_get_contents('/proc/cpuinfo') : '';
        $model = preg_match('/^model name\s*:\s*(.+)$/m', $cpuinfo, $match) === 1 ? trim($match[1]) : 'unknown';
        $cpus = max(1, preg_match_all('/^processor\s*:/m', $cpuinfo));
        $meminfo = is_readable('/proc/meminfo') ? (string) file_get_contents('/proc/meminfo') : '';
        $kib = preg_match('/^MemTotal:\s*(\d+)\s*kB/m', $meminfo, $match) === 1 ? (int) $match[1] : 0;

        return ['cpu_model' => $model, 'cpus' => $cpus, 'mem_gib' => $kib > 0 ? round($kib / 1048576, 1) : 1];
    }

    private static function valkey(): ?string
    {
        if (! app()->bound('redis') || getenv('REDIS_HOST') === false) {
            return null;
        }

        try {
            $info = resolve('redis')->connection()->command('info', ['server']);
            $info = is_array($info) ? ($info['Server'] ?? $info) : [];
            $info = is_array($info) ? $info : [];

            return isset($info['valkey_version']) ? Values::string($info['valkey_version']) : (isset($info['redis_version']) ? Values::string($info['redis_version']) : null);
        } catch (Throwable) {
            return null;
        }
    }
}
