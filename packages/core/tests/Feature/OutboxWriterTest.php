<?php

declare(strict_types=1);

use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;

it('stages a settled event with only the core provider installed', function (): void {
    expect(app(OutboundEventSink::class))->toBeInstanceOf(OutboxWriter::class);
    app(OutboundEventSink::class)->dispatch(OutboxEvent::MessageCreated, ['event_id' => 'core:only']);
    $panel = app(PanelRegistry::class)->get('default');
    $row = PanelTransaction::connection($panel)->table($panel->table('outbox'))->where('event_id', 'core:only')->first();
    expect($row->status)->toBe('settled')->and($row->event)->toBe('message.created');
});
