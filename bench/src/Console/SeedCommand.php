<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Bench\Dataset\Generator;
use Chatom\Bench\Dataset\Inputs;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Guard\DisposableDatabase;
use Chatom\Bench\Results\Values;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** `bench:seed {tier}`: rebuild the schema of a disposable database and fill it with the deterministic dataset. */
final class SeedCommand extends Command
{
    protected $signature = 'bench:seed
        {tier=ci : Dataset tier (mini, ci or ref)}
        {--seed='.Layout::DEFAULT_SEED.' : Seed of the deterministic ids}
        {--sink-url= : Webhook sink base URL (defaults to BENCH_SINK_URL)}
        {--skip-migrate : Seed into the schema as it is (the caller owns migrations)}';

    protected $description = 'Rebuild the bench schema and seed the deterministic dataset';

    /**
     * Refresh planner statistics after the bulk load, so the first probe or run after a seed plans like a steady-state
     * database. Without it MySQL measured total_unread at 514 ms instead of 41 ms right after the seed.
     */
    private function analyze(string $connection): void
    {
        $db = DB::connection($connection);

        match ($db->getDriverName()) {
            'mysql', 'mariadb' => $db->statement('ANALYZE TABLE '.implode(', ', array_map(
                static fn (string $table): string => $db->getQueryGrammar()->wrapTable($table),
                $db->getSchemaBuilder()->getTableListing(schemaQualified: false),
            ))),
            'pgsql', 'sqlite' => $db->statement('ANALYZE'),
            default => null,
        };
    }

    private function storageClient(object $disk): object
    {
        if (! is_callable([$disk, 'getClient'])) {
            throw new RuntimeException('Storage disk has no client.');
        }
        $client = call_user_func([$disk, 'getClient']);

        if (! is_object($client)) {
            throw new RuntimeException('Invalid storage client.');
        }

        return $client;
    }

    public function handle(SpaceDefinitions $spaces, SpaceTransactions $transactions, StringEncrypter $encrypter): int
    {
        try {
            $tier = Tier::from(Values::string($this->argument('tier')));
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $connection = Values::string(config('database.default'));
        DisposableDatabase::assertSafe(Values::record((array) config("database.connections.{$connection}")));

        if (! (bool) $this->option('skip-migrate')) {
            $this->call('migrate:fresh', ['--force' => true]);

            if ($spaces->has(SpaceId::from(Names::SPACE_B))) {
                $this->call('chatom:schema:sync', ['--space' => Names::SPACE_B]);
                $this->call('migrate', ['--force' => true]);
            }
        }

        $this->ensureBucket();

        $sink = Values::string((bool) ($sinkOption = $this->option('sink-url')) ? $sinkOption : Values::environment('BENCH_SINK_URL', 'http://sink:8080'));
        $generator = new Generator($tier, $spaces, $transactions, $encrypter, (int) $this->option('seed'), $sink);
        $manifest = $generator->run();
        $this->analyze($connection);
        $path = $manifest->write(dirname(__DIR__, 2).'/results');
        Inputs::write($generator->layout(), dirname(__DIR__, 2).'/results');

        foreach ($manifest->counts as $space => $tables) {
            foreach ($tables as $table => $count) {
                $this->line(sprintf('%-8s %-18s %9d', $space, $table, $count));
            }
        }

        $this->components->info(sprintf('Seeded tier [%s] in %.1fs: %s', $tier->name, $manifest->seconds, $path));

        return self::SUCCESS;
    }

    /** The attachment profiles upload to the stand's S3-compatible store; make sure its bucket exists. */
    private function ensureBucket(): void
    {
        $bucket = getenv('AWS_BUCKET');

        if (! is_string($bucket) || $bucket === '' || getenv('CHATOM_ATTACHMENTS_DISK') !== 's3') {
            return;
        }

        try {
            $disk = Storage::disk('s3');

            if (! $disk instanceof AwsS3V3Adapter) {
                return;
            }

            // The AWS SDK lives only in the bench app image, hence the indirect calls.

            $client = $this->storageClient($disk);

            if (! is_callable([$client, 'doesBucketExistV2']) || ! is_callable([$client, 'createBucket'])) {
                throw new RuntimeException('Storage client cannot manage the bench bucket.');
            }

            if (! (bool) call_user_func([$client, 'doesBucketExistV2'], $bucket)) {
                call_user_func([$client, 'createBucket'], ['Bucket' => $bucket]);
            }
        } catch (Throwable $e) {
            $this->components->warn('Could not prepare the S3 bucket ['.$bucket.']: '.$e->getMessage());
        }
    }
}
