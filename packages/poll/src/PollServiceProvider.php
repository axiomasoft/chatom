<?php

declare(strict_types=1);

namespace Chatom\Poll;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Plugins;
use Chatom\Poll\Internal\PollNode;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the poll plugin; the node, tables and rebuilder are the plugin's declarations.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PollServiceProvider extends ServiceProvider
{
    /**
     * The registry slug this package owns.
     */
    public const string SLUG = PollNode::SLUG;

    /** Whether `chatom.modules` lists this module; an inactive module registers and boots nothing. */
    private bool $active = false;

    public function register(): void
    {
        $this->active = Plugins::module($this->app, PollPlugin::class);

        if (! $this->active) {
            return;
        }

    }

    public function boot(): void
    {
        if (! $this->active) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
