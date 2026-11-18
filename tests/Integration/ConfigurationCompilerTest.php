<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Services\SectionCompiler;
use Chatom\Configuration\Internal\Services\SectionRegistrar;
use Chatom\Schema\Exceptions\InvalidSchemaException;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Exceptions\SharedStorageException;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Space;
use Chatom\Tests\Fixtures\Schema\FixtureComponent;
use Illuminate\Support\Facades\DB;
use Packman\Config\Data\CompileContext;

pest()->group('database-free');

function compilerConfig(array $overlay = []): array
{
    return [...config('chatom'), ...$overlay];
}

function compileTestConfiguration(array $config, array $components = []): RuntimeDefinitions
{
    $plugins = app(RuntimeDefinitions::class)->plugins;
    $context = new CompileContext('testing', config('database.default'), array_keys(config('database.connections')), config('auth.providers.users.model'), false,
        connectionIdentities: array_map(static fn (string $name): string => ConnectionIdentity::of($name, config("database.connections.{$name}")), array_combine(array_keys(config('database.connections')), array_keys(config('database.connections')))),
        connectionPrefixes: array_map(static fn (array $connection): string => (string) ($connection['prefix'] ?? ''), config('database.connections')),
        extras: ['stages' => $plugins->stages],
    );
    $registered = [
        ...iterator_to_array(app()->tagged(SectionRegistrar::TAG), false),
        ...array_map(static fn (string $class): object => new $class, $plugins->sections),
    ];
    $roots = ['chatom' => $config];
    foreach ($registered as $section) {
        $root = explode('.', $section->key())[0];
        $roots[$root] ??= config($root, []);
    }
    $sections = (new SectionCompiler)->compile($registered, $roots, $context);

    return ConfigurationCompiler::build($sections, $context, $components, $plugins);
}

