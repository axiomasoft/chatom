<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamilyRegistry;

it('keeps viewer fields off shared and webhook families', function (): void {
    $shared = EventEnvelope::sharedData([
        'channel_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'reader_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'last_read_message_id' => '25f2b827-1f7f-fa7e-5a33-96421f54155f',
        'unread_count' => 4,
        'viewer_state' => ['voted' => true],
    ]);

    expect($shared)->not->toHaveKey('unread_count')
        ->and($shared)->not->toHaveKey('viewer_state');

    foreach (app(EventFamilyRegistry::class)->all() as $family) {
        if ($family->audience === EventAudience::Shared) {
            expect($family->webhook)->toBeTrue()
                ->and($family->kind)->toBe(EventKind::DomainFact);
        }

        if ($family->audience === EventAudience::Viewer) {
            expect($family->webhook)->toBeFalse();
        }
    }

    $read = EventEnvelope::wrap(
        wireKey: 'message.read',
        id: 'message.read:c:u:m',
        data: $shared + ['unread_count' => 4],
        space: 'default',
        actor: ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f'),
        time: '2026-09-24T10:00:00+00:00',
    );

    expect($read['data'])->not->toHaveKey('unread_count')
        ->and($read['id'])->not->toBe('chatom-recovery.v1.default.c.1');
});
