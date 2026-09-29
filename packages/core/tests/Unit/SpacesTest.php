<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Internal\Models\DefaultMessage;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\Services\SpaceTableResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;

/*
|--------------------------------------------------------------------------
| Space — fluent builder
|--------------------------------------------------------------------------
*/

it('returns the same instance from every fluent setter', function (string $method, array $args): void {
    $space = new Space;

    expect($space->{$method}(...$args))->toBe($space);
})->with([
    'id' => ['id', ['crm']],
    'host' => ['host', [Channel::class]],
    'members' => ['members', [Message::class]],
    'withoutMembers' => ['withoutMembers', []],
    'channelType' => ['channelType', ['team']],
    'idStrategy' => ['idStrategy', ['ulid']],
    'aliasOf' => ['aliasOf', ['default']],
    'connection' => ['connection', ['tenant_eu']],
    'tables' => ['tables', [['messages' => 'x']]],
    'models' => ['models', [['message' => Message::class]]],
    'features' => ['features', [['threads' => true]]],
    'feature' => ['feature', ['threads', true]],
    'pipes' => ['pipes', [[]]],
    'resource' => ['resource', ['App\\Resource']],
]);

it('applies the documented builder defaults', function (): void {
    $space = new Space;

    expect($space->channelTypeKey())->toBe('messaging')
        ->and($space->featureEnabled('members'))->toBeTrue()
        ->and($space->featureEnabled('threads'))->toBeFalse()
        ->and($space->featureEnabled('mixed_members'))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Space::table() — three branches
|--------------------------------------------------------------------------
*/

it('prefers an explicit table map over a prefix or the config default', function (): void {
    $space = (new Space)->tables(['messages' => 'x'])->tablePrefix('crm_chat');

    expect($space->table('messages'))->toBe('x');
});

it('derives a table name from the space prefix when no explicit map exists', function (): void {
    $space = (new Space)->tablePrefix('crm_chat');

    expect($space->table('messages'))->toBe('crm_chat_messages');
});

it('resolves the compiled global table name with neither map nor prefix', function (): void {
    $space = materializeSpaceFixture(new Space);

    expect($space->table('messages'))->toBe('chatom_messages')
        ->and($space->table('messages'))->toBe(config('chatom.table_names.messages'));
});

it('names a database connection and includes it in the storage fingerprint', function (): void {
    $alpha = (new Space)->id('alpha')->connection('tenant_a')->tablePrefix('shared');
    $beta = (new Space)->id('beta')->connection('tenant_b')->tablePrefix('shared');

    expect($alpha->connectionName())->toBe('tenant_a')
        ->and($beta->connectionName())->toBe('tenant_b')
        ->and($alpha->storageFingerprint())->not->toBe($beta->storageFingerprint())
        ->and($alpha->table('messages'))->toBe($beta->table('messages'));
});

it('resolves the compiled default connection when no connection is named', function (): void {
    expect(materializeSpaceFixture(new Space)->connectionName())->toBe((string) config('database.default'));
});

/*
|--------------------------------------------------------------------------
| Space::model()
|--------------------------------------------------------------------------
*/

it('prefers the space model map over the config default', function (): void {
    $space = (new Space)->models(['message' => Channel::class]);

    expect($space->model('message'))->toBe(Channel::class);
});

it('resolves the compiled global model when the space has no override', function (): void {
    $space = materializeSpaceFixture(new Space);

    expect($space->model('message'))->toBe(DefaultMessage::class)
        ->and($space->model('message'))->toBe(config('chatom.models.message'));
});

/*
|--------------------------------------------------------------------------
| Space::featureEnabled()
|--------------------------------------------------------------------------
*/

it('returns the documented per-feature defaults', function (string $feature, bool $expected): void {
    expect((new Space)->featureEnabled($feature))->toBe($expected);
})->with([
    'members' => ['members', true],
    'reactions' => ['reactions', true],
    'attachments' => ['attachments', true],
    'pins' => ['pins', true],
    'reads' => ['reads', true],
    'extra_data' => ['extra_data', true],
    'threads' => ['threads', false],
    'mixed_members' => ['mixed_members', false],
    'unknown feature' => ['nope', false],
]);

it('lets a features map override the defaults', function (): void {
    $space = (new Space)->features(['threads' => true, 'reactions' => false]);

    expect($space->featureEnabled('threads'))->toBeTrue()
        ->and($space->featureEnabled('reactions'))->toBeFalse();
});

it('lets a single feature toggle override the default', function (): void {
    $space = (new Space)->feature('threads', true);

    expect($space->featureEnabled('threads'))->toBeTrue();
});

it('ties the members feature flag to withoutMembers()', function (): void {
    expect((new Space)->withoutMembers()->featureEnabled('members'))->toBeFalse()
        ->and((new Space)->members(Message::class)->featureEnabled('members'))->toBeTrue();
});

it('lets an explicit features map override the members flag', function (): void {
    $space = (new Space)->withoutMembers()->features(['members' => true]);

    expect($space->featureEnabled('members'))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Space::idStrategyKey()
|--------------------------------------------------------------------------
*/

it('prefers an explicit id strategy over the config default', function (): void {
    expect((new Space)->idStrategy('ulid')->idStrategyKey())->toBe('ulid');
});

it('resolves the compiled default id strategy', function (): void {
    expect(materializeSpaceFixture(new Space)->idStrategyKey())->toBe('uuid7')
        ->and(materializeSpaceFixture(new Space)->idStrategyKey())->toBe(config('chatom.ids.default'));
});

/*
|--------------------------------------------------------------------------
| Space::memberModel()
|--------------------------------------------------------------------------
*/

it('returns null for the member model when members are disabled', function (): void {
    expect((new Space)->withoutMembers()->memberModel())->toBeNull();
});

it('prefers an explicit member model over the auth user model', function (): void {
    expect((new Space)->members(Channel::class)->memberModel())->toBe(Channel::class);
});

it('falls back to the configured auth user model for members', function (): void {
    config()->set('auth.providers.users.model', 'App\\Models\\User');

    expect(materializeSpaceFixture(new Space)->memberModel())->toBe('App\\Models\\User')
        ->and((new Space)->memberModel())->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Space — setter -> accessor round-trips
|--------------------------------------------------------------------------
*/

it('round-trips the channel type through channelTypeKey()', function (): void {
    expect((new Space)->channelType('team')->channelTypeKey())->toBe('team');
});

it('round-trips the host model through hostModel()', function (): void {
    expect((new Space)->host(Channel::class)->hostModel())->toBe(Channel::class)
        ->and((new Space)->hostModel())->toBeNull();
});

it('round-trips the resource class through resourceClass()', function (): void {
    expect((new Space)->resource('App\\Filament\\ChatResource')->resourceClass())->toBe('App\\Filament\\ChatResource')
        ->and((new Space)->resourceClass())->toBeNull();
});

it('round-trips extra pipes through extraPipes()', function (): void {
    $pipes = ['App\\Pipes\\First', 'App\\Pipes\\Second'];

    expect((new Space)->pipes($pipes)->extraPipes())->toBe($pipes)
        ->and((new Space)->extraPipes())->toBe([]);
});

/*
|--------------------------------------------------------------------------
| DefaultSpaceProvider
|--------------------------------------------------------------------------
*/

it('resolves the built-in default space', function (): void {
    $space = materializeSpaceFixture((new DefaultSpaceProvider)->space(new Space));

    expect($space)->toBeInstanceOf(Space::class)
        ->and($space->getId())->toBe('default')
        ->and($space->channelTypeKey())->toBe('messaging')
        ->and($space->table('messages'))->toBe('chatom_messages');
});

/*
|--------------------------------------------------------------------------
| SpaceRegistry
|--------------------------------------------------------------------------
*/

it('round-trips a registered space through get()', function (): void {
    $registry = new SpaceRegistry;
    $space = (new Space)->id('crm');

    $registry = new SpaceRegistry(['crm' => $space]);

    expect($registry->get('crm'))->toBe($space);
});

it('registers a space from its provider', function (): void {
    $registry = new SpaceRegistry;

    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));

    expect($registry->get('default'))->toBeInstanceOf(Space::class)
        ->and($registry->get('default')->getId())->toBe('default');
});

it('reports membership via has()', function (): void {
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('crm'));

    expect($registry->has('crm'))->toBeTrue()
        ->and($registry->has('absent'))->toBeFalse();
});

it('lists every registered space via all()', function (): void {
    $registry = new SpaceRegistry;
    $first = (new Space)->id('first');
    $second = (new Space)->id('second');

    $registry = new SpaceRegistry(['first' => $first, 'second' => $second]);

    expect($registry->all())->toBe(['first' => $first, 'second' => $second]);
});

it('exposes the default space via default()', function (): void {
    ChatomConfig::override(['chatom.spaces' => [], 'chatom.default_space' => DefaultSpaceProvider::class]);
    $registry = app(SpaceRegistry::class);

    expect($registry->default())->toBe($registry->get('default'))
        ->and($registry->default()->getId())->toBe('default');
});

it('throws UnknownSpaceException for an unknown space', function (): void {
    (new SpaceRegistry)->get('unknown');
})->throws(UnknownSpaceException::class, 'Unknown chatom space [unknown].');

it('registers only the default space from an empty config list', function (): void {
    ChatomConfig::override(['chatom.spaces' => [], 'chatom.default_space' => DefaultSpaceProvider::class]);
    $registry = app(SpaceRegistry::class);

    expect($registry->has('default'))->toBeTrue()
        ->and($registry->default()->getId())->toBe('default')
        ->and($registry->all())->toHaveCount(1);
});

it('builds custom spaces from a config provider list', function (): void {
    ChatomConfig::override(['chatom.spaces' => [CrmSpaceProvider::class], 'chatom.default_space' => DefaultSpaceProvider::class]);
    $registry = app(SpaceRegistry::class);

    expect($registry->has('default'))->toBeTrue()
        ->and($registry->has('crm'))->toBeTrue()
        ->and($registry->get('crm')->table('messages'))->toBe('crm_chat_messages')
        ->and($registry->get('crm')->featureEnabled('threads'))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| SpaceTableResolver
|--------------------------------------------------------------------------
*/

it('delegates table resolution to the registry', function (): void {
    ChatomConfig::override(['chatom.spaces' => [CrmSpaceProvider::class], 'chatom.default_space' => DefaultSpaceProvider::class]);
    $registry = app(SpaceRegistry::class);
    $resolver = new SpaceTableResolver($registry);

    expect($resolver->table('default', 'messages'))->toBe('chatom_messages')
        ->and($resolver->table('crm', 'messages'))->toBe('crm_chat_messages');
});

it('resolves a directly registered space through the table resolver', function (): void {
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));

    $resolver = new SpaceTableResolver($registry);

    expect($resolver->table('default', 'messages'))->toBe('chatom_messages');
});

/**
 * Inline test provider exercising compiled configuration with a non-default space.
 */
