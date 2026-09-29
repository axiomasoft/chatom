<?php

declare(strict_types=1);

use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;

it('stages a settled event with only the core provider installed', function (): void {
    expect(app(OutboundEventSink::class))->toBeInstanceOf(OutboxWriter::class);
    app(OutboundEventSink::class)->dispatch(OutboxEvent::MessageCreated, ['event_id' => 'core:only']);
    $space = app(SpaceRegistry::class)->get('default');
    $row = app(SpaceTransactions::class)->connection($space->spaceId())->table($space->table('outbox'))->where('event_id', 'core:only')->first();
    expect($row->status)->toBe('settled')->and($row->event)->toBe('message.created');
});
