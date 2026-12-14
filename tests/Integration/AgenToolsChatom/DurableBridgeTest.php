<?php

declare(strict_types=1);

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Bridge\UnavailableBridge;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\ResponseBinding;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Stages\TranscriptRejection;
use AgenTools\Chatom\TranscriptNodes;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\TranscriptServiceProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Exceptions\DeliveryIntentConflict;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Plugins;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\UnreadCount;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\AgenToolsChatom\BridgeOwnerContractDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\HumanProvider;
use Chatom\Tests\Fixtures\AgenToolsChatom\OwnerContractsDouble;
use Chatom\Tests\Golden\Support\GoldenWorld;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Fixtures/AgenToolsChatom/BridgeContractDoubles.php';
pest()->group('committed-baseline');

beforeEach(function (): void {
    // Testbench already booted core: declare the candidate, then rebuild with ChatomConfig below.
    app()->instance('chatom.plugins', [...Plugins::registered(app()), TranscriptPlugin::class]);
    app()->register(TranscriptServiceProvider::class);
    $this->bridge = new BridgeOwnerContractDouble;
    $this->bridge->targets = [OwnerContractsDouble::ASSISTANT];
    $this->owners = new OwnerContractsDouble;
    foreach ([IncomingSelection::class, IncomingInbox::class, OwnerDeliveryGate::class] as $contract) {
        app()->instance($contract, $this->bridge);
    }
    foreach ([AssistantDirectory::class, OwnerVisibility::class, ResponseAuthority::class] as $contract) {
        app()->instance($contract, $this->owners);
    }
    $this->tenantContext = new class implements TenantContext
    {
        public ?string $tenant = null;

        public function current(): ?TenantKey
        {
            return $this->tenant === null ? null : TenantKey::from($this->tenant);
        }
    };
    ChatomConfig::override(['chatom.actors.providers' => [HumanProvider::class, AssistantProvider::class], 'chatom.drivers.broadcast' => 'null']);
    app()->instance(TenantContext::class, $this->tenantContext);
    \Chatom\Tests\Fixtures\AgenToolsChatom\migrateLifecycleForTests();
    $this->human = ActorRef::of('user', '00000000-0000-4000-8000-000000000001');
    $this->assistant = ActorRef::of('agentools', OwnerContractsDouble::ASSISTANT);
    $this->channel = Channel::query()->create(['type' => 'team', 'created_by_type' => 'user', 'created_by_id' => $this->human->id]);
    foreach ([$this->human, $this->assistant] as $actor) {
        ChannelMember::query()->create(['channel_id' => $this->channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id,
            'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    }
    app(AgentRouteGuard::class)->assign(OwnerContractsDouble::ASSISTANT, $this->channel->getKey(), AgentRouteGuard::ROUTE_OUTBOX, SpaceId::from('default'));
});

function i3Space(): SpaceId
{
    return SpaceId::from('default');
}
function i3Channel(): ChannelId
{
    return ChannelId::from(test()->channel->getKey());
}
function i3Rows(): Builder
{
    return app(DeliveryLeases::class)->rows(i3Space())->where('consumer_key', IncomingConsumer::KEY);
}
function i3Send(string $body = 'INPUT-PRIVATE-SENTINEL'): MessageView
{
    return app(Messages::class)->send(SendMessage::text(i3Channel(), test()->human, $body))->message;
}
function i3Input(): IncomingInput
{
    return IncomingInput::fromArray(json_decode(i3Rows()->value('payload'), true, flags: JSON_THROW_ON_ERROR));
}
function i3Due(): void
{
    i3Rows()->where('status', 'pending')->update(['available_at' => '2000-01-01 00:00:00']);
}
function i3Relay(): void
{
    test()->artisan('chatom:relay', ['--central' => true, '--limit' => 100])->assertSuccessful();
}
function i3Intent(?IncomingInput $input = null, string $body = 'Persisted visible response', int $version = 1, ?string $previous = null, string $state = 'final'): DeliveryIntent
{
    $input ??= i3Input();
    $response = ResponseIdentity::fromArray(['assistant_ref' => OwnerContractsDouble::ASSISTANT, 'session_ref' => 'session-private',
        'turn_ref' => 'turn-1', 'response_version' => $version, 'state' => $state,
        'supersedes' => $previous === null ? null : ['owner' => 'chatom', 'id' => $previous, 'channel_id' => i3Channel()->value]]);
    $content = new MessageDocument(1, [...MessageDocument::fromPlainText($body)->content, TranscriptNodes::response($response, 'response')]);
    $intent = new DeliveryIntent(null, i3Space(), i3Channel(), 'response-'.$version, $response, $content, $input, 'policy-v1');
    test()->owners->attest(i3Space(), i3Channel(), test()->assistant, $response, $content);

    return $intent;
}
function i3StageEvent(string $family, string $event, string $message, int $revision): void
{
    app(OutboxWriter::class)->stage(app(SpaceDefinitions::class)->get(i3Space()), $family, $event,
        ['id' => $message, 'channel_id' => i3Channel()->value, '__resource_revision' => $revision], i3Channel()->value);
}

it('fails closed and admits zero incoming deliveries when no route is assigned', function (): void {
    app(AgentRouteGuard::class)->remove(OwnerContractsDouble::ASSISTANT, i3Channel()->value, i3Space());
    i3Send();
    expect(i3Rows()->count())->toBe(0)->and($this->bridge->acceptCalls)->toBe(0);
});

it('registers one ref-only incoming route and calls the owner only after source commit', function (): void {
    $message = i3Send();
    expect(i3Rows()->count())->toBe(1)->and($this->bridge->acceptCalls)->toBe(0);
    $input = i3Input();
    expect(json_encode($input->toArray()))->not->toContain('INPUT-PRIVATE-SENTINEL', 'content', 'body')
        ->and($input->origin->value)->toBe('default')->and($input->revision)->toBe(1)
        ->and($input->source->id)->toBe($message->id->value);
    $this->bridge->atAccept = function (): void {
        expect(app(SpaceTransactions::class)->connection(i3Space())->transactionLevel())->toBe(0);
    };
    i3Relay();
    expect(i3Rows()->value('status'))->toBe('succeeded')->and($this->bridge->inputs)->toHaveCount(1);
});

it('rolls back messages outbox receipts and adapter staging together without an owner call', function (): void {
    expect(fn () => app(SpaceTransactions::class)->run(i3Space(), function (): void {
        i3Send();
        expect(i3Rows()->count())->toBe(1);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');
    expect(i3Rows()->count())->toBe(0)->and(Message::query()->count())->toBe(0)->and($this->bridge->acceptCalls)->toBe(0);
});

it('recovers commit-before-wake using the stock scanner and replays lost inbox acknowledgement', function (): void {
    i3Send();
    $bytes = (array) i3Rows()->first(['payload', 'content_hash', 'destination_key']);
    $this->bridge->loseInboxAck = true;
    i3Relay();
    expect(i3Rows()->value('status'))->toBe('pending')->and($this->bridge->inputs)->toHaveCount(1);
    i3Due();
    i3Relay();
    expect(i3Rows()->value('status'))->toBe('succeeded')->and($this->bridge->inputs)->toHaveCount(1)
        ->and($this->bridge->initialTurns)->toHaveCount(1)->and($this->bridge->acceptCalls)->toBe(2)
        ->and((array) i3Rows()->first(['payload', 'content_hash', 'destination_key']))->toBe($bytes);
});

it('does not acknowledge missing or invalid durable owner acceptance', function (string $failure): void {
    i3Send();
    $this->bridge->unavailable = $failure === 'unavailable';
    $this->bridge->invalidAck = $failure === 'invalid-ack';
    i3Relay();
    expect(i3Rows()->value('status'))->toBe('pending')->and(i3Rows()->value('last_error_code'))->toBe('DELIVERY_HANDLER_EXCEPTION');
    $this->bridge->unavailable = $this->bridge->invalidAck = false;
    i3Due();
    i3Relay();
    expect(i3Rows()->value('status'))->toBe('succeeded');
})->with(['unavailable', 'invalid-ack']);

it('preserves source keys on replay and detects changed payload separately in Chatom and owner contracts', function (): void {
    i3Send();
    $input = i3Input();
    app(SpaceTransactions::class)->run(i3Space(), function () use ($input): void {
        $writer = app(DeliveryWriter::class);
        $id = $writer->stage(i3Space(), DeliverySource::event($input->eventId), IncomingConsumer::KEY, $input->key(), $input->toArray());
        expect($id->value)->toBe(i3Rows()->value('delivery_id'));
        expect(fn () => $writer->stage(i3Space(), DeliverySource::event($input->eventId), IncomingConsumer::KEY, $input->key(),
            [...$input->toArray(), 'revision' => 2]))->toThrow(DeliveryIntentConflict::class);
    });
    $first = $this->bridge->accept($input);
    $second = $this->bridge->accept($input);
    $changed = IncomingInput::fromArray([...$input->toArray(), 'revision' => 2]);
    expect($changed->key())->toBe($input->key())->and($changed->hash())->not->toBe($input->hash())
        ->and($first->turnRef)->toBe($second->turnRef)
        ->and(fn () => $this->bridge->accept($changed))->toThrow(BridgeFailure::class, 'INPUT_PAYLOAD_CONFLICT');
});

it('captures two assistants once and never expands selection on retries', function (): void {
    $other = '00000000-0000-4000-8000-000000000003';
    $this->bridge->targets[] = $other;
    $this->owners->assistantIds[] = $other;
    ChannelMember::query()->create(['channel_id' => i3Channel()->value, 'actor_type' => 'agentools', 'actor_id' => $other,
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    app(AgentRouteGuard::class)->assign($other, i3Channel()->value, AgentRouteGuard::ROUTE_OUTBOX, i3Space());
    i3Send();
    $keys = i3Rows()->pluck('destination_key')->all();
    expect(array_unique($keys))->toHaveCount(2);
    $this->bridge->targets[] = '00000000-0000-4000-8000-000000000004';
    i3Relay();
    expect(i3Rows()->count())->toBe(2)->and(i3Rows()->where('status', 'succeeded')->count())->toBe(2)
        ->and(array_unique(array_values($this->bridge->initialTurns)))->toHaveCount(2);
});

it('withholds pending and hidden input even from a moderator assistant and admits release once', function (string $status): void {
    $model = app(SpaceDefinitions::class)->get(i3Space())->model('message');
    $model::creating(static function (Message $message) use ($status): void {
        $message->setAttribute('status', $status);
    });
    $message = i3Send();
    i3StageEvent('message.created', 'held-event', $message->id->value, 1);
    expect(i3Rows()->count())->toBe(0);
    Message::query()->whereKey($message->id->value)->update(['status' => 'sent', 'revision' => 2]);
    i3StageEvent('message.restored', 'release-event', $message->id->value, 2);
    i3StageEvent('message.restored', 'release-event', $message->id->value, 2);
    i3Relay();
    expect(i3Rows()->count())->toBe(1)->and($this->bridge->initialTurns)->toHaveCount(1);
    i3StageEvent('message.restored', 'repeat-release-event', $message->id->value, 2);
    i3Relay();
    expect($this->bridge->inputs)->toHaveCount(1)->and($this->bridge->initialTurns)->toHaveCount(1);
})->with(['pending', 'hidden']);

it('does not replay an accepted initial Turn on restore or read new text under an old event', function (): void {
    $message = i3Send();
    i3Relay();
    Message::query()->whereKey($message->id->value)->update(['revision' => 3]);
    i3StageEvent('message.restored', 'restore-3', $message->id->value, 3);
    i3Relay();
    expect($this->bridge->initialTurns)->toHaveCount(1);
    $next = i3Send('before edit');
    app(Messages::class)->edit(new EditMessage($next->id, $this->human, MessageDocument::fromPlainText('after edit'), 1));
    i3Relay();
    expect(i3Rows()->where('status', 'cancelled')->value('last_error_code'))->toBe('SOURCE_SUPERSEDED')
        ->and($this->bridge->initialTurns)->toHaveCount(1);
});

it('cancels disclosure after current source moderation or assistant membership revoke', function (string $revoke): void {
    $message = i3Send();

    if ($revoke === 'moderation') {
        Message::query()->whereKey($message->id->value)->update(['status' => 'hidden']);
    } else {
        ChannelMember::query()->where('actor_type', 'agentools')->update(['left_at' => now()]);
    }
    i3Relay();
    expect(i3Rows()->value('status'))->toBe('cancelled')->and($this->bridge->acceptCalls)->toBe(0);
})->with(['moderation', 'membership']);

it('uses canonical output keys with separate immutable payload conflict and real Chatom receipts', function (): void {
    i3Send();
    $intent = i3Intent();
    $this->bridge->store($intent);
    expect(strlen($intent->key()))->toBe(67);
    $first = $this->bridge->attempt(app(OutgoingDelivery::class), $intent);
    $again = $this->bridge->attempt(app(OutgoingDelivery::class), $intent);
    expect($again->message->id)->toBe($first->message->id)->and($again->receipt)->toBe(ReceiptCode::Replayed)
        ->and(Message::query()->count())->toBe(2);
    $changed = i3Intent(body: 'Changed payload');
    expect($changed->key())->toBe($intent->key())->and($changed->hash())->not->toBe($intent->hash())
        ->and(fn () => $this->bridge->store($changed))->toThrow(BridgeFailure::class, 'DELIVERY_PAYLOAD_CONFLICT')
        ->and(fn () => app(OutgoingDelivery::class)->deliver($changed, 'fence-1'))->toThrow(BridgeFailure::class, 'DELIVERY_PAYLOAD_CONFLICT');
    // Isolate the actual destination fingerprint from the stricter external immutable-intent check.
    $command = $changed->command('fence-1');
    $strict = new SendMessage($command->channel, $command->sender, $command->content, $command->space, $command->clientMessageId,
        replyTo: $command->replyTo, contributions: [ResponseBinding::KEY => $command->contributions[ResponseBinding::KEY]]);
    expect(fn () => app(Messages::class)->send($strict))->toThrow(ReceiptConflictException::class);
});

it('recovers a lost output acknowledgement by strict replay without generation reads or duplicate unread', function (): void {
    $source = i3Send();
    $intent = i3Intent();
    $this->bridge->generateForTest($intent);
    $reads = app(ReadState::class);
    $reads->markRead(new MarkRead(i3Channel(), $this->human, $source->id));
    $this->bridge->attempt(app(OutgoingDelivery::class), $intent, loseAck: true);
    expect($this->bridge->deliveryStates[$intent->key()])->toBe('unknown');
    $before = ChannelMember::query()->where('actor_type', 'user')->first()->getAttributes();
    $unread = $reads->unreadCount(new UnreadCount(i3Channel(), $this->human));
    $receipt = $this->bridge->attempt(app(OutgoingDelivery::class), $intent);
    expect($receipt->receipt)->toBe(ReceiptCode::Replayed)->and($this->bridge->deliveryStates[$intent->key()])->toBe('delivered')
        ->and(Message::query()->count())->toBe(2)->and($this->bridge->generationCalls)->toBe(1)
        ->and(ChannelMember::query()->where('actor_type', 'user')->first()->getAttributes())->toBe($before)
        ->and($reads->unreadCount(new UnreadCount(i3Channel(), $this->human)))->toBe($unread)->and($unread)->toBe(1);
});

it('creates a new response version with supersedes and keeps terminal response state separate', function (): void {
    i3Send();
    $v1 = i3Intent(state: 'interrupted');
    $this->bridge->store($v1);
    $r1 = $this->bridge->attempt(app(OutgoingDelivery::class), $v1);
    $v2 = i3Intent(version: 2, previous: $r1->message->id);
    $this->bridge->store($v2);
    $r2 = $this->bridge->attempt(app(OutgoingDelivery::class), $v2);
    expect($r2->key)->not->toBe($r1->key)->and($r2->message->id)->not->toBe($r1->message->id)
        ->and($v1->response->state)->toBe('interrupted')->and($this->bridge->deliveryStates[$v1->key()])->toBe('delivered')
        ->and($v2->response->supersedes->id)->toBe($r1->message->id)->and(Message::query()->count())->toBe(3);
});

it('blocks stale owner fences and cancellation before send and again at Reauthorize', function (string $when): void {
    i3Send();
    $intent = i3Intent();
    $this->bridge->store($intent);

    if ($when === 'before') {
        $this->bridge->cancel($intent->key());
        expect(fn () => app(OutgoingDelivery::class)->deliver($intent, 'fence-1'))->toThrow(BridgeFailure::class, 'OWNER_FENCE_REJECTED');
    } else {
        $this->bridge->atGate = function (DeliveryIntent $intent, int $call): void {
            if ($call === 2) {
                $this->bridge->cancel($intent->key());
            }
        };
        expect(fn () => $this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toThrow(BridgeFailure::class, 'DELIVERY_UNKNOWN');
    }
    expect(Message::query()->count())->toBe(1);
})->with(['before', 'reauthorize']);

it('rechecks current moderation membership and tenant after the owner preflight', function (string $revoke): void {
    $source = i3Send();
    $intent = i3Intent();
    $this->bridge->store($intent);
    $this->bridge->atGate = function (DeliveryIntent $intent, int $call) use ($source, $revoke): void {
        if ($call !== 2) {
            return;
        }
        match ($revoke) {
            'moderation' => Message::query()->whereKey($source->id->value)->update(['status' => 'hidden']),
            'membership' => ChannelMember::query()->where('actor_type', 'agentools')->update(['left_at' => now()]),
            'tenant' => $this->tenantContext->tenant = 'another-tenant',
        };
    };
    expect(fn () => app(OutgoingDelivery::class)->deliver($intent, 'fence-1'))->toThrow(BridgeFailure::class, 'DELIVERY_UNKNOWN');
    expect(Message::query()->count())->toBe(1);
})->with(['moderation', 'membership', 'tenant']);

it('keeps possible effect after cancellation following commit and reconciles an unknown receipt', function (): void {
    i3Send();
    $intent = i3Intent();
    $this->bridge->store($intent);
    $this->bridge->attempt(app(OutgoingDelivery::class), $intent, loseAck: true);
    $this->bridge->cancel($intent->key());
    expect($this->bridge->deliveryStates[$intent->key()])->toBe('unknown')->and(Message::query()->count())->toBe(2);
    // Owner reconciliation grants a fresh claim for the SAME persisted response, without changing key/hash.
    $this->bridge->fences[$intent->key()] = 'reconcile-fence';
    $receipt = $this->bridge->attempt(app(OutgoingDelivery::class), $intent);
    $found = app(Messages::class)->find(new FindMessage(MessageId::from($receipt->message->id), i3Space()));
    expect($found->id->value)->toBe($receipt->message->id)->and($receipt->receipt)->toBe(ReceiptCode::Replayed)
        ->and($this->bridge->deliveryStates[$intent->key()])->toBe('delivered');
    $this->bridge->cancel($intent->key());
    expect($this->bridge->deliveryStates[$intent->key()])->toBe('delivered');
});

it('uses native lease recovery and fences stale incoming workers after cancellation or lease expiry', function (string $cause): void {
    i3Send();
    $leases = app(DeliveryLeases::class);
    $claim = $leases->claim(i3Space())[0];

    if ($cause === 'cancel') {
        app(DeliveryOperator::class)->cancel(i3Space(), $claim->record->deliveryId, 'leased', IncomingInput::VERSION_CURRENT, $this->human, 'REVOKED');
    } else {
        i3Rows()->update(['leased_until' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(i3Space()), -1)]);
        $leases->recover(i3Space());
    }
    expect(app(DeliveryRelay::class)->dispatch($claim))->toBeFalse()->and($this->bridge->acceptCalls)->toBe(0);

    if ($cause === 'expire') {
        i3Due();
        i3Relay();
        expect(i3Rows()->value('status'))->toBe('succeeded');
    }
})->with(['cancel', 'expire']);

it('does not let poison work block another source and uses bounded native redrive with unchanged bytes', function (): void {
    i3Send('poison');
    $poison = i3Input();
    $poisonId = DeliveryId::from(i3Rows()->value('delivery_id'));
    i3Send('healthy');
    $this->bridge->atAccept = static function (IncomingInput $input) use ($poison): void {
        if ($input->key() === $poison->key()) {
            throw new RuntimeException('PRIVATE-POISON-SENTINEL');
        }
    };
    for ($i = 0; $i < 12; $i++) {
        i3Due();
        i3Relay();
    }
    expect(i3Rows()->where('status', 'succeeded')->count())->toBe(1)->and(i3Rows()->where('status', 'dead')->count())->toBe(1)
        ->and(json_encode(i3Rows()->get()->all()))->not->toContain('PRIVATE-POISON-SENTINEL');
    $this->bridge->atAccept = null;
    expect(app(DeliveryOperator::class)->redrive(i3Space(), $poisonId, IncomingInput::VERSION_CURRENT, $this->human, 'OWNER_RECOVERED'))->toBeTrue();
    i3Relay();
    $row = i3Rows()->where('delivery_id', $poisonId->value)->first();
    expect($row->status)->toBe('succeeded')->and(IncomingInput::fromArray(json_decode($row->payload, true))->hash())->toBe($poison->hash());
});

it('leaves human writes available when bridge owners are absent', function (): void {
    foreach ([IncomingInbox::class, IncomingSelection::class, OwnerDeliveryGate::class] as $contract) {
        app()->instance($contract, new UnavailableBridge);
    }
    i3Send();
    expect(i3Rows()->count())->toBe(0)->and(Message::query()->count())->toBe(1);
});

it('rejects replaced owner leases expired payload and current policy changes before destination write', function (string $cause): void {
    i3Send();
    $intent = i3Intent();
    $this->bridge->store($intent);
    match ($cause) {
        'lease' => $this->bridge->fences[$intent->key()] = 'new-worker-fence',
        'expiry' => $this->bridge->deliveryStates[$intent->key()] = 'expired',
        'policy' => $this->bridge->policyRevisions[$intent->key()] = 'policy-v2',
    };
    expect(fn () => app(OutgoingDelivery::class)->deliver($intent, 'fence-1'))->toThrow(BridgeFailure::class)
        ->and(Message::query()->count())->toBe(1)->and($intent->response->state)->toBe('final');
})->with(['lease', 'expiry', 'policy']);

it('retries a persisted response after a real destination transaction fault without generation', function (): void {
    i3Send();
    $intent = i3Intent();
    $this->bridge->generateForTest($intent);
    $fault = true;
    DB::listen(static function (QueryExecuted $query) use (&$fault): void {
        if ($fault && str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'chatom_messages')) {
            $fault = false;

            throw new RuntimeException('PRIVATE-DB-FAULT');
        }
    });
    expect(fn () => $this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toThrow(BridgeFailure::class, 'DELIVERY_UNKNOWN');
    expect(Message::query()->count())->toBe(1)->and($this->bridge->deliveryStates[$intent->key()])->toBe('unknown');
    $receipt = $this->bridge->attempt(app(OutgoingDelivery::class), $this->bridge->intents[$intent->key()]);
    expect($receipt->receipt)->toBe(ReceiptCode::Created)->and(Message::query()->count())->toBe(2)
        ->and($this->bridge->generationCalls)->toBe(1);
});

it('retains unknown after a real post-commit exception and recovers the committed destination receipt', function (bool $typedRejection): void {
    i3Send();
    $intent = i3Intent();
    $this->bridge->store($intent);
    $fault = true;
    DB::listen(static function (QueryExecuted $query) use (&$fault, $typedRejection): void {
        if ($fault && str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'chatom_messages')) {
            $fault = false;
            app(SpaceTransactions::class)->afterCommit(i3Space(), static function () use ($typedRejection): void {
                if ($typedRejection) {
                    throw new MessageRejectedException(new TranscriptRejection('fixture_after_commit'));
                }

                throw new RuntimeException('PRIVATE-ACK-FAULT');
            });
        }
    });
    expect(fn () => $this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toThrow(BridgeFailure::class, 'DELIVERY_UNKNOWN');
    expect(Message::query()->count())->toBe(2)->and($this->bridge->deliveryStates[$intent->key()])->toBe('unknown');
    $receipt = $this->bridge->attempt(app(OutgoingDelivery::class), $intent);
    expect($receipt->receipt)->toBe(ReceiptCode::Replayed)->and(Message::query()->count())->toBe(2);
})->with([false, true]);

it('retains unknown when a committed destination becomes unavailable before receipt recovery', function (): void {
    i3Send();
    $intent = i3Intent();
    $this->bridge->generateForTest($intent);
    $this->bridge->attempt(app(OutgoingDelivery::class), $intent, loseAck: true);
    // A missing destination row alone is not evidence that its write never committed.
    Message::query()->where('sender_type', 'agentools')->forceDelete();
    expect(fn () => $this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toThrow(BridgeFailure::class, 'DELIVERY_UNKNOWN');
    expect($this->bridge->deliveryStates[$intent->key()])->toBe('unknown')->and(Message::query()->count())->toBe(1)
        ->and($this->bridge->generationCalls)->toBe(1);
});

it('preserves possible owner acceptance on native cancellation after dispatch', function (): void {
    i3Send();
    $id = DeliveryId::from(i3Rows()->value('delivery_id'));
    $this->bridge->atAccept = function () use ($id): void {
        app(DeliveryOperator::class)->cancel(i3Space(), $id, 'leased', IncomingInput::VERSION_CURRENT, $this->human, 'REVOKED');
    };
    i3Relay();
    expect($this->bridge->inputs)->toHaveCount(1)->and(i3Rows()->value('status'))->toBe('cancelled')
        ->and(i3Rows()->value('last_error_code'))->toBe('cancel_requested_after_dispatch_possible');
});

it('rejects a tenant switch in the same warm incoming worker before any owner disclosure', function (): void {
    i3Send();
    $claim = app(DeliveryLeases::class)->claim(i3Space())[0];
    $this->tenantContext->tenant = 'another-tenant';
    expect(fn () => app(DeliveryRelay::class)->dispatch($claim))->toThrow(TenantContextMismatchException::class);
    expect($this->bridge->acceptCalls)->toBe(0);
    $this->tenantContext->tenant = null;
    expect(app(DeliveryRelay::class)->dispatch($claim))->toBeTrue()->and($this->bridge->inputs)->toHaveCount(1);
});

it('retains originating alias and canonical destination scope through the stock scanner', function (): void {
    $alias = spaceRegistryFixture(app(SpaceRegistry::class),
        (new Space)->id('alias')->aliasOf('default')->tablePrefix('chatom')->channelType('messaging'))->get('alias');
    app(Messages::class)->send(SendMessage::text(i3Channel(), $this->human, 'Alias question', $alias->spaceId()));
    $rows = app(DeliveryLeases::class)->rows(i3Space(), allOrigins: true)->where('consumer_key', IncomingConsumer::KEY);
    $input = IncomingInput::fromArray(json_decode($rows->value('payload'), true, flags: JSON_THROW_ON_ERROR));
    expect($input->origin->value)->toBe('alias')->and($input->space->value)->toBe('default');
    i3Relay();
    expect($rows->value('status'))->toBe('succeeded')->and($this->bridge->inputs)->toHaveCount(1);
});

it('uses real Forum moderation transitions to release hidden input and deduplicates subsequent restores', function (string $status): void {
    $this->bridge->targets = [];
    ChatomConfig::override(['chatom.plugins.disabled' => ['agentools.chatom']]);
    $world = new GoldenWorld($this);
    ChatomConfig::override(['chatom.plugins.disabled' => [], 'chatom.actors.providers' => [AssistantProvider::class, GoldenWorld::class]]);
    \Chatom\Tests\Fixtures\AgenToolsChatom\migrateLifecycleForTests();
    ForumMember::query()->create(['channel_id' => $world->topicChannel,
        'actor_type' => 'agentools', 'actor_id' => OwnerContractsDouble::ASSISTANT, 'channel_role' => MemberRole::Member,
        'joined_at' => now(), 'notifications' => true]);
    app(AgentRouteGuard::class)->assign(OwnerContractsDouble::ASSISTANT, $world->topicChannel, AgentRouteGuard::ROUTE_OUTBOX, SpaceId::from('forum'));
    $post = $world->posts[1];
    // Seed an initially held row; release itself uses the existing real HTTP operation and MessageTransitionsV2.
    ForumMessage::query()->whereKey($post)->update(['status' => $status]);

    if ($status === 'pending') {
        $world->request('chatom.forum.messages.hide', ['id' => $post], ['revision' => $world->messageRevision($post)])->assertSuccessful();
    }
    $this->bridge->targets = [OwnerContractsDouble::ASSISTANT];
    $world->request('chatom.forum.messages.restore', ['id' => $post], ['revision' => $world->messageRevision($post)])->assertSuccessful();
    // Forum restores Pending to Pending; that is still withheld, not an authorized publication.
    $turns = $status === 'pending' ? 0 : 1;
    expect($this->bridge->initialTurns)->toHaveCount($turns)
        ->and(ForumMessage::query()->whereKey($post)->value('status'))->toBe($status === 'pending' ? MessageStatus::Pending : MessageStatus::Sent);
    $world->request('chatom.forum.messages.hide', ['id' => $post], ['revision' => $world->messageRevision($post)])->assertSuccessful();
    $world->request('chatom.forum.messages.restore', ['id' => $post], ['revision' => $world->messageRevision($post)])->assertSuccessful();
    expect($this->bridge->inputs)->toHaveCount($turns)->and($this->bridge->initialTurns)->toHaveCount($turns);
    Carbon::setTestNow();
    Str::createUuidsNormally();
})->with(['pending', 'hidden']);

it('tags null tenant and separates every identity dimension without including payload hash', function (): void {
    i3Send();
    $intent = i3Intent();
    expect(BridgeKeys::hash(BridgeKeys::tenant(null)))->not->toBe(BridgeKeys::hash(BridgeKeys::tenant('central')));
    $base = ['v' => 1, 'tenant' => BridgeKeys::tenant(null), 'space' => 'default', 'destination' => i3Channel()->value,
        'assistant' => $intent->response->assistant, 'turn' => 'turn-1', 'response_version' => 1, 'kind' => 'text', 'part' => 'final'];
    expect($intent->key())->toBe('ai:'.BridgeKeys::hash($base));
    foreach (['tenant' => BridgeKeys::tenant('tenant-a'), 'space' => 'another', 'destination' => 'another', 'assistant' => 'another',
        'turn' => 'another', 'response_version' => 2, 'kind' => 'another', 'part' => 'another'] as $field => $value) {
        expect('ai:'.BridgeKeys::hash([...$base, $field => $value]))->not->toBe($intent->key());
    }
});

it('serializes two real destination sends on independent PostgreSQL backends', function (bool $changed): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    i3Send();
    $intent = i3Intent();
    $directory = sys_get_temp_dir().'/chatom-i3-race-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $processes = [];
    $lock = TestDatabaseGuard::connect($config);
    $connection = app(SpaceTransactions::class)->connection(i3Space());
    $channelTable = app(SpaceDefinitions::class)->get(i3Space())->table('channels');

    try {
        $lock->beginTransaction();
        $query = $lock->prepare('select id from '.$channelTable.' where id = ? for update');
        $query->execute([i3Channel()->value]);
        foreach ([0, 1] as $index) {
            $candidate = $changed && $index === 1 ? i3Intent(body: 'Changed concurrent proposal') : $intent;
            file_put_contents($directory.'/'.$index.'.json', json_encode(['channel' => i3Channel()->value,
                'response' => $candidate->response->toArray(), 'content' => $candidate->content->toArray(),
                'input' => $candidate->input->toArray()], JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/AgenToolsChatom/delivery-worker.php',
                $directory.'/'.$index.'.json', $directory.'/start'], getcwd(), timeout: 30);
            $process->start();
            $processes[] = $process;
        }
        $deadline = microtime(true) + 15;
        do {
            $ready = array_map(fn ($p) => json_decode(explode("\n", trim($p->getOutput()))[0], true), $processes);

            if (count(array_filter($ready, fn ($r) => $r['ready'] ?? false)) === 2) {
                break;
            }
            foreach ($processes as $p) {
                if (! $p->isRunning()) {
                    throw new RuntimeException($p->getErrorOutput().$p->getOutput());
                }
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect($ready[0]['ready'] ?? false)->toBeTrue()->and($ready[1]['ready'] ?? false)->toBeTrue()
            ->and($ready[0]['pid'])->not->toBe($ready[1]['pid']);
        touch($directory.'/start');
        // Both transactions must actually wait on the held server lock before release.
        do {
            $waiters = $connection->selectOne("select count(*) as n from pg_stat_activity where pid in (?, ?) and wait_event_type = 'Lock'",
                [$ready[0]['pid'], $ready[1]['pid']])->n;

            if ((int) $waiters === 2) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect((int) $waiters)->toBe(2);
        $lock->commit();
        $outcomes = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
            $lines = explode("\n", trim($process->getOutput()));
            $outcomes[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
        }
        $statuses = array_column($outcomes, 'status');
        sort($statuses);
        $expected = $changed ? ['created', 'DELIVERY_PAYLOAD_CONFLICT'] : ['created', 'replayed'];
        sort($expected);
        expect($statuses)->toBe($expected)->and(Message::query()->count())->toBe(2);

        if (! $changed) {
            expect($outcomes[0]['message'])->toBe($outcomes[1]['message']);
        }
        $receiptTable = app(SpaceDefinitions::class)->get(i3Space())->table('receipts');
        expect($connection->table($receiptTable)->where('client_key', $intent->key())->count())->toBe(1);
    } finally {
        if ($lock->inTransaction()) {
            $lock->rollBack();
        }
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
        foreach (glob($directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($directory);
    }
})->with(['same payload' => [false], 'changed payload' => [true]])->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::SQLITE_SKIP_REASON,
);
