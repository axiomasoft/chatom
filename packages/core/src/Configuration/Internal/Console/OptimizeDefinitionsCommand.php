<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Console;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/** Registered with ServiceProvider::optimizes(), so `php artisan optimize` runs it after config:cache. */
#[AsCommand(name: 'chatom:optimize')]
final class OptimizeDefinitionsCommand extends Command
{
    protected $signature = 'chatom:optimize';

    protected $description = 'Compile chatom configuration into bootstrap/cache/chatom.php';

    public function handle(DefinitionsLoader $loader): int
    {
        try {
            $definitions = $loader->optimize();
        } catch (InvalidConfigurationException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'chatom definitions cached (%d settings, digest %s): %s',
            count($definitions->settings),
            substr($definitions->digest, 0, 12),
            $loader->cache()->path(),
        ));

        return self::SUCCESS;
    }
}
