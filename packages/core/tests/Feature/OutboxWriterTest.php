<?php

declare(strict_types=1);

use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Internal\SpaceTransaction;

it('stages a settled event with only the core provider installed', function (): void {
    expect(app(OutboundEventSink::class))->toBeInstanceOf(OutboxWriter::class);
    app(OutboundEventSink::class)->dispatch(OutboxEvent::MessageCreated, ['event_id' => 'core:only']);
    $space = app(SpaceRegistry::class)->get('default');
    $row = SpaceTransaction::connection($space)->table($space->table('outbox'))->where('event_id', 'core:only')->first();
    expect($row->status)->toBe('settled')->and($row->event)->toBe('message.created');
});
