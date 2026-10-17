<?php

declare(strict_types=1);

namespace Chatom\Poll;

use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

/** N11: a module provider that binds through \$bindings, past Plugins::module. */
final class InjectedServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [PollPlugin::class => PollPlugin::class];

    private bool $active = false;

    public function register(): void
    {
        $this->active = Plugins::module($this->app, PollPlugin::class);

        if (! $this->active) {
            return;
        }
    }
}
