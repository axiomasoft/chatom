<?php

declare(strict_types=1);

use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;

/**
 * Unit coverage for the per-space policy override resolver (Pb): forChannel/
 * forMessage pick the space-declared override class when the model's `space`
 * discriminator names a registered space that overrode the policy, otherwise the
 * default policy. An unknown space name fails closed. A missing or non-string
 * `space` attribute names the default space's own rows.
 *
 * The resolver does $container->make($class), so the fixtures extend the default
 * policies (readonly, as PHP requires) and are autowired with their real
 * dependencies straight from the app container; no DB is touched (the policy is
 * only constructed here, never invoked).
 */

/**
 * Register a fresh SpaceRegistry holding the default space plus the given custom
 * space(s) as the container singleton the resolver reads from.
 */
function registerPolicySpaces(Space ...$spaces): SpaceRegistry
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new DefaultSpaceProvider)->space(new Space));

    foreach ($spaces as $space) {
        $registry = spaceRegistryFixture($registry, $space);
    }

    app()->instance(SpaceRegistry::class, $registry);

    return $registry;
}

function policyResolver(): SpacePolicyResolver
{
    return app(SpacePolicyResolver::class);
}

/**
 * A bare Channel carrying only its `space` discriminator (no DB row needed: the
 * resolver reads the attribute and constructs the policy, nothing more).
 */
function channelOnSpace(mixed $space): Channel
{
    $channel = new (config('chatom.models.channel'));
    $channel->setAttribute('space', $space);

    return $channel;
}

function messageOnSpace(mixed $space): Message
{
    $message = new (config('chatom.models.message'));
    $message->setAttribute('space', $space);

    return $message;
}

// ===========================================================================
// A custom channel policy a space may swap in (readonly subclass per PHP rules).
// ===========================================================================

// ===========================================================================
// Foreign policy fixtures — classes that do NOT extend the default policies, so
// classFor()'s is_a($class, $default, true) guard must reject them (Unit R1).
// Intentionally bare: no inheritance from ChannelPolicy/MessagePolicy.
// ===========================================================================

// ===========================================================================
// forChannel — override wins, default otherwise
// ===========================================================================

it('resolves the space override class for a channel whose space declared one', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $policy = policyResolver()->forChannel(channelOnSpace('custom'));

    expect($policy)->toBeInstanceOf(FixtureChannelPolicy::class)
        ->and($policy)->toBeInstanceOf(ChannelPolicy::class);
});

it('resolves the default ChannelPolicy for a registered space with no channel override', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom'),
    );

    $policy = policyResolver()->forChannel(channelOnSpace('custom'));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('throws when the channel space is not registered', function (): void {
    registerPolicySpaces();

    expect(fn () => policyResolver()->forChannel(channelOnSpace('ghost')))
        ->toThrow(UnknownSpaceException::class, 'Unknown chatom space [ghost].');
});

it('resolves the default ChannelPolicy when the channel space attribute is null', function (): void {
    // null is not a string, so spaceOf() short-circuits to the default space even
    // though a non-default space with an override exists in the registry.
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $policy = policyResolver()->forChannel(channelOnSpace(null));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('resolves the default ChannelPolicy when the channel space attribute is not a string', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $policy = policyResolver()->forChannel(channelOnSpace(123));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('honours a channel override only on its own space, default policy on the default space', function (): void {
    // The override is scoped to 'custom'; a model on the default space must keep
    // the default policy even though an override exists elsewhere (parity).
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $resolver = policyResolver();

    expect($resolver->forChannel(channelOnSpace('custom')))->toBeInstanceOf(FixtureChannelPolicy::class)
        ->and($resolver->forChannel(channelOnSpace('default')))->not->toBeInstanceOf(FixtureChannelPolicy::class)
        ->and($resolver->forChannel(channelOnSpace('default')))->toBeInstanceOf(ChannelPolicy::class);
});

it('ignores a message-only override when resolving the channel policy', function (): void {
    // A space that overrides ONLY 'message' must not affect forChannel().
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    $policy = policyResolver()->forChannel(channelOnSpace('custom'));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

// ===========================================================================
// forMessage — override wins, default otherwise
// ===========================================================================

it('resolves the space override class for a message whose space declared one', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    $policy = policyResolver()->forMessage(messageOnSpace('custom'));

    expect($policy)->toBeInstanceOf(FixtureMessagePolicy::class)
        ->and($policy)->toBeInstanceOf(MessagePolicy::class);
});

it('resolves the default MessagePolicy for a registered space with no message override', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom'),
    );

    $policy = policyResolver()->forMessage(messageOnSpace('custom'));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('throws when the message space is not registered', function (): void {
    registerPolicySpaces();

    expect(fn () => policyResolver()->forMessage(messageOnSpace('ghost')))
        ->toThrow(UnknownSpaceException::class, 'Unknown chatom space [ghost].');
});

it('resolves the default MessagePolicy when the message space attribute is null', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    $policy = policyResolver()->forMessage(messageOnSpace(null));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('resolves the default MessagePolicy when the message space attribute is not a string', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    $policy = policyResolver()->forMessage(messageOnSpace(123));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('ignores a channel-only override when resolving the message policy', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $policy = policyResolver()->forMessage(messageOnSpace('custom'));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('resolves both overrides independently when a space declares channel and message policies', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies([
            'channel' => FixtureChannelPolicy::class,
            'message' => FixtureMessagePolicy::class,
        ]),
    );

    $resolver = policyResolver();

    expect($resolver->forChannel(channelOnSpace('custom')))->toBeInstanceOf(FixtureChannelPolicy::class)
        ->and($resolver->forMessage(messageOnSpace('custom')))->toBeInstanceOf(FixtureMessagePolicy::class);
});

// ===========================================================================
// classFor() guard (Unit R1) — a space override that does NOT extend the default
// policy is a configuration error and must fail loudly at resolution, not later
// at the eventual covariant method call.
// ===========================================================================

it('throws when a channel space override does not extend the default ChannelPolicy', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['channel' => ForeignChannelPolicy::class]),
    );

    expect(fn () => policyResolver()->forChannel(channelOnSpace('custom')))
        ->toThrow(
            InvalidArgumentException::class,
            'Space policy ['.ForeignChannelPolicy::class.'] for [channel] must extend ['.ChannelPolicy::class.'].',
        );
});

it('throws when a message space override does not extend the default MessagePolicy', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['message' => ForeignMessagePolicy::class]),
    );

    expect(fn () => policyResolver()->forMessage(messageOnSpace('custom')))
        ->toThrow(
            InvalidArgumentException::class,
            'Space policy ['.ForeignMessagePolicy::class.'] for [message] must extend ['.MessagePolicy::class.'].',
        );
});

it('does not throw for a valid channel override that extends the default (control)', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    expect(policyResolver()->forChannel(channelOnSpace('custom')))
        ->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('does not throw for a valid message override that extends the default (control)', function (): void {
    registerPolicySpaces(
        (new Space)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    expect(policyResolver()->forMessage(messageOnSpace('custom')))
        ->toBeInstanceOf(FixtureMessagePolicy::class);
});
