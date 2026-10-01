<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Exceptions\InvalidChannelTypeException;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Proves the per-space channel-type scope (Pc) gates ChannelService::create():
 * a space that restricts allowedChannelTypes rejects any other type with
 * InvalidChannelTypeException before the transaction opens, while a space without
 * a scope (null) accepts every registered type unchanged (parity). The guard is
 * an extra restriction layered on the default behaviour, so the unset case must
 * stay byte-for-byte identical to before Pc.
 *
 * direct() is deliberately exempt: it is the dedicated internal 'direct' special-
 * type API and bypasses the scope, so a scope that omits 'direct' must NOT block
 * a DM on a uuid-keyed space.
 *
 * The custom spaces carry no table prefix / model map and no idStrategy, so they
 * resolve to the default chatom_* schema (uuid7 keys) RefreshDatabase already
 * built — direct() is supported there out of the box.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Fixtures — Actor stub, space registration, service accessor
// ---------------------------------------------------------------------------

function scopeActor(string|int $id = 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686', string $name = 'Alice'): Actor
{
    return new class($id, $name) implements Actor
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
 * Register a fresh SpaceRegistry singleton with the built-in default space plus
 * the given custom space(s).
 */
function registerScopeSpaces(Space ...$spaces): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));

    foreach ($spaces as $space) {
        $registry = spaceRegistryFixture($registry, $space);
    }

    app()->instance(SpaceRegistry::class, $registry);
}

function scopeChannelService(): ChannelService
{
    return app(ChannelService::class);
}

// ===========================================================================
// C. create() — a type outside the space scope is rejected before the txn
// ===========================================================================

it('rejects creating a channel of a type outside the space scope', function (): void {
    registerScopeSpaces(
        (new Space)->id('scoped')->tablePrefix('chatom')->channelType('messaging')
            ->channelTypes(['messaging']),
    );

    scopeChannelService()->create(new CreateChannelInput(
        type: 'team',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        space: 'scoped',
    ));
})->throws(
    InvalidChannelTypeException::class,
    'Channel type [team] is not allowed on space [scoped].',
);

it('does not persist anything when the scope rejects the type (guard precedes the txn)', function (): void {
    registerScopeSpaces(
        (new Space)->id('scoped')->tablePrefix('chatom')->channelType('messaging')
            ->channelTypes(['messaging']),
    );

    try {
        scopeChannelService()->create(new CreateChannelInput(
            type: 'team',
            createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
            space: 'scoped',
        ));
        test()->fail('Expected InvalidChannelTypeException for a type outside the space scope.');
    } catch (InvalidChannelTypeException) {
        // The guard runs before DB::transaction, so no channel row is written.
        expect(Channel::query()->count())->toBe(0);
    }
});

it('creates a channel whose type IS within the space scope', function (): void {
    registerScopeSpaces(
        (new Space)->id('scoped')->tablePrefix('chatom')->channelType('messaging')
            ->channelTypes(['messaging']),
    );

    $channel = scopeChannelService()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        space: 'scoped',
    ));

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe('messaging');
});

it('allows every type a multi-type scope lists', function (string $type): void {
    registerScopeSpaces(
        (new Space)->id('multi')->tablePrefix('chatom')->channelType('messaging')
            ->channelTypes(['messaging', 'team']),
    );

    $channel = scopeChannelService()->create(new CreateChannelInput(
        type: $type,
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        space: 'multi',
    ));

    expect($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe($type);
})->with([
    'messaging' => ['messaging'],
    'team' => ['team'],
]);

// ===========================================================================
// C. parity — a space without a scope (null) accepts any valid type
// ===========================================================================

it('creates any valid type on a space without a channel-type scope (parity)', function (string $type): void {
    // No channelTypes() call => allowedChannelTypes() is null => the guard is a
    // no-op and behaviour is identical to before Pc.
    registerScopeSpaces(
        (new Space)->id('open')->tablePrefix('chatom')->channelType('messaging'),
    );

    $channel = scopeChannelService()->create(new CreateChannelInput(
        type: $type,
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
        space: 'open',
    ));

    expect($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe($type);
})->with([
    'messaging' => ['messaging'],
    'team' => ['team'],
    'support' => ['support'],
]);

it('creates any valid type on the default space, which carries no scope (parity)', function (): void {
    registerScopeSpaces();

    $channel = scopeChannelService()->create(new CreateChannelInput(
        type: 'team',
        createdBy: ActorRef::of('user', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'),
    ));

    expect($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe('team');
});

// ===========================================================================
// C. direct() — exempt from the scope (dedicated special-type API)
// ===========================================================================

it('lets direct() create a DM on a scoped space even when the scope omits direct', function (): void {
    // The space scope only allows 'messaging' (no 'direct'), but direct() bypasses
    // the create() scope guard entirely, so the deterministic DM is created without
    // an InvalidChannelTypeException. The space is uuid7-keyed (no idStrategy), so
    // direct() is supported.
    registerScopeSpaces(
        (new Space)->id('scoped')->tablePrefix('chatom')->channelType('messaging')
            ->channelTypes(['messaging']),
    );

    $a = scopeActor('ba513e5d-1619-1430-cd09-0b44b34598d5');
    $b = scopeActor('2549140f-3853-bbd8-0593-0f68ab627390');

    $channel = scopeChannelService()->direct($a, $b, space: 'scoped');

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->exists)->toBeTrue()
        ->and($channel->type)->toBe('direct')
        ->and($channel->frozen)->toBeTrue();
});
