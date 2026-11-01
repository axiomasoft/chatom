<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated;
use Chatom\Broadcasting\Internal\Services\BroadcastDelivery;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\UpdateChannel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\OutboxWriter;
use Chatom\Pins\Contracts\Pins;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Data\UnpinMessage;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\RemoveReaction;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\UnreadCount;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\StartTyping;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Testkit\DriverTesting;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

pest()->group('committed-baseline');

beforeEach(function (): void {
    $this->sent = [];
    $this->transportFailures = 0;
    $test = $this;
    DriverTesting::register(app(), 'broadcast', 'durable-spy', static fn (): BroadcastDriver => new class($test) implements BroadcastDriver
    {
        public function __construct(private object $test) {}

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            expect(app(SpaceTransactions::class)->connection($space)->transactionLevel())->toBe(0);
            $this->test->sent[] = ['channel' => $channelId, 'event' => $event, 'payload' => $payload];

            if ($this->test->transportFailures > 0) {
                $this->test->transportFailures--;

                throw new RuntimeException('transport failure with private details');
            }
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void
        {
            $this->test->sent[] = ['actor' => (string) $actor, 'event' => $event, 'payload' => $payload];
        }

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
    });
    ChatomConfig::set('chatom.drivers.broadcast', 'durable-spy');
    // Kill the accelerator, leaving the real producer/consumer/periodic relay intact.
    app()->bind(PublishMessageCreated::class, static function (): Stage {
        throw new RuntimeException('lost wakeup');
    });
    $this->channel = PortRows::channel();
    PortRows::seat($this->channel, 'writer', 'owner');
});

function durableBroadcastRows(): Builder
{
    return app(DeliveryLeases::class)->rows(SpaceId::from('default'))->where('consumer_key', 'core.broadcast');
}

function durableBroadcastSend(string $key = 'stable', bool $silent = false): SendMessageResult
{
    return app(Messages::class)->send(new SendMessage(
        channel: ChannelId::from((string) test()->channel->getKey()),
        sender: ActorRef::of('user', 'writer'), content: MessageDocument::fromPlainText('immutable body'),
        clientMessageId: $key, silent: $silent,
    ));
}

it('records the exact wire snapshot before commit and recovers a lost wake with stable event identity', function (): void {
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));
    $connection->beginTransaction();
    $result = durableBroadcastSend();
    expect(durableBroadcastRows()->value('status'))->toBe('pending')->and($this->sent)->toBe([]);
    expect($connection->table('chatom_outbox')->value('status'))->toBe('fanned');
    $row = durableBroadcastRows()->first();
    $snapshot = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
    $staged = ['delivery_status' => durableBroadcastRows()->value('status'), 'sent' => $this->sent, 'event_status' => $connection->table('chatom_outbox')->value('status'),
        'envelope_id_is_message_created_of_result' => $snapshot['envelope']['id'] === 'message.created:'.$result->message->id->value,
        'envelope_data' => CanonicalJson::of([...$snapshot['envelope']['data'], 'id' => $snapshot['envelope']['data']['id'] === $result->message->id->value ? '<message-id>' : $snapshot['envelope']['data']['id'],
            'channel_id' => $snapshot['envelope']['data']['channel_id'] === (string) $this->channel->getKey() ? '<channel-id>' : $snapshot['envelope']['data']['channel_id']])];
    expect($snapshot['envelope']['id'])->toBe('message.created:'.$result->message->id->value)
        ->and($snapshot['envelope']['data'])->toEqual([
            'id' => $result->message->id->value, 'channel_id' => (string) $this->channel->getKey(),
            'sender' => ['type' => 'user', 'id' => 'writer'], 'type' => 'regular', 'body' => 'immutable body',
            'content' => MessageDocument::fromPlainText('immutable body')->toArray(), 'client_message_id' => 'stable',
        ]);
    $connection->commit();
    $sentAfterCommit = $this->sent;
    expect($this->sent)->toBe([]);
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 10);
    $delivered = ['sent_count' => count($this->sent), 'payload_equals_snapshot' => ($this->sent[0]['payload'] ?? null) === $snapshot['envelope'], 'status' => durableBroadcastRows()->value('status')];
    expect($this->sent)->toHaveCount(1)->and($this->sent[0]['payload'])->toBe($snapshot['envelope'])
        ->and(durableBroadcastRows()->value('status'))->toBe('succeeded');
    durableBroadcastSend();
    expect(durableBroadcastRows()->count())->toBe(1);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableBroadcastTest.php::records the exact wire snapshot before commit and recovers a lost wake with stable event identity', 'outbox-broadcast/v1', ['staged' => $staged,
        'sent_after_commit_before_relay' => $sentAfterCommit, 'delivered' => $delivered, 'rows_after_resend' => durableBroadcastRows()->count(),
        'outcome' => $delivered['status'] === 'succeeded' ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('does not construct a transport factory in the producer transaction', function (): void {
    $resolved = new stdClass;
    $resolved->levels = [];
    DriverTesting::register(app(), 'broadcast', 'deferred-spy', static function () use ($resolved): BroadcastDriver {
        $resolved->levels[] = app(SpaceTransactions::class)->connection(SpaceId::from('default'))->transactionLevel();

        return new class implements BroadcastDriver
        {
            public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void {}

            public function toUser(ActorRef $actor, string $event, array $payload): void {}

            public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
        };
    });
    ChatomConfig::set('chatom.drivers.broadcast', 'deferred-spy');
    durableBroadcastSend();
    expect($resolved->levels)->toBe([])->and(durableBroadcastRows()->count())->toBe(1);
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 10);
    expect($resolved->levels)->toBe([0])->and(durableBroadcastRows()->value('status'))->toBe('succeeded');
});

