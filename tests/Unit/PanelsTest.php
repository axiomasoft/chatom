<?php

declare(strict_types=1);

use Chatom\Exceptions\Panels\UnknownPanelException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Panels\ChatPanelProvider;
use Chatom\Panels\DefaultChatPanel;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Panels\PanelTableResolver;

/*
|--------------------------------------------------------------------------
| Panel — fluent builder
|--------------------------------------------------------------------------
*/

it('returns the same instance from every fluent setter', function (string $method, array $args): void {
    $panel = new Panel;

    expect($panel->{$method}(...$args))->toBe($panel);
})->with([
    'id' => ['id', ['crm']],
    'host' => ['host', [Channel::class]],
    'participants' => ['participants', [Message::class]],
    'withoutParticipants' => ['withoutParticipants', []],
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
    $panel = new Panel;

    expect($panel->channelTypeKey())->toBe('messaging')
        ->and($panel->featureEnabled('participants'))->toBeTrue()
        ->and($panel->featureEnabled('threads'))->toBeFalse()
        ->and($panel->featureEnabled('mixed_participants'))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Panel::table() — three branches
|--------------------------------------------------------------------------
*/

it('prefers an explicit table map over a prefix or the config default', function (): void {
    $panel = (new Panel)->tables(['messages' => 'x'])->tablePrefix('crm_chat');

    expect($panel->table('messages'))->toBe('x');
});

it('derives a table name from the panel prefix when no explicit map exists', function (): void {
    $panel = (new Panel)->tablePrefix('crm_chat');

    expect($panel->table('messages'))->toBe('crm_chat_messages');
});

it('falls back to the global config table name with neither map nor prefix', function (): void {
    $panel = new Panel;

    expect($panel->table('messages'))->toBe('chatom_messages')
        ->and($panel->table('messages'))->toBe(config('chatom.table_names.messages'));
});

it('names a database connection and includes it in the storage fingerprint', function (): void {
    $alpha = (new Panel)->id('alpha')->connection('tenant_a')->tablePrefix('shared');
    $beta = (new Panel)->id('beta')->connection('tenant_b')->tablePrefix('shared');

    expect($alpha->connectionName())->toBe('tenant_a')
        ->and($beta->connectionName())->toBe('tenant_b')
        ->and($alpha->storageFingerprint())->not->toBe($beta->storageFingerprint())
        ->and($alpha->table('messages'))->toBe($beta->table('messages'));
});

it('falls back to database.default when no connection is named', function (): void {
    expect((new Panel)->connectionName())->toBe((string) config('database.default'));
});

/*
|--------------------------------------------------------------------------
| Panel::model()
|--------------------------------------------------------------------------
*/

it('prefers the panel model map over the config default', function (): void {
    $panel = (new Panel)->models(['message' => Channel::class]);

    expect($panel->model('message'))->toBe(Channel::class);
});

it('falls back to the global config model when the panel has no override', function (): void {
    $panel = new Panel;

    expect($panel->model('message'))->toBe(Message::class)
        ->and($panel->model('message'))->toBe(config('chatom.models.message'));
});

/*
|--------------------------------------------------------------------------
| Panel::featureEnabled()
|--------------------------------------------------------------------------
*/

it('returns the documented per-feature defaults', function (string $feature, bool $expected): void {
    expect((new Panel)->featureEnabled($feature))->toBe($expected);
})->with([
    'participants' => ['participants', true],
    'reactions' => ['reactions', true],
    'attachments' => ['attachments', true],
    'pins' => ['pins', true],
    'reads' => ['reads', true],
    'extra_data' => ['extra_data', true],
    'threads' => ['threads', false],
    'mixed_participants' => ['mixed_participants', false],
    'unknown feature' => ['nope', false],
]);

it('lets a features map override the defaults', function (): void {
    $panel = (new Panel)->features(['threads' => true, 'reactions' => false]);

    expect($panel->featureEnabled('threads'))->toBeTrue()
        ->and($panel->featureEnabled('reactions'))->toBeFalse();
});

it('lets a single feature toggle override the default', function (): void {
    $panel = (new Panel)->feature('threads', true);

    expect($panel->featureEnabled('threads'))->toBeTrue();
});

it('ties the participants feature flag to withoutParticipants()', function (): void {
    expect((new Panel)->withoutParticipants()->featureEnabled('participants'))->toBeFalse()
        ->and((new Panel)->participants(Message::class)->featureEnabled('participants'))->toBeTrue();
});

it('lets an explicit features map override the participants flag', function (): void {
    $panel = (new Panel)->withoutParticipants()->features(['participants' => true]);

    expect($panel->featureEnabled('participants'))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Panel::idStrategyKey()
|--------------------------------------------------------------------------
*/

it('prefers an explicit id strategy over the config default', function (): void {
    expect((new Panel)->idStrategy('ulid')->idStrategyKey())->toBe('ulid');
});

it('falls back to the global default id strategy', function (): void {
    expect((new Panel)->idStrategyKey())->toBe('uuid7')
        ->and((new Panel)->idStrategyKey())->toBe(config('chatom.ids.default'));
});

/*
|--------------------------------------------------------------------------
| Panel::participantModel()
|--------------------------------------------------------------------------
*/

it('returns null for the participant model when participants are disabled', function (): void {
    expect((new Panel)->withoutParticipants()->participantModel())->toBeNull();
});

it('prefers an explicit participant model over the auth user model', function (): void {
    expect((new Panel)->participants(Channel::class)->participantModel())->toBe(Channel::class);
});

it('falls back to the configured auth user model for participants', function (): void {
    config()->set('auth.providers.users.model', 'App\\Models\\User');

    expect((new Panel)->participantModel())->toBe('App\\Models\\User')
        ->and((new Panel)->participantModel())->toBe(config('auth.providers.users.model'));
});

/*
|--------------------------------------------------------------------------
| Panel — setter -> accessor round-trips
|--------------------------------------------------------------------------
*/

it('round-trips the channel type through channelTypeKey()', function (): void {
    expect((new Panel)->channelType('team')->channelTypeKey())->toBe('team');
});

it('round-trips the host model through hostModel()', function (): void {
    expect((new Panel)->host(Channel::class)->hostModel())->toBe(Channel::class)
        ->and((new Panel)->hostModel())->toBeNull();
});

it('round-trips the resource class through resourceClass()', function (): void {
    expect((new Panel)->resource('App\\Filament\\ChatResource')->resourceClass())->toBe('App\\Filament\\ChatResource')
        ->and((new Panel)->resourceClass())->toBeNull();
});

it('round-trips extra pipes through extraPipes()', function (): void {
    $pipes = ['App\\Pipes\\First', 'App\\Pipes\\Second'];

    expect((new Panel)->pipes($pipes)->extraPipes())->toBe($pipes)
        ->and((new Panel)->extraPipes())->toBe([]);
});

/*
|--------------------------------------------------------------------------
| DefaultChatPanel
|--------------------------------------------------------------------------
*/

it('resolves the built-in default panel', function (): void {
    $panel = (new DefaultChatPanel)->resolve();

    expect($panel)->toBeInstanceOf(Panel::class)
        ->and($panel->getId())->toBe('default')
        ->and($panel->channelTypeKey())->toBe('messaging')
        ->and($panel->table('messages'))->toBe('chatom_messages');
});

/*
|--------------------------------------------------------------------------
| PanelRegistry
|--------------------------------------------------------------------------
*/

it('round-trips a registered panel through get()', function (): void {
    $registry = new PanelRegistry;
    $panel = (new Panel)->id('crm');

    $registry->register($panel);

    expect($registry->get('crm'))->toBe($panel);
});

it('registers a panel from its provider', function (): void {
    $registry = new PanelRegistry;

    $registry->registerProvider(new DefaultChatPanel);

    expect($registry->get('default'))->toBeInstanceOf(Panel::class)
        ->and($registry->get('default')->getId())->toBe('default');
});

it('reports membership via has()', function (): void {
    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('crm'));

    expect($registry->has('crm'))->toBeTrue()
        ->and($registry->has('absent'))->toBeFalse();
});

it('lists every registered panel via all()', function (): void {
    $registry = new PanelRegistry;
    $first = (new Panel)->id('first');
    $second = (new Panel)->id('second');

    $registry->register($first);
    $registry->register($second);

    expect($registry->all())->toBe(['first' => $first, 'second' => $second]);
});

it('exposes the default panel via default()', function (): void {
    $registry = PanelRegistry::fromConfig([], DefaultChatPanel::class);

    expect($registry->default())->toBe($registry->get('default'))
        ->and($registry->default()->getId())->toBe('default');
});

it('throws UnknownPanelException for an unknown panel', function (): void {
    (new PanelRegistry)->get('unknown');
})->throws(UnknownPanelException::class, 'Unknown chatom panel [unknown].');

it('registers only the default panel from an empty config list', function (): void {
    $registry = PanelRegistry::fromConfig([], DefaultChatPanel::class);

    expect($registry->has('default'))->toBeTrue()
        ->and($registry->default()->getId())->toBe('default')
        ->and($registry->all())->toHaveCount(1);
});

it('builds custom panels from a config provider list', function (): void {
    $registry = PanelRegistry::fromConfig([CrmPanelProvider::class], DefaultChatPanel::class);

    expect($registry->has('default'))->toBeTrue()
        ->and($registry->has('crm'))->toBeTrue()
        ->and($registry->get('crm')->table('messages'))->toBe('crm_chat_messages')
        ->and($registry->get('crm')->featureEnabled('threads'))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| PanelTableResolver
|--------------------------------------------------------------------------
*/

it('delegates table resolution to the registry', function (): void {
    $registry = PanelRegistry::fromConfig([CrmPanelProvider::class], DefaultChatPanel::class);
    $resolver = new PanelTableResolver($registry);

    expect($resolver->table('default', 'messages'))->toBe('chatom_messages')
        ->and($resolver->table('crm', 'messages'))->toBe('crm_chat_messages');
});

it('resolves a directly registered panel through the table resolver', function (): void {
    $registry = new PanelRegistry;
    $registry->register((new DefaultChatPanel)->resolve());

    $resolver = new PanelTableResolver($registry);

    expect($resolver->table('default', 'messages'))->toBe('chatom_messages');
});

/**
 * Inline test provider exercising fromConfig() with a non-default panel.
 */
final class CrmPanelProvider extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('crm')
            ->tablePrefix('crm_chat')
            ->features(['threads' => true]);
    }
}
