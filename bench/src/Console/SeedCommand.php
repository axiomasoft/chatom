<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Bench\Dataset\Generator;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Guard\DisposableDatabase;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\StringEncrypter;
use InvalidArgumentException;

/** `bench:seed {tier}`: rebuild the schema of a disposable database and fill it with the deterministic dataset. */
final class SeedCommand extends Command
{
    protected $signature = 'bench:seed
        {tier=ci : Dataset tier (mini, ci or ref)}
        {--seed='.Layout::DEFAULT_SEED.' : Seed of the deterministic ids}
        {--sink-url= : Webhook sink base URL (defaults to BENCH_SINK_URL)}
        {--skip-migrate : Seed into the schema as it is (the caller owns migrations)}';

    protected $description = 'Rebuild the bench schema and seed the deterministic dataset';

    public function handle(SpaceDefinitions $spaces, SpaceTransactions $transactions, StringEncrypter $encrypter): int
    {
        try {
            $tier = Tier::from((string) $this->argument('tier'));
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $connection = (string) config('database.default');
        DisposableDatabase::assertSafe((array) config("database.connections.{$connection}"));

        if (! $this->option('skip-migrate')) {
            $this->call('migrate:fresh', ['--force' => true]);

            if ($spaces->has(SpaceId::from(Names::SPACE_B))) {
                $this->call('chatom:schema:sync', ['--space' => Names::SPACE_B]);
                $this->call('migrate', ['--force' => true]);
            }
        }

        $sink = (string) ($this->option('sink-url') ?: (getenv('BENCH_SINK_URL') ?: 'http://sink:8080'));
        $generator = new Generator($tier, $spaces, $transactions, $encrypter, (int) $this->option('seed'), $sink);
        $manifest = $generator->run();
        $path = $manifest->write(dirname(__DIR__, 2).'/results');

        foreach ($manifest->counts as $space => $tables) {
            foreach ($tables as $table => $count) {
                $this->line(sprintf('%-8s %-18s %9d', $space, $table, $count));
            }
        }

        $this->components->info(sprintf('Seeded tier [%s] in %.1fs: %s', $tier->name, $manifest->seconds, $path));

        return self::SUCCESS;
    }
}
