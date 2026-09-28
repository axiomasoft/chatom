<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Console;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Illuminate\Console\Command;

/**
 * Read-only operator doctor (D25 DOC-*). Never mutates storage and never prints
 * secret values. Human text and stable JSON share the same codes.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'chatom:doctor
        {--format=text : Output format (text or json)}
        {--space= : Space id (defaults to default)}';

    protected $description = 'Diagnose chatom config, schema, indexes, backlog, drift, and worker readiness';

    public function handle(DoctorReportBuilder $builder): int
    {
        $space = $this->option('space');
        $report = $builder->build(is_string($space) && $space !== '' ? $space : null);
        $format = (string) $this->option('format');

        if ($format === 'json') {
            $this->line(json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $report->ok ? self::SUCCESS : self::FAILURE;
        }

        $this->components->info("chatom doctor space={$report->space}");

        foreach ($report->findings as $finding) {
            $this->writeFinding($finding);
        }

        if ($report->findings === []) {
            $this->components->info('No findings.');
        }

        return $report->ok ? self::SUCCESS : self::FAILURE;
    }

    private function writeFinding(DoctorFinding $finding): void
    {
        $line = "{$finding->code} {$finding->message}";

        match ($finding->severity) {
            'error' => $this->components->error($line),
            'warning' => $this->components->warn($line),
            default => $this->components->info($line),
        };
    }
}
