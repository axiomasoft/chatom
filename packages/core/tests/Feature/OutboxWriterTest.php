<?php

declare(strict_types=1);

use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Support\Str;

it('stages a settled event with only the core provider installed', function (): void {
    expect(app(OutboundEventSink::class))->toBeInstanceOf(OutboxWriter::class);
    app(OutboundEventSink::class)->dispatch(OutboxEvent::MessageCreated, ['event_id' => 'core:only']);
    $space = app(SpaceRegistry::class)->get('default');
    $row = app(SpaceTransactions::class)->connection($space->spaceId())->table($space->table('outbox'))->where('event_id', 'core:only')->first();
    expect($row->status)->toBe('settled')->and($row->event)->toBe('message.created');
});

it('counts only due unsettled events in the originating space backlog', function (): void {
    $space = app(SpaceRegistry::class)->get('default');
    $connection = app(SpaceTransactions::class)->connection($space->spaceId());
    $writer = app(OutboxWriter::class);
    expect($writer->pendingAgeSeconds($space->spaceId()))->toBe(0.0);

    foreach (['due' => ['pending', -60, 'default'], 'future' => ['open', 60, 'default'],
        'settled' => ['settled', -120, 'default'], 'other-space' => ['pending', -180, 'other']] as $event => [$status, $offset, $origin]) {
        $connection->table($space->table('outbox'))->insert([
            'id' => (string) Str::uuid7(), 'event_id' => $event, 'space' => $origin,
            'event' => 'message.created', 'payload' => '{}', 'status' => $status,
            'available_at' => DeliveryClock::offset($connection, $offset),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    expect($writer->pendingAgeSeconds($space->spaceId()))->toBeGreaterThanOrEqual(60.0)->toBeLessThan(65.0);
});
