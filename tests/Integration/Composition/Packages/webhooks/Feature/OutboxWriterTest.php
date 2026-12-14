<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Plugins\FixturePlugins;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

it('rolls back the intent and every destination when the domain transaction aborts', function (): void {
    Bus::fake();

    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/a',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
    ]);
    $space = app(SpaceRegistry::class)->get('default');

    try {
        app(SpaceTransactions::class)->run($space->spaceId(), function () use ($space): void {
            OutboundIntent::stage(
                space: $space,
                event: OutboxEvent::MessageCreated,
                eventId: 'message.created:rollback',
                payload: ['message_id' => 'm-1', 'channel_id' => 'c-1'],
                topic: 'c-1',
            );

            throw new RuntimeException('fault during fan-out');
        });
    } catch (RuntimeException) {
    }

    expect(OutboxMessage::query()->where('event_id', 'message.created:rollback')->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->count())->toBe(0)
        ->and((string) $endpoint->getKey())->not->toBe('');

    Bus::assertNothingDispatched();
});

it('does not insert a second intent when the same event id is staged again', function (): void {
    Bus::fake();

    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/a',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_UzNqZ2xkwTllU7K3yS84EmdognyTtk2RQgacEO2npyE=',
        'is_active' => true,
    ]);
    $space = app(SpaceRegistry::class)->get('default');

    OutboundIntent::stage(
        space: $space,
        event: OutboxEvent::MessageCreated,
        eventId: 'message.created:once',
        payload: ['channel_id' => 'c-1'],
    );
    OutboundIntent::stage(
        space: $space,
        event: OutboxEvent::MessageCreated,
        eventId: 'message.created:once',
        payload: ['channel_id' => 'c-1'],
    );

    expect(OutboxMessage::query()->where('event_id', 'message.created:once')->count())->toBe(1)
        ->and(WebhookDelivery::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->where('event_id', 'message.created:once')->value('status'))->toBe('fanned');
});

it('settles an intent with no eligible endpoint instead of leaving it pending', function (): void {
    $space = app(SpaceRegistry::class)->get('default');

    OutboundIntent::stage(
        space: $space,
        event: OutboxEvent::MessageCreated,
        eventId: 'message.created:empty',
        payload: ['channel_id' => 'c-1'],
    );

    expect(OutboxMessage::query()->where('event_id', 'message.created:empty')->value('status'))->toBe('settled')
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

it('writes the intent on the space connection', function (): void {
    $space = app(SpaceRegistry::class)->get('default');

    OutboundIntent::stage(
        space: $space,
        event: OutboxEvent::ChannelCreated,
        eventId: 'channel.created:conn',
        payload: ['channel_id' => 'c-1'],
        topic: 'c-1',
    );

    $row = app(SpaceTransactions::class)->connection($space->spaceId())->table($space->table('outbox'))
        ->where('event_id', 'channel.created:conn')
        ->first();

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('settled');
});

it('stages a settled intent when the webhooks plugin is disabled', function (): void {
    ChatomConfig::override(['chatom.plugins.disabled' => ['chatom.webhooks']]);
    $space = app(SpaceRegistry::class)->get('default');
    $result = app(OutboxWriter::class)->stage($space, 'message.created', 'core:settled', []);
    expect($result->status)->toBe('settled')->and($result->consumers)->toBe([])
        ->and(OutboxMessage::query()->where('event_id', 'core:settled')->value('status'))->toBe('settled');
});

it('calls a durable consumer once and reports replay without calling it again', function (): void {
    ChatomConfig::override(['chatom.plugins.disabled' => ['chatom.webhooks']]);
    $consumer = new class implements OutboxConsumer
    {
        public int $calls = 0;

        public function key(): string
        {
            return 'test';
        }

        public function consume(Space $space, OutboxRecord $record): bool
        {
            $this->calls++;

            return true;
        }
    };
    app()->instance($consumer::class, $consumer);
    $class = $consumer::class;
    $namespace = FixturePlugins::namespaceOf($class);
    app()->instance($class, $consumer);
    FixturePlugins::add(app(), $namespace, [['outboxConsumerDefinition', [new OutboxConsumerDefinition('test', $class)]]]);
    $space = app(SpaceRegistry::class)->get('default');
    $writer = app(OutboxWriter::class);
    $first = $writer->stage($space, 'message.created', 'core:once', []);
    $second = $writer->stage($space, 'message.created', 'core:once', []);
    expect($first->status)->toBe('fanned')->and($first->consumers)->toBe(['test'])
        ->and($second->replayed)->toBeTrue()->and($consumer->calls)->toBe(1);
});
