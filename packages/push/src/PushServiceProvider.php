<?php

declare(strict_types=1);

namespace Chatom\Push;

use Illuminate\Support\ServiceProvider;

/**
 * Installable push slot. It registers no routes, tables, or jobs. The engine
 * null push driver stays in place until an application extends the push axis.
 */
final class PushServiceProvider extends ServiceProvider
{
    public function register(): void {}
}
