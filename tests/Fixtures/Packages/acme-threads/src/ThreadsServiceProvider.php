<?php

declare(strict_types=1);

namespace Acme\Threads;

use Acme\Threads\Contracts\ThreadSubjects;
use Acme\Threads\Contracts\ThreadTree;
use Acme\Threads\Internal\Persistence\DatabaseThreadSubjects;
use Acme\Threads\Internal\Persistence\DatabaseThreadTree;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

final class ThreadsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, ThreadsPlugin::class);

        $this->app->bind(ThreadTree::class, DatabaseThreadTree::class);
        $this->app->bind(ThreadSubjects::class, DatabaseThreadSubjects::class);
    }
}
