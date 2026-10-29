<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookEndpoints;
use Chatom\Webhooks\Data\RegisterWebhookEndpoint;
use Chatom\Webhooks\Enums\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Privacy is a property of the event family's schema (F12): a family declares which data keys are recipient-private,
 * the shared copy drops them, a shared envelope that still carries one fails closed, and webhook endpoints subscribe
 * only to shared families of the catalog.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
});

function privacyFamily(string $wireKey = 'acme.vote.cast', EventAudience $audience = EventAudience::Shared, EventKind $kind = EventKind::DomainFact): EventFamily
{
    return new EventFamily($wireKey, $wireKey, $kind, $audience, $wireKey, 'message', 'snapshot', owner: 'acme', viewerFields: ['voted']);
}

it('drops the viewer fields of the family from the shared copy', function (): void {
    $family = privacyFamily();

    expect(EventEnvelope::sharedData($family, ['message_id' => 'm-1', 'tally' => 3, 'voted' => true]))->toBe(['message_id' => 'm-1', 'tally' => 3]);
});

it('fails closed when a shared envelope carries a declared viewer field', function (): void {
    $family = privacyFamily();
    $actor = ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f');

    $envelopes = app(EventEnvelopeFactory::class);

    expect(fn () => $envelopes->wrap(wireKey: $family, id: 'acme.vote.cast:1', data: ['message_id' => 'm-1', 'voted' => true], space: 'default', actor: $actor))
        ->toThrow(LogicException::class, 'viewer field [voted]');

    $envelope = $envelopes->wrap(wireKey: $family, id: 'acme.vote.cast:1', data: EventEnvelope::sharedData($family, ['message_id' => 'm-1', 'voted' => true]), space: 'default', actor: $actor)->toArray();

    expect($envelope['data'])->toBe(['message_id' => 'm-1']);
});

it('lets a viewer-audience envelope carry its viewer fields', function (): void {
    $family = privacyFamily('acme.vote.state', EventAudience::Viewer, EventKind::ViewerProjection);

    $envelope = app(EventEnvelopeFactory::class)->wrap(
        wireKey: $family, id: 'acme.vote.state:1', data: ['message_id' => 'm-1', 'voted' => true], space: 'default',
        actor: ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f'), shared: false,
    )->toArray();

    expect($envelope['data'])->toBe(['message_id' => 'm-1', 'voted' => true]);
});

it('declares no viewer key of a module in core: the core facts name only core viewer fields', function (): void {
    foreach (app(EventFamilyRegistry::class)->all() as $family) {
        expect($family->viewerFields)->not->toContain('voted');

        if ($family->shared() && $family->owner === 'core') {
            expect($family->viewerFields)->toContain('unread_count')->toContain('viewer_state');
        }
    }
});

it('subscribes webhook endpoints only to shared families, by enum or by catalog key', function (): void {
    $api = app(WebhookEndpoints::class);

    $core = $api->register(new RegisterWebhookEndpoint('https://hooks.test/core', [WebhookEvent::MessageHidden, WebhookEvent::MessageRestored]));
    expect($core->endpoint->events)->toBe([WebhookEvent::MessageHidden, WebhookEvent::MessageRestored]);

    $catalog = new EventFamilyRegistry([...app(EventFamilyRegistry::class)->all(), privacyFamily()]);
    app()->instance(EventFamilyRegistry::class, $catalog);
    $plugin = $api->register(new RegisterWebhookEndpoint('https://hooks.test/plugin', ['acme.vote.cast', WebhookEvent::MessageCreated]));
    expect($plugin->endpoint->events)->toBe(['acme.vote.cast', WebhookEvent::MessageCreated]);

    foreach (['viewer.read', 'presence.changed', 'typing.started', 'acme.unknown'] as $key) {
        expect(fn () => $api->register(new RegisterWebhookEndpoint('https://hooks.test/other', [$key])))->toThrow(InvalidCommandException::class);
    }
});

it('does not offer a family without a shared audience to webhooks', function (): void {
    foreach (app(EventFamilyRegistry::class)->all() as $family) {
        $offered = in_array($family->wireKey, array_map(static fn (WebhookEvent $event): string => $event->value, WebhookEvent::cases()), true);

        if ($family->owner === 'core') {
            expect($offered)->toBe($family->shared(), $family->wireKey);
        } else {
            expect($offered)->toBeFalse($family->wireKey);

            if (! $family->shared()) {
                expect(fn () => app(WebhookEndpoints::class)->register(new RegisterWebhookEndpoint('https://hooks.test/other', [$family->wireKey])))
                    ->toThrow(InvalidCommandException::class);
            }
        }
    }
});
