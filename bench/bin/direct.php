<?php

declare(strict_types=1);
use Chatom\Bench\Direct\DirectApplication;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Docker-free entry point of the direct profiles (CI): boots the packages in a Testbench application and forwards to the
 * `bench:*` artisan commands, e.g. `php bench/bin/direct.php seed mini` or `php bench/bin/direct.php direct D-SEND-MANY --tier=mini`.
 * The database comes from DB_CONNECTION/DB_HOST/DB_DATABASE/... and must be disposable (`*_bench` or `*_test`).
 */
require __DIR__.'/../../vendor/autoload.php';

$app = DirectApplication::create();
$command = $argv[1] ?? 'list';

exit($app->make(Kernel::class)->handle(
    new ArgvInput(array_merge([$argv[0]], ['bench:'.$command], array_slice($argv, 2))),
    new ConsoleOutput,
));
