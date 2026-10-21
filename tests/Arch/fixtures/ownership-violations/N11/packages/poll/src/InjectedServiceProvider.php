<?php

declare(strict_types=1);

namespace Chatom\Poll;

use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

/** N11: a package provider that binds through \$bindings, which Laravel reads even when register() does nothing. */
final class InjectedServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [PollPlugin::class => PollPlugin::class];

    private bool $active = false;

    public function register(): void
    {
        Plugins::add($this->app, PollPlugin::class);
    }
}
