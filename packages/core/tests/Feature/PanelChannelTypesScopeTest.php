<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Spaces\DefaultChatPanel;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves the per-panel channel-type scope (Pc) gates ChannelService::create():
 * a panel that restricts allowedChannelTypes rejects any other type with
 * InvalidChannelTypeException before the transaction opens, while a panel without
 * a scope (null) accepts every registered type unchanged (parity). The guard is
 * an extra restriction layered on the default behaviour, so the unset case must
 * stay byte-for-byte identical to before Pc.
 *
 * direct() is deliberately exempt: it is the dedicated internal 'direct' special-
 * type API and bypasses the scope, so a scope that omits 'direct' must NOT block
 * a DM on a uuid-keyed panel.
 *
 * The custom panels carry no table prefix / model map and no idStrategy, so they
 * resolve to the default chatom_* schema (uuid7 keys) RefreshDatabase already
 * built — direct() is supported there out of the box.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Fixtures — Chatable stub, panel registration, service accessor
// ---------------------------------------------------------------------------

function scopeActor(string|int $id = 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686', string $name = 'Alice'): Chatable
{
    return new class($id, $name) implements Chatable
    {
        public function __construct(
            private readonly string|int $id,
            private readonly string $name,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->name;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * Register a fresh PanelRegistry singleton with the built-in default panel plus
 * the given custom panel(s).
 */
function registerScopePanels(Panel ...$panels): void
{
    $registry = new PanelRegistry;
    $registry->register((new DefaultChatPanel)->resolve());

    foreach ($panels as $panel) {
        $registry->register($panel);
    }

    app()->instance(PanelRegistry::class, $registry);
}

function scopeChannelService(): ChannelService
{
    return app(ChannelService::class);
}

// ===========================================================================
// C. create() — a type outside the panel scope is rejected before the txn
// ===========================================================================

it('rejects creating a channel of a type outside the panel scope', function (): void {
    registerScopePanels(
        (new Panel)->id('scoped')->channelType('messaging')
            ->channelTypes(['messaging']),
    );

    scopeChannelService()->create(new CreateChannelData(
        type: 'team',
        createdBy: '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49',
        panel: 'scoped',
    ));
})->throws(
    InvalidChannelTypeException::class,
    'Channel type [team] is not allowed on panel [scoped].',
);

it('does not persist anything when the scope rejects the type (guard precedes the txn)', function (): void {
    registerScopePanels(
        (new Panel)->id('scoped')->channelType('messaging')
            ->channelTypes(['messaging']),
    );

    try {
        scopeChannelService()->create(new CreateChannelData(
            type: 'team',
            createdBy: '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49',
            panel: 'scoped',
        ));
        test()->fail('Expected InvalidChannelTypeException for a type outside the panel scope.');
    } catch (InvalidChannelTypeException) {
        // The guard runs before DB::transaction, so no channel row is written.
        expect(Channel::query()->count())->toBe(0);
    }
});

it('creates a channel whose type IS within the panel scope', function (): void {
    registerScopePanels(
        (new Panel)->id('scoped')->channelType('messaging')
            ->channelTypes(['messaging']),
    );

    $channel = scopeChannelService()->create(new CreateChannelData(
        type: 'messaging',
        createdBy: '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49',
        panel: 'scoped',
    ));

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe('messaging');
});

it('allows every type a multi-type scope lists', function (string $type): void {
    registerScopePanels(
        (new Panel)->id('multi')->channelType('messaging')
            ->channelTypes(['messaging', 'team']),
    );

    $channel = scopeChannelService()->create(new CreateChannelData(
        type: $type,
        createdBy: '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49',
        panel: 'multi',
    ));

    expect($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe($type);
})->with([
    'messaging' => ['messaging'],
    'team' => ['team'],
]);

// ===========================================================================
// C. parity — a panel without a scope (null) accepts any valid type
// ===========================================================================

it('creates any valid type on a panel without a channel-type scope (parity)', function (string $type): void {
    // No channelTypes() call => allowedChannelTypes() is null => the guard is a
    // no-op and behaviour is identical to before Pc.
    registerScopePanels(
        (new Panel)->id('open')->channelType('messaging'),
    );

    $channel = scopeChannelService()->create(new CreateChannelData(
        type: $type,
        createdBy: '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49',
        panel: 'open',
    ));

    expect($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe($type);
})->with([
    'messaging' => ['messaging'],
    'team' => ['team'],
    'support' => ['support'],
]);

it('creates any valid type on the default panel, which carries no scope (parity)', function (): void {
    registerScopePanels();

    $channel = scopeChannelService()->create(new CreateChannelData(
        type: 'team',
        createdBy: '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49',
    ));

    expect($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe('team');
});

// ===========================================================================
// C. direct() — exempt from the scope (dedicated special-type API)
// ===========================================================================

it('lets direct() create a DM on a scoped panel even when the scope omits direct', function (): void {
    // The panel scope only allows 'messaging' (no 'direct'), but direct() bypasses
    // the create() scope guard entirely, so the deterministic DM is created without
    // an InvalidChannelTypeException. The panel is uuid7-keyed (no idStrategy), so
    // direct() is supported.
    registerScopePanels(
        (new Panel)->id('scoped')->channelType('messaging')
            ->channelTypes(['messaging']),
    );

    $a = scopeActor('ba513e5d-1619-1430-cd09-0b44b34598d5');
    $b = scopeActor('2549140f-3853-bbd8-0593-0f68ab627390');

    $channel = scopeChannelService()->direct($a, $b, panel: 'scoped');

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe('direct')
        ->and($channel->frozen)->toBeTrue();
});
