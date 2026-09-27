<?php

declare(strict_types=1);

use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\OutboxEvent;
use Chatom\Outbox\OutboxWriter;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\PanelTransaction;

it('stages a settled event with only the core provider installed', function (): void {
    expect(app(OutboundEventSink::class))->toBeInstanceOf(OutboxWriter::class);
    app(OutboundEventSink::class)->dispatch(OutboxEvent::MessageCreated, ['event_id' => 'core:only']);
    $panel = app(PanelRegistry::class)->get('default');
    $row = PanelTransaction::connection($panel)->table($panel->table('outbox'))->where('event_id', 'core:only')->first();
    expect($row->status)->toBe('settled')->and($row->event)->toBe('message.created');
});
