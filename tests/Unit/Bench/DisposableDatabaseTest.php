<?php

declare(strict_types=1);

use Chatom\Bench\Guard\DisposableDatabase;

it('accepts disposable databases', function (array $config): void {
    DisposableDatabase::assertSafe($config);

    expect(true)->toBeTrue();
})->with([
    'bench database on the compose host' => [['driver' => 'pgsql', 'database' => 'chatom_bench', 'host' => 'pg']],
    'test database on localhost' => [['driver' => 'pgsql', 'database' => 'chatom_1_test', 'host' => '127.0.0.1']],
    'in-memory sqlite' => [['driver' => 'sqlite', 'database' => ':memory:']],
    'bench sqlite file' => [['driver' => 'sqlite', 'database' => '/tmp/x_bench.sqlite']],
]);

it('refuses everything else', function (array $config): void {
    DisposableDatabase::assertSafe($config);
})->with([
    'production-looking name' => [['driver' => 'pgsql', 'database' => 'chatom', 'host' => 'pg']],
    'remote host' => [['driver' => 'pgsql', 'database' => 'chatom_bench', 'host' => 'db.prod.example']],
    'sqlite file without suffix' => [['driver' => 'sqlite', 'database' => '/var/data/app.sqlite']],
    'empty config' => [[]],
])->throws(RuntimeException::class);