it('creates no delivery SQL for null transport and no durable obligation for transient presence or typing', function (): void {
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $connection->enableQueryLog();
    durableBroadcastSend();
    $sql = array_column($connection->getQueryLog(), 'query');
    $connection->disableQueryLog();
    expect(array_filter($sql, static fn (string $query): bool => str_contains($query, 'outbox_deliveries')))->toBe([]);
    ChatomConfig::set('chatom.drivers.broadcast', 'durable-spy');
    $realtime = app(Realtime::class);
    $realtime->heartbeat(new Heartbeat(ActorRef::of('user', 'writer')));
    $realtime->startTyping(new StartTyping(
        ChannelId::from((string) $this->channel->getKey()), ActorRef::of('user', 'writer')));
    expect(durableBroadcastRows()->count())->toBe(0);
});

it('stages every persistent core mutation family with one delivery per fact before the outer commit', function (): void {
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));
    $connection->beginTransaction();
    $actor = ActorRef::of('user', 'writer');
    $channel = ChannelId::from((string) $this->channel->getKey());
    $message = durableBroadcastSend()->message;
    $member = app(Members::class)->add(new AddMember($channel, ActorRef::of('user', 'reader'), actor: $actor));
    app(Members::class)->changeRole(new ChangeMemberRole($channel, $member->actor,
        MemberRole::Moderator, $member->revision, actor: $actor));
    app(Members::class)->remove(new RemoveMember($channel, $member->actor, $actor));
    app(Reactions::class)->add(new AddReaction($message->id, $actor, '👍'));
    app(Reactions::class)->remove(new RemoveReaction($message->id, $actor, '👍'));
    app(Pins::class)->pin(new PinMessage($message->id, $actor));
    app(Pins::class)->unpin(new UnpinMessage($message->id, $actor));
    app(Messages::class)->edit(new EditMessage($message->id, $actor,
        MessageDocument::fromPlainText('edited'), $message->revision));
    app(Messages::class)->delete(new DeleteMessage($message->id, $actor,
        DeleteScope::Everyone, $message->revision + 1));
    $created = app(Channels::class)->create(new CreateChannel('messaging', $actor));
    $updated = app(Channels::class)->update(new UpdateChannel($created->id, $actor, $created->revision, name: 'renamed'));
    app(Channels::class)->archive(new ArchiveChannel($created->id, $actor, $updated->revision));
    $types = durableBroadcastRows()->get()->map(static fn ($row): string => json_decode($row->payload, true)['envelope']['type'])->all();
    $staged = ['types' => array_count_values($types), 'pending' => durableBroadcastRows()->where('status', 'pending')->count(), 'total' => count($types), 'sent' => $this->sent];
    ksort($staged['types']);
    expect($types)->toContain('chatom.message.created', 'chatom.message.updated', 'chatom.message.deleted',
        'chatom.channel.created', 'chatom.channel.updated', 'chatom.channel.archived',
        'chatom.member.added', 'chatom.member.removed', 'chatom.member.role_changed',
        'chatom.reaction.added', 'chatom.reaction.removed', 'chatom.message.pinned', 'chatom.message.unpinned')
        ->and($this->sent)->toBe([])
        ->and(durableBroadcastRows()->where('status', 'pending')->count())->toBe(count($types));
    $connection->rollBack();
    expect(durableBroadcastRows()->count())->toBe(0);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableBroadcastTest.php::stages every persistent core mutation family with one delivery per fact before the outer commit', 'outbox-broadcast/v1', ['staged' => $staged, 'rows_after_rollback' => durableBroadcastRows()->count(),
        'outcome' => $staged['pending'] === $staged['total'] && $staged['sent'] === [] ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('cancels an actor-private read after its recipient leaves and records no duplicate no-op watermark', function (): void {
    $message = PortRows::message($this->channel);
    $command = new MarkRead(
        ChannelId::from((string) $this->channel->getKey()), ActorRef::of('user', 'writer'),
        MessageId::from((string) $message->getKey()));
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));
    $connection->beginTransaction();
    app(ReadState::class)->markRead($command);
    app(ReadState::class)->markRead($command);
    expect(durableBroadcastRows()->count())->toBe(1);
    $snapshot = json_decode(durableBroadcastRows()->value('payload'), true);
    expect($snapshot['audience_policy'])->toBe('actor-v1')->and($snapshot['envelope']['type'])->toBe('chatom.viewer.read')
        ->and($snapshot['recipient'])->toEqual(['type' => 'user', 'id' => 'writer']);
    $connection->table(app(SpaceDefinitions::class)->default()->table('members'))->where('channel_id', $this->channel->getKey())->where('actor_id', 'writer')->update(['left_at' => now()]);
    $connection->commit();
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 10);
    expect($this->sent)->toBe([])->and(durableBroadcastRows()->value('status'))->toBe('cancelled');
});

