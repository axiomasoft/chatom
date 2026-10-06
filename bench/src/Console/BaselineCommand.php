<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Bench\Direct\ProfileCatalog;
use Illuminate\Console\Command;

/**
 * `bench:baseline`: every direct profile of the catalog, one after another, inside this process' container. HTTP profiles
 * need the k6 container and are driven by `make baseline`; profiles that must stop a stand service (D-RELAY) are skipped
 * here and run through `make direct`.
 */
final class BaselineCommand extends Command
{
    protected $signature = 'bench:baseline
        {--tier=ci}
        {--reps=3}
        {--out=baseline : Directory below bench/results}';

    protected $description = 'Run every direct bench profile that needs no stand service stopped';

    public function handle(): int
    {
        $failed = 0;

        foreach (ProfileCatalog::load()->all('direct') as $entry) {
            if (($entry['stops'] ?? []) !== []) {
                $this->components->warn($entry['id'].' skipped (stops '.implode(',', $entry['stops']).'): use make direct');

                continue;
            }

            $this->components->info($entry['id']);
            $exit = $this->call('bench:direct', ['profile' => $entry['id'], '--tier' => $this->option('tier'), '--reps' => $this->option('reps'), '--out' => $this->option('out')]);
            $failed += $exit === self::SUCCESS ? 0 : 1;
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
