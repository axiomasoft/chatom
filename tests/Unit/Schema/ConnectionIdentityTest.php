<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaCompiler;

it('identifies a physical database independent of the connection name', function (): void {
    $connections = [
        'app' => [['driver' => 'sqlite', 'database' => ':memory:'], 'sqlite::memory:@app'],
        'private_memory' => [['driver' => 'sqlite', 'database' => 'file:private?mode=memory'], 'sqlite::memory:@private_memory'],
        'shared_a' => [['driver' => 'sqlite', 'database' => 'file:shared?mode=memory&cache=shared'], 'sqlite::memory:'.hash('sha256', 'file:shared?mode=memory&cache=shared')],
        'shared_b' => [['driver' => 'sqlite', 'database' => 'file:shared?mode=memory&cache=shared'], 'sqlite::memory:'.hash('sha256', 'file:shared?mode=memory&cache=shared')],
        'eu' => [['driver' => 'pgsql', 'host' => 'DB.EU', 'port' => 5432, 'database' => 'chat', 'search_path' => 'tenant_eu,public', 'prefix' => 'x_'], 'pgsql://db.eu:5432/chat?schema=tenant_eu'],
        'eu_alias' => [['driver' => 'pgsql', 'host' => 'db.eu', 'database' => 'chat', 'search_path' => ['tenant_eu']], 'pgsql://db.eu:5432/chat?schema=tenant_eu'],
        'my' => [['driver' => 'mysql', 'write' => ['host' => ['w1', 'w2']], 'database' => 'chat'], 'mysql://w1:3306/chat'],
        'ms' => [['driver' => 'sqlsrv', 'database' => 'chat'], 'unsupported:sqlsrv@ms'],
        'url' => [['driver' => 'mysql', 'host' => 'stale', 'database' => 'stale', 'url' => 'postgres://review@db.eu:5432/chat?search_path=tenant_eu'], 'pgsql://db.eu:5432/chat?schema=tenant_eu'],
    ];

    foreach ($connections as $name => [$config, $identity]) {
        expect(ConnectionIdentity::of($name, $config))->toBe($identity);
    }
});

it('rejects two spaces whose connection URLs target the same tables', function (): void {
    $configs = [
        'a' => ['driver' => 'pgsql', 'host' => 'db-a', 'database' => 'a', 'url' => 'postgres://review@shared-db:5432/shared_test'],
        'b' => ['driver' => 'pgsql', 'host' => 'db-b', 'database' => 'b', 'url' => 'postgres://review@shared-db:5432/shared_test'],
    ];
    $identities = [];
    $spaces = [];
    foreach ($configs as $name => $config) {
        $identities[$name] = ConnectionIdentity::of($name, $config);
        $spaces[] = new SchemaSpace($name, false, $name, '', IdStrategy::Uuid7, 'shared');
    }

    expect(fn (): CompiledSchema => (new SchemaCompiler)->compile(
        components: [new CoreSchemaComponent], spaces: $spaces, identities: $identities,
    ))->toThrow(InvalidSchemaException::class, 'is claimed by');
});

it('preserves scalar search-path fallback semantics', function (mixed $path): void {
    expect(ConnectionIdentity::of('app', [
        'driver' => 'pgsql', 'database' => 'chatom', 'search_path' => $path,
    ]))->toEndWith('?schema=public');
})->with(['empty' => [''], 'string zero' => ['0'], 'zero' => [0], 'false' => [false], 'null' => [null]]);
