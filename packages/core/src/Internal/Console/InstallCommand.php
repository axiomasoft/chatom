<?php

declare(strict_types=1);

namespace Chatom\Internal\Console;

use Chatom\Configuration\Data\IdStrategySettings;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * First-run installer for chatom (F1): publishes the config, synchronizes non-default-space
 * migrations, asks for the default primary-key strategy (D6) and
 * persists it to .env idempotently, then optionally runs the migrations. Thin and
 * friendly — every step is a published-artifact or an Artisan call, no schema
 * logic lives here.
 */
final class InstallCommand extends Command
{
    protected $signature = 'chatom:install {--force : Overwrite published files}';

    protected $description = 'Install chatom: publish config & sync schema, choose the id strategy, run migrations';

    public function __construct(
        private readonly IdStrategySettings $ids,
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->components->info('Installing chatom.');

        $force = (bool) $this->option('force');

        $this->publishTag(tag: 'chatom-config', force: $force);

        $strategy = $this->askIdStrategy();
        $this->persistIdStrategy(strategy: $strategy);

        $this->call('chatom:schema:sync');

        if ($this->confirm('Run migrations now?', default: true)) {
            $this->call('migrate');
        } else {
            $this->line('Skipped migrations — run <info>php artisan migrate</info> when ready.');
        }

        $this->printNextSteps();

        return self::SUCCESS;
    }

    private function publishTag(string $tag, bool $force): void
    {
        $this->callSilently('vendor:publish', array_filter([
            '--tag' => $tag,
            '--force' => $force ?: null,
        ]));

        $this->components->task("Published [{$tag}]");
    }

    private function askIdStrategy(): string
    {
        $default = $this->ids->default->value;

        /** @var string $choice */
        $choice = $this->choice(
            'Primary key strategy?',
            ['uuid7', 'ulid', 'bigint'],
            $default,
        );

        $this->components->info("Using the [{$choice}] id strategy by default.");

        return $choice;
    }

    /**
     * Write CHATOM_ID_STRATEGY to .env idempotently: replace an existing line in
     * place, append when absent, and skip entirely when .env is missing (the
     * config default still applies). The choice is informational if the consumer
     * later edits config/chatom.php directly.
     */
    private function persistIdStrategy(string $strategy): void
    {
        $path = $this->laravel->basePath('.env');

        if (! $this->files->exists($path)) {
            $this->line("Set <info>CHATOM_ID_STRATEGY={$strategy}</info> in your .env to lock the choice.");

            return;
        }

        $contents = $this->files->get($path);
        $line = "CHATOM_ID_STRATEGY={$strategy}";

        if (preg_match('/^CHATOM_ID_STRATEGY=.*$/m', $contents) === 1) {
            $contents = (string) preg_replace('/^CHATOM_ID_STRATEGY=.*$/m', $line, $contents);
        } else {
            $contents = rtrim($contents, "\n")."\n".$line."\n";
        }

        $this->files->put($path, $contents);

        $this->components->task("Set CHATOM_ID_STRATEGY={$strategy} in .env");
    }

    private function printNextSteps(): void
    {
        $this->newLine();
        $this->components->info('chatom installed.');
        $this->line('Next steps:');
        $this->line('  - Embed a domain chat: <info>php artisan chatom:make-space <name> --host=App\\Models\\YourModel</info>');
        $this->line('  - Then register the space and run <info>php artisan chatom:schema:sync --space=<name></info>');
        $this->line('  - After adding a space or a chatom package: <info>php artisan chatom:schema:sync && php artisan migrate</info>');
    }
}
