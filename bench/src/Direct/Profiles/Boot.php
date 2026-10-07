<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Illuminate\Support\Facades\Artisan;

/** D-BOOT: cost of loading the chatom definitions, with the compiled cache present and absent (H6). */
final class Boot extends Profile
{
    private const int ITERATIONS = 1000;

    private ?DefinitionsLoader $loader = null;

    private int $n = 0;

    public function id(): string
    {
        return 'D-BOOT';
    }

    public function primaryOp(): string
    {
        return 'load:cached';
    }

    public function opName(): string
    {
        return 'load';
    }

    public function stages(): array
    {
        return [new Stage('cached', 1, 0.0, null), new Stage('uncached', 1, 0.0, null)];
    }

    public function prepare(Stage $stage): void
    {
        $loader = resolve(DefinitionsLoader::class);

        if ($stage->suffix === 'cached') {
            $loader->optimize();

            return;
        }

        Artisan::call('chatom:clear');
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->loader = resolve(DefinitionsLoader::class);
        $this->n = 0;
    }

    public function iteration(int $worker): ?string
    {
        if ($this->n++ >= self::ITERATIONS) {
            return null;
        }

        ($this->loader ?? resolve(DefinitionsLoader::class))->load();

        return 'load';
    }

    public function finish(Stage $stage): void
    {
        Artisan::call('chatom:clear');
    }

    public function params(): array
    {
        return ['iterations' => self::ITERATIONS, 'model' => 'count'];
    }
}
