<?php

declare(strict_types=1);

namespace Chatom\Bench\Results;

use Chatom\Bench\Direct\ProfileCatalog;
use RuntimeException;

/** A reproducible publication of one historical host's evidence, never a universal hardware promise. */
final class Envelope
{
    /** @return array<string, string> generated blocks */
    public static function blocks(string $directory): array
    {
        $manifest = ResultFile::read($directory.'/manifest.json');
        $host = Values::record($manifest['host']);
        $envelope = '| Profile / operation | p50 ms | p95 ms | p99 ms | Operations/s | CV p95 | Observation |'."\n"
            .'| --- | ---: | ---: | ---: | ---: | ---: | --- |'."\n";
        $budgets = '| Profile / operation | Historical p95 × 1.25 (ms) |'."\n".'| --- | ---: |'."\n";
        $methods = '| Profile | Captured at (UTC) | Commit | Dirty | Repetitions | Warm-up s | Window s | Workers | HTTP rate scale |'."\n"
            .'| --- | --- | --- | --- | ---: | ---: | ---: | ---: | ---: |'."\n";
        foreach (ProfileCatalog::load()->all() as $entry) {
            $id = $entry['id'];
            $result = ResultFile::read($directory.'/'.$id.'.json');
            ResultFile::assertValid($result);

            if ($result['environment']['host'] !== $host || $result['dataset']['tier'] !== $manifest['tier'] || ! in_array($result['commit'], Values::strings($manifest['commits'] ?? [$manifest['commit']]), true) || $result['profile']['id'] !== $id) {
                throw new RuntimeException("{$id}: result identity differs from the publication manifest.");
            }

            if (($result['environment']['profiler'] ?? null) !== null || count($result['reps']) < 3) {
                throw new RuntimeException("{$id}: publication requires unprofiled evidence and at least three repetitions.");
            }
            $primary = Values::string($result['profile']['params']['primary_op']);
            $summary = $result['summary'][$primary] ?? null;

            if (! is_array($summary)) {
                throw new RuntimeException("{$id}: no summary of the primary operation.");
            }
            $error = false;
            foreach ($result['reps'] as $rep) {
                if ($rep['errors'] > 0 || $rep['dropped'] > 0) {
                    $error = true;
                }
            }
            // A profile is only publishable when every operation is stable; a stable primary cannot hide another noisy operation.
            $cv = max([0, ...array_column($result['summary'], 'cv_p95')]);
            $unstable = ($result['stable'] ?? true) === false || $cv > 0.10;
            $cleanup = ResultFile::cleanup($result);
            $failedCleanup = $cleanup !== null && $cleanup['cleanup_status'] !== 'healthy';
            $observation = $failedCleanup ? 'failed cleanup / pending '.Values::string($cleanup['pending'] ?? 'unknown') : ($unstable ? 'unstable' : ($error ? 'ceiling / errors or dropped work' : 'measured'));
            $values = $unstable ? ['—', '—', '—', '—', '—'] : [
                self::number($summary['p50']), self::number($summary['p95']), self::number($summary['p99']),
                self::number($summary['throughput_median']), self::number($cv * 100).'%',
            ];
            $envelope .= '| '.$id.' / '.$primary.' | '.implode(' | ', $values).' | '.$observation." |\n";
            $budgets .= '| '.$id.' / '.$primary.' | '.($unstable || $error || $failedCleanup ? $observation : self::number($summary['p95'] * 1.25))." |\n";
            $methods .= sprintf('| %s | %s | `%s` | %s | %d | %s | %s | %d | %s |'."\n",
                $id, $result['started_at'], $result['commit'], $result['dirty'] ? 'yes' : 'no', count($result['reps']),
                self::number($result['timing']['warmup_s']), self::number($result['timing']['duration_s']), ($result['environment']['workers'] ?? 0),
                isset($result['profile']['params']['rate_scale']) ? self::number($result['profile']['params']['rate_scale']) : '—');
        }
        $metadata = sprintf('Historical `%s` dataset on **%s**, %d logical CPUs, %s GiB. Manifest commit: `%s`. These measurements precede the current code; dirty rows identify uncommitted changes during capture. Runtime and limits below come from the saved result files.',
            Values::string($manifest['tier']), Values::string($host['cpu_model']), Values::integer($host['cpus']), self::number($host['mem_gib']), Values::string($manifest['commit']))."\n\n";
        $first = ResultFile::read($directory.'/D-SEND-MANY.json');
        ResultFile::assertValid($first);
        $metadata .= 'PHP '.$first['environment']['php'].'; Laravel '.$first['environment']['laravel'].'; PostgreSQL '.$first['environment']['postgres'].".\n\n";
        $metadata .= "| Service | CPU limit | Memory limit |\n| --- | ---: | --- |\n";
        foreach (Values::record($manifest['limits']) as $service => $limits) {
            $limits = Values::record($limits);
            $metadata .= '| '.$service.' | '.Values::string($limits['cpus']).' | '.Values::string($limits['mem'])." |\n";
        }
        $metadata .= "\n".$methods;

        return ['performance-metadata' => $metadata, 'performance' => $envelope, 'performance-budgets' => $budgets];
    }

    public static function render(string $document, string $directory): string
    {
        foreach (self::blocks($directory) as $name => $block) {
            $start = '<!-- generated:'.$name.' -->';
            $end = '<!-- /generated:'.$name.' -->';

            if (substr_count($document, $start) !== 1 || substr_count($document, $end) !== 1 || strpos($document, $start) > strpos($document, $end)) {
                throw new RuntimeException("Missing, duplicate or reversed generated markers for [{$name}].");
            }
            $document = preg_replace_callback('~'.preg_quote($start, '~').'.*?'.preg_quote($end, '~').'~s', static fn (): string => $start."\n".$block.$end, $document) ?? throw new RuntimeException('Cannot render envelope.');
        }

        return $document;
    }

    private static function number(mixed $value): string
    {
        if (! is_numeric($value)) {
            throw new RuntimeException('Invalid numeric envelope metric.');
        }
        $value = (float) $value;

        return number_format($value, 3, '.', '');
    }
}
