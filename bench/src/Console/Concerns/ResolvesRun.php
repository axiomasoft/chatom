<?php

declare(strict_types=1);

namespace Chatom\Bench\Console\Concerns;

use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\SeedManifest;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Results\Values;
use RuntimeException;

/** Paths and dataset facts shared by the measurement commands. */
trait ResolvesRun
{
    private function resultsDir(): string
    {
        return dirname(__DIR__, 3).'/results';
    }

    private function tier(): Tier
    {
        return Tier::from(Values::string($this->option('tier')));
    }

    private function seedOf(Tier $tier): int
    {
        $path = $this->resultsDir().'/seed-'.$tier->name.'.json';

        return is_file($path) ? SeedManifest::read($path)->seed : Layout::DEFAULT_SEED;
    }

    private function manifestSha(Tier $tier): string
    {
        $path = $this->resultsDir().'/seed-'.$tier->name.'.json';

        if (! is_file($path)) {
            throw new RuntimeException("No seed manifest for tier [{$tier->name}]: run `bench:seed {$tier->name}` first.");
        }

        return SeedManifest::read($path)->sha256();
    }
}