it('compiles the live config into a frozen snapshot without querying the database', function (): void {
    $queries = [];
    DB::listen(static function (object $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $definitions = compileTestConfiguration(compilerConfig());

    expect($queries)->toBe([])
        ->and($definitions)->toBeInstanceOf(RuntimeDefinitions::class)
        ->and($definitions->digest)->toMatch('/^[a-f0-9]{64}$/')
        ->and($definitions->spaces->default()->isFrozen())->toBeTrue()
        ->and($definitions->spaces->default()->table('messages'))->toBe('chatom_messages')
        ->and($definitions->spaces->has('forum'))->toBeTrue();
});

it('yields the same digest for a json-round-tripped config array', function (): void {
    $config = compilerConfig();
    $decoded = json_decode(
        json_encode($config, JSON_THROW_ON_ERROR),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect(compileTestConfiguration($decoded)->digest)
        ->toBe(compileTestConfiguration($config)->digest);
});

it('does not let a retained builder mutate the compiled snapshot', function (): void {
    $builder = (new DefaultSpaceProvider)->space(new Space);
    $definitions = compileTestConfiguration(compilerConfig());
    $frozen = $definitions->spaces->default();
    $digest = $definitions->digest;

    $builder->tablePrefix('mutated_chat');

    expect($frozen->table('messages'))->toBe('chatom_messages')
        ->and($frozen->isFrozen())->toBeTrue()
        ->and(compileTestConfiguration(compilerConfig())->digest)->toBe($digest);
});

it('rejects mutation of a frozen compiled space', function (): void {
    $space = compileTestConfiguration(compilerConfig())->spaces->default();

    $space->id('nope');
})->throws(FrozenDefinitionException::class, 'Compiled space [default] is frozen and cannot be mutated.');

it('rejects an unknown core config key', function (): void {
    compileTestConfiguration(compilerConfig(['mystery' => true]));
})->throws(InvalidConfigurationException::class, 'chatom.mystery: unknown key');

it('rejects an unregistered namespaced extension config key', function (): void {
    $definitions = compileTestConfiguration(compilerConfig([
        'acme.widget' => ['enabled' => true],
    ]));

})->throws(InvalidConfigurationException::class, 'chatom.acme.widget: unknown key');

it('rejects a second shared-table space that is not an alias', function (): void {
    compileTestConfiguration(compilerConfig([
        'spaces' => [CompilerSharedSpaceProvider::class],
        'default_space' => DefaultSpaceProvider::class,
    ]));
})->throws(SharedStorageException::class);

it('accepts an explicit alias of the default space', function (): void {
    $definitions = compileTestConfiguration(compilerConfig([
        'spaces' => [CompilerAliasSpaceProvider::class],
        'default_space' => DefaultSpaceProvider::class,
    ]));

    expect($definitions->spaces->get('shared-crm')->aliasOfId())->toBe('default')
        ->and($definitions->spaces->default()->table('messages'))->toBe('chatom_messages')
        ->and($definitions->spaces->get('shared-crm')->connectionName())
        ->toBe($definitions->spaces->default()->connectionName());
});

it('accepts two spaces with the same table names on distinct named connections', function (): void {
    config()->set('database.connections.tenant_a', config('database.connections.testing'));
    config()->set('database.connections.tenant_b', config('database.connections.testing'));

    $definitions = compileTestConfiguration(compilerConfig([
        'spaces' => [CompilerTenantASpaceProvider::class, CompilerTenantBSpaceProvider::class],
        'default_space' => DefaultSpaceProvider::class,
    ]));

    expect($definitions->spaces->get('tenant-a')->connectionName())->toBe('tenant_a')
        ->and($definitions->spaces->get('tenant-b')->connectionName())->toBe('tenant_b')
        ->and($definitions->spaces->get('tenant-a')->table('messages'))
        ->toBe($definitions->spaces->get('tenant-b')->table('messages'));
});

it('freezes the compiled connection so a later database.default change cannot move it', function (): void {
    $frozen = compileTestConfiguration(compilerConfig())->spaces->default();
    $original = $frozen->connectionName();

    config()->set('database.default', 'not-the-compiled-default');

    try {
        expect($frozen->connectionName())->toBe($original);
    } finally {
        // The Testbench teardown rolls the chatom migrations back on the default connection.
        config()->set('database.default', 'testing');
    }
});

it('rejects an invalid SQL table identifier', function (): void {
    compileTestConfiguration(compilerConfig([
        'spaces' => [CompilerBadPrefixSpaceProvider::class],
        'default_space' => DefaultSpaceProvider::class,
    ]));
})->throws(InvalidConfigurationException::class, 'is not a valid SQL identifier');

it('reports a table claimed by two registered-component spaces as an invalid schema', function (): void {
    $compile = static fn () => compileTestConfiguration(compilerConfig([
        'spaces' => [CompilerPrefixedCollisionSpaceProvider::class],
        'default_space' => DefaultSpaceProvider::class,
    ]), [new FixtureComponent]);

    try {
        $compile();
    } catch (InvalidSchemaException $exception) {
        expect(implode("\n", $exception->problems()))
            ->toMatch('/table \[chatom_fixture\] on \[.+\] is claimed by \[default\/fixture\] and \[twin\/fixture\]/');

        return;
    }

    $this->fail('Expected InvalidSchemaException.');
});

final class CompilerPrefixedCollisionSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('twin')->channelType('messaging')->tablePrefix('chatom');
    }
}

final class CompilerSharedSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('shared-crm')->channelType('messaging')->tablePrefix('chatom');
    }
}

final class CompilerAliasSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('shared-crm')->aliasOf('default')->channelType('messaging');
    }
}

final class CompilerTenantASpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('tenant-a')->tablePrefix('chatom')->connection('tenant_a')->channelType('messaging');
    }
}

final class CompilerTenantBSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('tenant-b')->tablePrefix('chatom')->connection('tenant_b')->channelType('messaging');
    }
}

final class CompilerBadPrefixSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('bad')->tablePrefix('crm-chat');
    }
}
