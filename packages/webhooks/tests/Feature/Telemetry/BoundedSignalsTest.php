<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Telemetry\Internal\NullSignalRecorder;
use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
use Chatom\Telemetry\Signals;
use Chatom\Testkit\PipelineTesting;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Chatom\Webhooks\Tests\Fixtures\SignalRejectSendStage;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function signalTestActor(string $id = 'aaaaaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(
            private readonly string $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Signal '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function bindSignalRecorder(): RecordingSignalRecorder
{
    $recorder = new RecordingSignalRecorder;
    app()->instance(SignalRecorder::class, $recorder);
    app()->forgetInstance(MessageService::class);
    app()->forgetInstance(RecoveryService::class);
    app()->forgetInstance(WebhookDeliveryAttempt::class);
    app()->forgetInstance(Signals::class);
    app()->forgetInstance(OperationRunner::class);

    return $recorder;
}

it('records no metrics under the default no-op recorder', function (): void {
    $actor = signalTestActor();
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $actor->getChatomId(),
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actor->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'hello',
    ));

    expect(app(SignalRecorder::class))->toBeInstanceOf(NullSignalRecorder::class);
});

it('records send created with closed labels and a correlation trace', function (): void {
    $recorder = bindSignalRecorder();
    $actor = signalTestActor('bbbbbbbb-bbbb-7bbb-8bbb-bbbbbbbbbbbb');
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $actor->getChatomId(),
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actor->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'secret body must not leak',
        clientMessageId: 'client-key-1',
    ));

    $counts = array_values(array_filter(
        $recorder->events(),
        static fn (array $event): bool => ($event['type'] ?? '') === 'count' && ($event['signal'] ?? '') === SignalName::SendOutcome->value,
    ));
    $traces = array_values(array_filter(
        $recorder->events(),
        static fn (array $event): bool => ($event['type'] ?? '') === 'trace',
    ));

    expect($counts)->toHaveCount(1)
        ->and($counts[0]['labels'])->toBe([
            'operation' => 'message.send',
            'outcome' => 'created',
        ])
        ->and($traces)->not->toBeEmpty()
        ->and($traces[0]['name'])->toBe('SIG-CORR')
        ->and($traces[0]['fields'])->toHaveKey('correlation_id')
        ->and(json_encode($recorder->events()))->not->toContain('secret body must not leak')
        ->and(json_encode($recorder->events()))->not->toContain('client-key-1');
});

it('records rejected when a stage refuses send and keeps cardinality bounded', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.reject-send')->for('message.send')->in(Phase::Validate)->handledBy(SignalRejectSendStage::class));
    ChatomConfig::override([]);
    $recorder = bindSignalRecorder();

    $actor = signalTestActor('cccccccc-cccc-7ccc-8ccc-cccccccccccc');
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $actor->getChatomId(),
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actor->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'nope',
    )))->toThrow(MessageRejectedException::class);

    for ($i = 0; $i < 40; $i++) {
        $recorder->count(SignalName::SendOutcome, 1, [
            'operation' => 'message.send',
            'outcome' => 'created',
            'channel_id' => 'channel-'.$i,
            'actor_id' => 'actor-'.$i,
            'message_id' => 'msg-'.$i,
        ]);
    }

    $labelSets = [];

    foreach ($recorder->events() as $event) {
        if (($event['type'] ?? '') !== 'count') {
            continue;
        }

        $labelSets[json_encode($event['labels'])] = true;
    }

    expect($labelSets)->toHaveCount(2)
        ->and(array_keys($labelSets))->not->toContain('"channel_id"');
});

it('records recovery failure without a checkpoint token label', function (): void {
    $recorder = bindSignalRecorder();
    $actor = signalTestActor('dddddddd-dddd-7ddd-8ddd-dddddddddddd');
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $actor->getChatomId(),
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actor->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
        'left_at' => now(),
    ]);

    $token = 'chatom-recovery.v1.default.'.$channel->getKey().'.'.now()->getTimestamp();
    app(RecoveryService::class)->snapshot(
        new OperationSnapshot(
            operationId: 'op-recovery',
            spaceId: 'default',
            connection: (string) config('database.default'),
            actor: $actor,
            channelId: (string) $channel->getKey(),
        ),
        new RecoveryRequest(
            channelId: (string) $channel->getKey(),
            presentedCheckpoint: $token,
        ),
    );

    $fails = array_values(array_filter(
        $recorder->events(),
        static fn (array $event): bool => ($event['signal'] ?? '') === SignalName::RecoveryFail->value,
    ));

    expect($fails)->not->toBeEmpty()
        ->and($fails[0]['labels'])->toBe(['outcome' => 'unauthorized'])
        ->and(json_encode($fails))->not->toContain($token);
});

it('records a delivery attempt without payload or URL labels', function (): void {
    $recorder = bindSignalRecorder();
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/secret-path',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_ncX8JLCHxylJH/paFCJDtWTDmE2iScP7/rtDTljkjDM=',
        'is_active' => true,
    ]);
    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'message.created:signal',
        'destination_revision' => $endpoint->getKey().':1',
        'payload' => ['body' => 'do-not-leak'],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ]);

    $attempts = app(WebhookDeliveryAttempt::class);
    $token = $attempts->claim(delivery: $delivery);

    expect($token)->not->toBeNull()
        ->and($attempts->ackSuccess(delivery: $delivery->refresh(), token: (string) $token))->toBeTrue();

    $rows = array_values(array_filter(
        $recorder->events(),
        static fn (array $event): bool => ($event['signal'] ?? '') === SignalName::DeliveryOutcome->value,
    ));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['labels'])->toBe(['outcome' => 'delivered'])
        ->and(json_encode($recorder->events()))->not->toContain('do-not-leak')
        ->and(json_encode($recorder->events()))->not->toContain('secret-path')
        ->and(json_encode($recorder->events()))->not->toContain('whsec_ncX8JLCHxylJH/paFCJDtWTDmE2iScP7/rtDTljkjDM=');
});
