<?php

declare(strict_types=1);

use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Panels\DefaultChatPanel;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Policies\Channels\ChannelPolicy;
use Chatom\Policies\Messages\MessagePolicy;
use Chatom\Policies\Panels\PanelPolicyResolver;
use InvalidArgumentException;

/**
 * Unit coverage for the per-panel policy override resolver (Pb): forChannel/
 * forMessage pick the panel-declared override class when the model's `panel`
 * discriminator names a registered panel that overrode the policy, otherwise the
 * default policy. An unknown panel name, a missing one, or a non-string `panel`
 * attribute all fall back to the default panel — and thus the default policy.
 *
 * The resolver does $container->make($class), so the fixtures extend the default
 * policies (readonly, as PHP requires) and are autowired with their real
 * dependencies straight from the app container; no DB is touched (the policy is
 * only constructed here, never invoked).
 */

/**
 * Register a fresh PanelRegistry holding the default panel plus the given custom
 * panel(s) as the container singleton the resolver reads from.
 */
function registerPolicyPanels(Panel ...$panels): PanelRegistry
{
    $registry = new PanelRegistry;
    $registry->register((new DefaultChatPanel)->resolve());

    foreach ($panels as $panel) {
        $registry->register($panel);
    }

    app()->instance(PanelRegistry::class, $registry);

    return $registry;
}

function policyResolver(): PanelPolicyResolver
{
    return app(PanelPolicyResolver::class);
}

/**
 * A bare Channel carrying only its `panel` discriminator (no DB row needed: the
 * resolver reads the attribute and constructs the policy, nothing more).
 */
function channelOnPanel(mixed $panel): Channel
{
    $channel = new Channel;
    $channel->setAttribute('panel', $panel);

    return $channel;
}

function messageOnPanel(mixed $panel): Message
{
    $message = new Message;
    $message->setAttribute('panel', $panel);

    return $message;
}

// ===========================================================================
// A custom channel policy a panel may swap in (readonly subclass per PHP rules).
// ===========================================================================

final readonly class FixtureChannelPolicy extends ChannelPolicy {}

final readonly class FixtureMessagePolicy extends MessagePolicy {}

// ===========================================================================
// Foreign policy fixtures — classes that do NOT extend the default policies, so
// classFor()'s is_a($class, $default, true) guard must reject them (Unit R1).
// Intentionally bare: no inheritance from ChannelPolicy/MessagePolicy.
// ===========================================================================

final readonly class ForeignChannelPolicy {}

final readonly class ForeignMessagePolicy {}

// ===========================================================================
// forChannel — override wins, default otherwise
// ===========================================================================

it('resolves the panel override class for a channel whose panel declared one', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $policy = policyResolver()->forChannel(channelOnPanel('custom'));

    expect($policy)->toBeInstanceOf(FixtureChannelPolicy::class)
        ->and($policy)->toBeInstanceOf(ChannelPolicy::class);
});

