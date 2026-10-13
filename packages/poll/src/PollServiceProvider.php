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

    public function register(): void
    {
        Plugins::add($this->app, PollPlugin::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