it('rolls back message event and broadcast intent together and creates no silent obligation', function (): void {
    $proofObservations = [];
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));
    expect(ConformanceProofControl::observeException(fn () => $connection->transaction(function (): void {
        durableBroadcastSend();
        expect(durableBroadcastRows()->count())->toBe(1);

        throw new RuntimeException('rollback');
    }), $proofObservations, 'attempt-1'))->toThrow(RuntimeException::class, 'rollback');
    expect(durableBroadcastRows()->count())->toBe(0)->and($connection->table('chatom_messages')->count())->toBe(0)
        ->and($connection->table('chatom_outbox')->count())->toBe(0)->and($this->sent)->toBe([]);
    durableBroadcastSend('silent', true);
    expect(durableBroadcastRows()->count())->toBe(0);
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/DurableBroadcastTest.php::rolls back message event and broadcast intent together and creates no silent obligation', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('cancels an obsolete full snapshot after visibility narrows without changing canonical bytes', function (string $narrowing): void {
    $message = durableBroadcastSend()->message;
    $canonical = durableBroadcastRows()->value('payload');
    match ($narrowing) {
        'hidden' => app('db')->table('chatom_messages')->where('id', $message->id->value)->update(['status' => 'hidden']),
        'deleted' => app('db')->table('chatom_messages')->where('id', $message->id->value)->update(['deleted_at' => now()]),
        'private' => $this->channel->update(['settings' => ['private' => true]]),
    };
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 10);
    expect($this->sent)->toBe([])->and(durableBroadcastRows()->value('status'))->toBe('cancelled')
        ->and(durableBroadcastRows()->value('payload'))->toBe($canonical)
        ->and(durableBroadcastRows()->value('last_error_code'))->toBe('BROADCAST_VISIBILITY_NARROWED');
})->with(['hidden', 'deleted', 'private']);

it('retries a lost send acknowledgement with identical client dedup bytes', function (): void {
    durableBroadcastSend();
    $space = SpaceId::from('default');
    $claim = app(DeliveryLeases::class)->claim($space)[0];
    app()->make(BroadcastDelivery::class, ['claim' => $claim])->deliver($claim->record);
    $connection = app(SpaceTransactions::class)->connection($space);
    durableBroadcastRows()->update(['leased_until' => DeliveryClock::offset($connection, -1)]);
    app(DeliveryRelay::class)->processSpace($space, 10);
    expect($this->sent)->toHaveCount(2)->and($this->sent[1])->toBe($this->sent[0])
        ->and(durableBroadcastRows()->value('delivery_id'))->toBe($claim->record->deliveryId->value)
        ->and(durableBroadcastRows()->value('attempts'))->toBe(2);
});

it('retries a transport failure without losing the committed mutation or exposing exception details', function (): void {
    $this->transportFailures = 1;
    $message = durableBroadcastSend()->message;
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 1);
    expect(durableBroadcastRows()->value('status'))->toBe('pending')
        ->and(durableBroadcastRows()->value('last_error_code'))->toBe('DELIVERY_HANDLER_EXCEPTION')
        ->and(durableBroadcastRows()->value('last_error_summary'))->toBeNull()
        ->and(app('db')->table('chatom_messages')->where('id', $message->id->value)->exists())->toBeTrue();
    // Realtime failure must not prevent canonical history or read-state progress.
    $page = app(Messages::class)->history(new MessageHistory($message->channel));
    expect($page->items[0]->id)->toEqual($message->id);
    app(ReadState::class)->markRead(new MarkRead($message->channel, ActorRef::of('user', 'writer'), $message->id));
    expect(app(ReadState::class)->unreadCount(new UnreadCount($message->channel, ActorRef::of('user', 'writer'))))->toBe(0);
    durableBroadcastRows()->update(['available_at' => DeliveryClock::now(app(SpaceTransactions::class)->connection(SpaceId::from('default')))]);
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 1);
    expect(durableBroadcastRows()->value('status'))->toBe('succeeded')
        ->and(array_filter($this->sent, fn ($sent) => $sent === $this->sent[0]))->toHaveCount(2)
        ->and(app(ReadState::class)->unreadCount(new UnreadCount($message->channel, ActorRef::of('user', 'writer'))))->toBe(0);
});

