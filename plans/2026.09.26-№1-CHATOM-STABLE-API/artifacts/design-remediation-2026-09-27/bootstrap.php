<?php

declare(strict_types=1);

// Design-only probes. No application boot/provider registration, no product migrations.
require dirname(__DIR__, 4).'/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    if (! str_starts_with($class, 'Chatom\\')) { return; }
    $rel = str_replace('\\', '/', substr($class, 7)).'.php';
    foreach (['P07', 'P06', 'P04'] as $phase) {
        $path = dirname(__DIR__)."/{$phase}-design/code/packages/core/src/{$rel}";
        if (is_file($path)) { require $path; return; }
    }
}, prepend: true);

function demand(bool $condition, string $message): void
{
    if (! $condition) { throw new RuntimeException($message); }
}

function databaseManager(): Illuminate\Database\DatabaseManager
{
    $app = new Illuminate\Container\Container;
    $app->instance('config', new Illuminate\Config\Repository(['database' => [
        'default' => 'unrelated_default',
        'connections' => [
            'unrelated_default' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'pgsql' => ['driver' => 'pgsql', 'host' => 'postgres', 'port' => 5432, 'database' => 'chatom_remediation_test', 'username' => 'chatom', 'password' => 'design-test', 'prefix' => '', 'search_path' => 'public'],
            'mysql' => ['driver' => 'mysql', 'host' => 'mysql', 'port' => 3306, 'database' => 'chatom_remediation_test', 'username' => 'chatom', 'password' => 'design-test', 'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true],
        ],
    ]]));
    $manager = new Illuminate\Database\DatabaseManager($app, new Illuminate\Database\Connectors\ConnectionFactory($app));
    return $manager;
}

function isolated(Illuminate\Database\Connection $db): void
{
    $driver = $db->getDriverName();
    if ($driver === 'sqlite') {
        demand($db->getDatabaseName() === ':memory:', 'Only in-memory SQLite is allowed');
        return;
    }
    demand($db->getDatabaseName() === 'chatom_remediation_test', 'Unexpected resolved DB');
    demand(str_ends_with($db->getDatabaseName(), '_test'), 'DB must end in _test');
    $actual = $db->selectOne($driver === 'pgsql' ? 'select current_database() as name' : 'select database() as name')->name;
    demand($actual === 'chatom_remediation_test', 'Actual server database differs');
    demand((int) $db->selectOne('select 1 as ok')->ok === 1, 'SELECT 1 failed');
    echo "{$driver}: isolated {$actual}, SELECT 1 OK\n";
}
