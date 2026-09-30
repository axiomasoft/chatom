<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Services\ConnectionIdentity;

it('identifies a physical database independent of the connection name', function (): void {
    $connections = [
        'app' => [['driver' => 'sqlite', 'database' => ':memory:'], 'sqlite::memory:@app'],
        'eu' => [['driver' => 'pgsql', 'host' => 'DB.EU', 'port' => 5432, 'database' => 'chat', 'search_path' => 'tenant_eu,public', 'prefix' => 'x_'], 'pgsql://db.eu:5432/chat?schema=tenant_eu'],
        'eu_alias' => [['driver' => 'pgsql', 'host' => 'db.eu', 'database' => 'chat', 'search_path' => ['tenant_eu']], 'pgsql://db.eu:5432/chat?schema=tenant_eu'],
        'my' => [['driver' => 'mysql', 'write' => ['host' => ['w1', 'w2']], 'database' => 'chat'], 'mysql://w1:3306/chat'],
        'ms' => [['driver' => 'sqlsrv', 'database' => 'chat'], 'unsupported:sqlsrv@ms'],
    ];

    foreach ($connections as $name => [$config, $identity]) {
        expect(ConnectionIdentity::of($name, $config))->toBe($identity);
    }
});