it('resolves the default ChannelPolicy for a registered panel with no channel override', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom'),
    );

    $policy = policyResolver()->forChannel(channelOnPanel('custom'));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('resolves the default ChannelPolicy when the channel panel is not registered', function (): void {
    registerPolicyPanels();

    $policy = policyResolver()->forChannel(channelOnPanel('ghost'));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('resolves the default ChannelPolicy when the channel panel attribute is null', function (): void {
    // null is not a string, so panelOf() short-circuits to the default panel even
    // though a non-default panel with an override exists in the registry.
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $policy = policyResolver()->forChannel(channelOnPanel(null));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('resolves the default ChannelPolicy when the channel panel attribute is not a string', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $policy = policyResolver()->forChannel(channelOnPanel(123));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('honours a channel override only on its own panel, default policy on the default panel', function (): void {
    // The override is scoped to 'custom'; a model on the default panel must keep
    // the default policy even though an override exists elsewhere (parity).
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $resolver = policyResolver();

    expect($resolver->forChannel(channelOnPanel('custom')))->toBeInstanceOf(FixtureChannelPolicy::class)
        ->and($resolver->forChannel(channelOnPanel('default')))->not->toBeInstanceOf(FixtureChannelPolicy::class)
        ->and($resolver->forChannel(channelOnPanel('default')))->toBeInstanceOf(ChannelPolicy::class);
});

it('ignores a message-only override when resolving the channel policy', function (): void {
    // A panel that overrides ONLY 'message' must not affect forChannel().
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    $policy = policyResolver()->forChannel(channelOnPanel('custom'));

    expect($policy)->toBeInstanceOf(ChannelPolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureChannelPolicy::class);
});

// ===========================================================================
// forMessage — override wins, default otherwise
// ===========================================================================

it('resolves the panel override class for a message whose panel declared one', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    $policy = policyResolver()->forMessage(messageOnPanel('custom'));

    expect($policy)->toBeInstanceOf(FixtureMessagePolicy::class)
        ->and($policy)->toBeInstanceOf(MessagePolicy::class);
});

it('resolves the default MessagePolicy for a registered panel with no message override', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom'),
    );

    $policy = policyResolver()->forMessage(messageOnPanel('custom'));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('resolves the default MessagePolicy when the message panel is not registered', function (): void {
    registerPolicyPanels();

    $policy = policyResolver()->forMessage(messageOnPanel('ghost'));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('resolves the default MessagePolicy when the message panel attribute is null', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    $policy = policyResolver()->forMessage(messageOnPanel(null));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('resolves the default MessagePolicy when the message panel attribute is not a string', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    $policy = policyResolver()->forMessage(messageOnPanel(123));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('ignores a channel-only override when resolving the message policy', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    $policy = policyResolver()->forMessage(messageOnPanel('custom'));

    expect($policy)->toBeInstanceOf(MessagePolicy::class)
        ->and($policy)->not->toBeInstanceOf(FixtureMessagePolicy::class);
});

it('resolves both overrides independently when a panel declares channel and message policies', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies([
            'channel' => FixtureChannelPolicy::class,
            'message' => FixtureMessagePolicy::class,
        ]),
    );

    $resolver = policyResolver();

    expect($resolver->forChannel(channelOnPanel('custom')))->toBeInstanceOf(FixtureChannelPolicy::class)
        ->and($resolver->forMessage(messageOnPanel('custom')))->toBeInstanceOf(FixtureMessagePolicy::class);
});

// ===========================================================================
// classFor() guard (Unit R1) — a panel override that does NOT extend the default
// policy is a configuration error and must fail loudly at resolution, not later
// at the eventual covariant method call.
// ===========================================================================

it('throws when a channel panel override does not extend the default ChannelPolicy', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['channel' => ForeignChannelPolicy::class]),
    );

    expect(fn () => policyResolver()->forChannel(channelOnPanel('custom')))
        ->toThrow(
            InvalidArgumentException::class,
            'Panel policy ['.ForeignChannelPolicy::class.'] for [channel] must extend ['.ChannelPolicy::class.'].',
        );
});

it('throws when a message panel override does not extend the default MessagePolicy', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['message' => ForeignMessagePolicy::class]),
    );

    expect(fn () => policyResolver()->forMessage(messageOnPanel('custom')))
        ->toThrow(
            InvalidArgumentException::class,
            'Panel policy ['.ForeignMessagePolicy::class.'] for [message] must extend ['.MessagePolicy::class.'].',
        );
});

it('does not throw for a valid channel override that extends the default (control)', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['channel' => FixtureChannelPolicy::class]),
    );

    expect(policyResolver()->forChannel(channelOnPanel('custom')))
        ->toBeInstanceOf(FixtureChannelPolicy::class);
});

it('does not throw for a valid message override that extends the default (control)', function (): void {
    registerPolicyPanels(
        (new Panel)->id('custom')->policies(['message' => FixtureMessagePolicy::class]),
    );

    expect(policyResolver()->forMessage(messageOnPanel('custom')))
        ->toBeInstanceOf(FixtureMessagePolicy::class);
});
