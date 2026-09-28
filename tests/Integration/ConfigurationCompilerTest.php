<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Messages\Pipeline\ValidateContent;
use Chatom\Spaces\ChatPanelProvider;
use Chatom\Spaces\DefaultChatPanel;
use Chatom\Spaces\Exceptions\SharedStorageException;
use Chatom\Spaces\Panel;
use Illuminate\Support\Facades\DB;

function compilerConfig(array $overlay = []): array
{
    return [...config('chatom'), ...$overlay];
}

it('compiles the live config into a frozen snapshot without querying the database', function (): void {
    $queries = [];
    DB::listen(static function (object $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $definitions = ConfigurationCompiler::compile(compilerConfig());

    expect($queries)->toBe([])
        ->and($definitions)->toBeInstanceOf(RuntimeDefinitions::class)
        ->and($definitions->digest)->toMatch('/^[a-f0-9]{64}$/')
        ->and($definitions->panels->default()->isFrozen())->toBeTrue()
        ->and($definitions->panels->default()->table('messages'))->toBe('chatom_messages')
        ->and($definitions->panels->has('forum'))->toBeTrue();
});

it('yields the same digest for a json-round-tripped config array', function (): void {
    $config = compilerConfig();
    $decoded = json_decode(
        json_encode($config, JSON_THROW_ON_ERROR),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect(ConfigurationCompiler::compile($decoded)->digest)
        ->toBe(ConfigurationCompiler::compile($config)->digest);
});

it('does not let a retained builder mutate the compiled snapshot', function (): void {
    $originalMessagesTable = config('chatom.table_names.messages');
    $builder = (new DefaultChatPanel)->resolve();
    $definitions = ConfigurationCompiler::compile(compilerConfig());
    $frozen = $definitions->panels->default();
    $digest = $definitions->digest;

    try {
        $builder->tablePrefix('mutated_chat');
        config()->set('chatom.table_names.messages', 'mutated_messages');

        expect($frozen->table('messages'))->toBe('chatom_messages')
            ->and($frozen->isFrozen())->toBeTrue()
            ->and(ConfigurationCompiler::compile(compilerConfig())->digest)->not->toBe($digest);
    } finally {
        config()->set('chatom.table_names.messages', $originalMessagesTable);
    }
});

it('rejects mutation of a frozen compiled panel', function (): void {
    $panel = ConfigurationCompiler::compile(compilerConfig())->panels->default();

    $panel->id('nope');
})->throws(FrozenDefinitionException::class, 'Compiled panel [default] is frozen and cannot be mutated.');

it('rejects an unknown core config key', function (): void {
    ConfigurationCompiler::compile(compilerConfig(['mystery' => true]));
})->throws(InvalidConfigurationException::class, 'Unknown chatom core config key [mystery]');

it('accepts a namespaced extension config key', function (): void {
    $definitions = ConfigurationCompiler::compile(compilerConfig([
        'acme.widget' => ['enabled' => true],
    ]));

    expect($definitions->panels->has('default'))->toBeTrue();
});

it('rejects a second shared-table panel that is not an alias', function (): void {
    ConfigurationCompiler::compile(compilerConfig([
        'panels' => [CompilerSharedPanelProvider::class],
        'default_panel' => DefaultChatPanel::class,
    ]));
})->throws(SharedStorageException::class);

it('accepts an explicit alias of the default panel', function (): void {
    $definitions = ConfigurationCompiler::compile(compilerConfig([
        'panels' => [CompilerAliasPanelProvider::class],
        'default_panel' => DefaultChatPanel::class,
    ]));

    expect($definitions->panels->get('shared-crm')->aliasOfId())->toBe('default')
        ->and($definitions->panels->get('shared-crm')->table('messages'))->toBe('chatom_messages')
        ->and($definitions->panels->get('shared-crm')->connectionName())
        ->toBe($definitions->panels->default()->connectionName());
});

it('accepts two panels with the same table names on distinct named connections', function (): void {
    config()->set('database.connections.tenant_a', config('database.connections.testing'));
    config()->set('database.connections.tenant_b', config('database.connections.testing'));

    $definitions = ConfigurationCompiler::compile(compilerConfig([
        'panels' => [CompilerTenantAPanelProvider::class, CompilerTenantBPanelProvider::class],
        'default_panel' => DefaultChatPanel::class,
    ]));

    expect($definitions->panels->get('tenant-a')->connectionName())->toBe('tenant_a')
        ->and($definitions->panels->get('tenant-b')->connectionName())->toBe('tenant_b')
        ->and($definitions->panels->get('tenant-a')->table('messages'))
        ->toBe($definitions->panels->get('tenant-b')->table('messages'));
});

it('freezes the compiled connection so a later database.default change cannot move it', function (): void {
    $frozen = ConfigurationCompiler::compile(compilerConfig())->panels->default();
    $original = $frozen->connectionName();

    config()->set('database.default', 'not-the-compiled-default');

    expect($frozen->connectionName())->toBe($original);
});

it('rejects an invalid SQL table identifier', function (): void {
    ConfigurationCompiler::compile(compilerConfig([
        'panels' => [CompilerBadPrefixPanelProvider::class],
        'default_panel' => DefaultChatPanel::class,
    ]));
})->throws(InvalidConfigurationException::class, 'is not a valid SQL identifier');

it('rejects a pipeline pipe that is not a MessagePipe', function (): void {
    $config = compilerConfig();
    $config['pipeline']['send_message'] = [ValidateContent::class, Panel::class];

    ConfigurationCompiler::compile($config);
})->throws(InvalidConfigurationException::class, 'must implement or extend');

final class CompilerSharedPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('shared-crm')->channelType('messaging');
    }
}

final class CompilerAliasPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('shared-crm')->aliasOf('default')->channelType('messaging');
    }
}

final class CompilerTenantAPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('tenant-a')->connection('tenant_a')->channelType('messaging');
    }
}

final class CompilerTenantBPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('tenant-b')->connection('tenant_b')->channelType('messaging');
    }
}

final class CompilerBadPrefixPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('bad')->tablePrefix('crm-chat');
    }
}