it('rechecks feature availability before sending a captured reaction', function (): void {
    $message = PortRows::message($this->channel);
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));
    $connection->beginTransaction();
    app(Reactions::class)->add(new AddReaction(
        MessageId::from((string) $message->getKey()), ActorRef::of('user', 'writer'), '👍'));
    expect(durableBroadcastRows()->count())->toBe(1);
    app()->instance(Capabilities::class, new class implements Capabilities
    {
        public function enabled(SpaceId $space, Capability|string $capability): bool
        {
            return false;
        }

        public function requireEnabled(SpaceId $space, Capability|string $capability): void
        {
            throw new LogicException('disabled');
        }
    });
    $connection->commit();
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 10);
    expect($this->sent)->toBe([])->and(durableBroadcastRows()->value('status'))->toBe('cancelled');
});

it('stages a single destination without synchronous roster fanout at any channel size', function (int $size): void {
    $space = app(SpaceDefinitions::class)->default();
    $connection = app(SpaceTransactions::class)->connection($space->spaceId());
    for ($start = 1; $start < $size; $start += 500) {
        $rows = [];
        for ($index = $start; $index < min($size, $start + 500); $index++) {
            $rows[] = ['id' => (string) Str::uuid7(), 'channel_id' => $this->channel->getKey(),
                'actor_type' => 'user', 'actor_id' => 'recipient-'.$index, 'channel_role' => 'member',
                'joined_at' => now(), 'notifications' => true];
        }
        $connection->table($space->table('members'))->insert($rows);
    }
    $connection->enableQueryLog();
    durableBroadcastSend();
    $sql = array_column($connection->getQueryLog(), 'query');
    $connection->disableQueryLog();
    $deliverySql = array_values(array_filter($sql, static fn (string $query): bool => str_contains($query, 'outbox_deliveries')));
    expect($deliverySql)->toHaveCount(1)->and(strtolower($deliverySql[0]))->toContain('insert')
        ->and(durableBroadcastRows()->count())->toBe(1)->and($this->sent)->toBe([]);
    foreach ($sql as $query) {
        if (str_contains($query, $space->table('members')) && str_starts_with(strtolower($query), 'select')) {
            expect($query)->toContain('actor_id');
        }
    }
})->with([1, 100, 10000]);

it('never upgrades historical settled fanned or open hints into a new broadcast obligation', function (): void {
    $space = app(SpaceDefinitions::class)->default();
    foreach (['settled', 'fanned', 'open'] as $status) {
        app(OutboxWriter::class)->stage($space, 'message.hidden', 'legacy-'.$status,
            ['id' => 'old-private-body', 'status' => 'hidden'], (string) $this->channel->getKey());
        app('db')->table('chatom_outbox')->where('event_id', 'legacy-'.$status)->update(['status' => $status]);
    }
    $this->artisan('chatom:relay', ['--central' => true])->assertSuccessful();
    $outbox = app('db')->table('chatom_outbox')->orderBy('event_id')->pluck('status', 'event_id')->all();
    expect(durableBroadcastRows()->count())->toBe(0)->and($this->sent)->toBe([]);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableBroadcastTest.php::never upgrades historical settled fanned or open hints into a new broadcast obligation', 'outbox-broadcast/v1', ['broadcast_deliveries' => durableBroadcastRows()->count(),
        'sent' => $this->sent, 'outbox_after_relay' => $outbox,
        'outcome' => durableBroadcastRows()->count() === 0 ? 'rejected' : 'accepted', 'diagnostic' => json_encode($outbox, JSON_THROW_ON_ERROR)], $this->dataName() === '' ? null : $this->dataName());
});

it('retains the captured destination instead of redirecting a debt after configuration changes', function (): void {
    durableBroadcastSend();
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    app(DeliveryRelay::class)->processSpace(SpaceId::from('default'), 10);
    expect($this->sent)->toBe([])->and(durableBroadcastRows()->value('status'))->toBe('dead')
        ->and(durableBroadcastRows()->value('last_error_code'))->toBe('BROADCAST_DESTINATION_CHANGED');
});
