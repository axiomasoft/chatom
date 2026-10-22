<?php

declare(strict_types=1);

namespace Acme\Demo\Console;

use Illuminate\Console\Command;

final class RunCommand extends Command
{
    protected $signature = 'acme:demo:run {--dry : Report only}';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
