<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamilyRegistry;

it('keeps viewer fields off shared families and never silently strips them from a shared envelope', function (): void {
    $family = app(EventFamilyRegistry::class)->requireWire('message.read');
    $full = [
        'channel_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'reader_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'last_read_message_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'unread_count' => 4,
        'viewer_state' => ['voted' => true],
    ];
    $shared = EventEnvelope::sharedData($family, $full);

    expect($shared)->not->toHaveKey('unread_count')
        ->and($shared)->not->toHaveKey('viewer_state')
        ->and($shared)->toHaveKey('channel_id');

    foreach (app(EventFamilyRegistry::class)->all() as $registered) {
        if ($registered->audience === EventAudience::Shared) {
            expect($registered->kind)->toBe(EventKind::DomainFact)
                ->and($registered->shared())->toBeTrue();
        }

        if ($registered->audience === EventAudience::Viewer) {
            expect($registered->shared())->toBeFalse();
        }
    }

    $actor = ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f');
    $envelopes = app(EventEnvelopeFactory::class);
    $read = $envelopes->wrap(wireKey: 'message.read', id: 'message.read:c:u:m', data: $shared, space: 'default', actor: $actor, time: '2026-09-24T10:00:00+00:00')->toArray();

    expect($read['data'])->not->toHaveKey('unread_count')
        ->and($read['id'])->not->toBe('chatom-recovery.v1.default.c.1')
        ->and(fn () => $envelopes->wrap(wireKey: 'message.read', id: 'message.read:c:u:m', data: $full, space: 'default', actor: $actor))
        ->toThrow(LogicException::class, 'viewer field [unread_count]');
});
