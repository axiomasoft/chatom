<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Exceptions\ActorNotFoundException;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Notifications\Contracts\IdempotentPushDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Notifications\Internal\PushDelivery;
use Chatom\Notifications\Internal\PushIdentity;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Enums\DeliveryOutcome;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Tests\Fixtures\Api\PushFixture as F;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('commits a body-free parent before wake and recovers it by polling with stable event and delivery IDs', function (): void {
    $channel = F::channel();
    F::db()->beginTransaction();
    $sent = F::send($channel);
    $parent = F::rows()->sole();
    expect($parent->status)->toBe('pending')->and($parent->source_id)->toBe('message.created:'.$sent->message->id->value)
        ->and($parent->payload)->not->toContain('private preview', 'recipient-0')->and(F::$sent)->toBe([])->and(F::$bulk)->toBe([]);
    F::db()->commit();
    F::drain();
    expect(F::rows()->value('status'))->toBe('succeeded')->and(F::rows('core.push')->value('status'))->toBe('succeeded')
        ->and(F::$sent)->toHaveCount(1)->and(F::$bulk)->toBe([]);
    $data = F::$sent[0][1]->data;
    expect($data['event_id'])->toBe($parent->source_id)->and($data['delivery_id'])->toBe(F::rows('core.push')->value('delivery_id'))
        ->and(F::$sent[0][1]->body)->toBe('private preview');
});

it('rolls back message event and parent when required push staging fails', function (): void {
    $channel = F::channel();
    $fail = true;
    DB::listen(static function (QueryExecuted $q) use (&$fail): void {
        if ($fail && str_contains($q->sql, 'outbox_deliveries') && str_starts_with(strtolower($q->sql), 'insert')) {
            $fail = false;

            throw new RuntimeException('push parent fault');
        }
    });
    expect(fn () => F::send($channel))->toThrow(RuntimeException::class, 'push parent fault');
    expect(Message::query()->count())->toBe(0)->and(F::rows()->count())->toBe(0)
        ->and(F::db()->table('chatom_outbox')->where('event_id', 'like', 'message.created:%')->count())->toBe(0);
});

it('creates no silent null-driver or replay obligation and never replays historical events', function (): void {
    $channel = F::channel();
    F::send($channel, silent: true);
    expect(F::rows()->count())->toBe(0);
    ChatomConfig::override(['chatom.drivers.push' => 'null']);
    F::send($channel);
    expect(F::rows()->count())->toBe(0);
    ChatomConfig::override(['chatom.drivers.push' => 'probe']);
    F::send($channel, client: 'once');
    F::send($channel, client: 'once');
    expect(F::rows()->count())->toBe(1);
    F::drain();
    expect(F::$sent)->toHaveCount(1)->and(F::$bulk)->toBe([]);
});

it('preserves old driver and notification constructor ABI with an additive optional idempotent contract', function (): void {
    $parameters = static fn (string $class, string $method): array => array_map(static fn (ReflectionParameter $p): array => [$p->getName(), (string) $p->getType()], (new ReflectionMethod($class, $method))->getParameters());
    expect($parameters(PushDriver::class, 'send'))->toBe([['recipient', 'Chatom\\Actors\\Data\\ActorRef'], ['notification', PushNotificationData::class]])
        ->and($parameters(PushDriver::class, 'sendBulk'))->toBe([['recipients', 'array'], ['notification', PushNotificationData::class]])
        ->and($parameters(PushNotificationData::class, '__construct'))->toBe([['title', 'string'], ['body', 'string'], ['data', 'array']])
        ->and(is_subclass_of(IdempotentPushDriver::class, PushDriver::class))->toBeTrue();
});

it('rechecks current seat preference visibility and online state before sending', function (string $condition, string $reason): void {
    $sent = F::send();
    F::drain(1);
    $seat = F::db()->table('chatom_members')->where('actor_id', 'recipient-0');
    match ($condition) {
        'left' => $seat->update(['left_at' => now()]),
        'rejoined' => $seat->update(['notification_join_position' => $sent->message->position]),
        'preference' => $seat->update(['notifications' => false]),
        'hidden' => Message::query()->whereKey($sent->message->id->value)->update(['status' => 'hidden']),
        'deleted' => Message::query()->whereKey($sent->message->id->value)->delete(),
        'online' => app(PresenceStore::class)->touch(app(ScopeResolver::class)->actorKey('online', ActorRef::of('user', 'recipient-0')), 60),
    };
    F::drain();
    expect(F::$sent)->toBe([])->and(F::rows('core.push')->value('status'))->toBe('cancelled')->and(F::rows('core.push')->value('last_error_code'))->toBe($reason);
})->with([
    ['left', 'PUSH_MEMBERSHIP_OR_PREFERENCE_CHANGED'], ['rejoined', 'PUSH_MEMBERSHIP_OR_PREFERENCE_CHANGED'], ['preference', 'PUSH_MEMBERSHIP_OR_PREFERENCE_CHANGED'],
    ['hidden', 'PUSH_MESSAGE_NOT_VISIBLE'], ['deleted', 'PUSH_MESSAGE_NOT_VISIBLE'], ['online', 'PUSH_RECIPIENT_ONLINE'],
]);

it('rechecks recipient and message authority after a presence lookup', function (string $condition, string $reason): void {
    $sent = F::send();
    F::drain(1);
    $this->mock(PresenceStore::class)->shouldReceive('exists')->once()->andReturnUsing(function () use ($condition, $sent): bool {
        match ($condition) {
            'left' => F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['left_at' => now()]),
            'preference' => F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['notifications' => false]),
            'hidden' => Message::query()->whereKey($sent->message->id->value)->update(['status' => 'hidden']),
            'deleted' => Message::query()->whereKey($sent->message->id->value)->delete(),
        };

        return false;
    });

    F::drain();

    expect(F::$sent)->toBe([])
        ->and(F::rows('core.push')->value('status'))->toBe('cancelled')
        ->and(F::rows('core.push')->value('last_error_code'))->toBe($reason);
})->with([
    ['left', 'PUSH_MEMBERSHIP_OR_PREFERENCE_CHANGED'],
    ['preference', 'PUSH_MEMBERSHIP_OR_PREFERENCE_CHANGED'],
    ['hidden', 'PUSH_MESSAGE_NOT_VISIBLE'],
    ['deleted', 'PUSH_MESSAGE_NOT_VISIBLE'],
]);

it('rechecks notification preferences after the host channel view grant', function (): void {
    F::send();
    F::drain(1);
    $this->mock(ChannelAccess::class)->shouldReceive('view')->andReturnUsing(function (): bool {
        F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['notifications' => false]);

        return true;
    });

    F::drain();

    expect(F::$sent)->toBe([])
        ->and(F::rows('core.push')->value('status'))->toBe('cancelled')
        ->and(F::rows('core.push')->value('last_error_code'))->toBe('PUSH_MEMBERSHIP_OR_PREFERENCE_CHANGED');
});

it('retains stable keys through lost provider acknowledgement with honest legacy duplicates', function (bool $idempotent): void {
    F::$idempotent = $idempotent;
    F::send();
    F::drain(1);
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    $handler = app()->make(PushDelivery::class, ['claim' => $claim]);
    $handler->deliver($claim->record); // provider accepted; process dies before settlement
    F::expire();
    F::retry();
    F::drain();
    expect(F::$sent)->toHaveCount($idempotent ? 1 : 2)->and(F::rows('core.push')->value('status'))->toBe('succeeded');

    if ($idempotent) {
        expect(F::$keys)->toBe([$claim->record->idempotencyKey]);
    } else {
        expect(F::$sent[0][1]->data)->toBe(F::$sent[1][1]->data);
    }
})->with([false, true]);

it('delivers exact large join watermarks through ledger staging claiming and redelivery', function (int $watermark): void {
    F::$idempotent = true;
    $channel = F::channel();
    F::db()->table('chatom_channels')->where('id', $channel->getKey())->update(['next_message_position' => $watermark]);
    F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['notification_join_position' => $watermark]);
    $sent = F::send($channel);
    expect($sent->message->position)->toBe($watermark + 1);
    F::drain(1);
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    expect($claim->record->payload['notification_join_position'])->toBe((string) $watermark)
        ->and($claim->record->destinationKey)->toBe(PushIdentity::recipient('probe', ActorRef::of('user', 'recipient-0'), $watermark));
    app()->make(PushDelivery::class, ['claim' => $claim])->deliver($claim->record);
    F::expire(); // Provider accepted, but its completion acknowledgement was lost.
    F::retry();
    F::drain();
    expect(F::rows('core.push')->value('status'))->toBe('succeeded')
        ->and(F::rows('core.push')->value('delivery_id'))->toBe($claim->record->deliveryId->value)
        ->and(F::$keys)->toBe([$claim->record->idempotencyKey])->and(F::$sent)->toHaveCount(1);
})->with([9007199254740992, 9007199254740993, 9223372036854775806]);

it('accepts canonical decimal join watermarks and rejects integer or noncanonical watermarks', function (mixed $position, bool $valid): void {
    F::send();
    F::drain(1);
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    $r = $claim->record;
    $record = new DeliveryRecord($r->deliveryId, $r->source, $r->sourceEventId, $r->space, $r->key, $r->destinationKey,
        $r->version, $r->attempt, [...$r->payload, 'notification_join_position' => $position], $r->scope, $r->progress);
    $result = app()->make(PushDelivery::class, ['claim' => $claim])->deliver($record);
    expect($result->outcome)->toBe($valid ? DeliveryOutcome::Succeeded : DeliveryOutcome::PermanentFailure)
        ->and($result->errorCode)->toBe($valid ? null : 'PUSH_RECIPIENT_IDENTITY_INVALID')
        ->and(F::$sent)->toHaveCount($valid ? 1 : 0);
})->with([
    'integer zero' => [0, false], 'decimal zero' => ['0', true],
    'leading zero' => ['00', false], 'negative' => ['-1', false], 'sign' => ['+0', false],
    'exponent' => ['0e0', false], 'empty' => ['', false], 'missing' => [null, false],
    'float' => [0.0, false], 'lossy float' => [9007199254740992.0, false],
    'overflow' => ['9223372036854775808', false],
]);

it('delivers both framed actor identities without a page-wide intent collision', function (): void {
    $channel = F::channel(2);
    F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['actor_id' => '42']);
    F::db()->table('chatom_members')->where('actor_id', 'recipient-1')->update(['actor_type' => 'use', 'actor_id' => 'r42']);
    F::send($channel);
    F::drain();
    expect(F::rows('core.push')->distinct()->count('destination_key'))->toBe(2)->and(F::$sent)->toHaveCount(2)
        ->and(array_map(static fn ($sent): string => $sent[0]->type.'/'.$sent[0]->id, F::$sent))->toEqualCanonicalizing(['user/42', 'use/r42']);
});

it('parks changed destination identity but drains captured durable debt during migration mode', function (): void {
    F::send();
    F::drain(1);
    ChatomConfig::override(['chatom.push.destination_revisions' => ['probe' => 'new-destination']]);
    F::drain();
    expect(F::$sent)->toBe([])->and(F::rows('core.push')->value('status'))->toBe('dead')->and(F::rows('core.push')->value('last_error_code'))->toBe('PUSH_DESTINATION_CHANGED');
});

it('retries presence failure rather than interpreting it as offline and ignores posting mute', function (): void {
    F::send();
    F::drain(1);
    F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['muted_until' => '2099-01-01 00:00:00']);
    $original = app(PresenceStore::class);
    $broken = Mockery::mock(PresenceStore::class);
    $broken->shouldReceive('exists')->once()->andThrow(new RuntimeException('presence unavailable'));
    app()->instance(PresenceStore::class, $broken);
    F::drain();
    expect(F::$sent)->toBe([])->and(F::rows('core.push')->value('status'))->toBe('pending');
    app()->instance(PresenceStore::class, $original);
    F::retry();
    F::drain();
    expect(F::$sent)->toHaveCount(1);
});

it('cancels current authorization denial and builds previews from current authorized content', function (bool $deny): void {
    $sent = F::send();
    F::drain(1);

    if ($deny) {
        $reader = Mockery::mock(ViewerMessageReader::class);
        $reader->shouldReceive('visibilityOf')->once()->andReturn([$sent->message->id->value => MessageReadVisibility::Withheld]);
        app()->instance(ViewerMessageReader::class, $reader);
    } else {
        Message::query()->whereKey($sent->message->id->value)->update(['body' => 'current authorized preview']);
    }
    F::drain();
    expect(F::$sent)->toHaveCount($deny ? 0 : 1)->and(F::rows('core.push')->value('status'))->toBe($deny ? 'cancelled' : 'succeeded');

    if (! $deny) {
        expect(F::$sent[0][1]->body)->toBe('current authorized preview');
    }
})->with([true, false]);

it('refuses another tenant and alias origin before reading or sending a captured recipient', function (): void {
    $tenants = new class implements TenantContext
    {
        public string $key = 'A';

        public function current(): ?TenantKey
        {
            return TenantKey::from($this->key);
        }
    };
    app()->instance(TenantContext::class, $tenants);
    F::send();
    F::drain(1);
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    $tenants->key = 'B';
    F::db()->enableQueryLog();
    F::db()->flushQueryLog();
    expect(fn () => app(DeliveryRelay::class)->dispatch($claim))->toThrow(TenantContextMismatchException::class);
    expect(F::db()->getQueryLog())->toBe([])->and(F::$sent)->toBe([]);
    $tenants->key = 'A';
    $r = $claim->record;
    $other = new DeliveryRecord($r->deliveryId, $r->source, $r->sourceEventId, SpaceId::from('alias'), $r->key, $r->destinationKey, $r->version, $r->attempt, $r->payload, $r->scope);
    expect(fn () => app()->make(PushDelivery::class, ['claim' => $claim])->deliver($other))->toThrow(InvalidArgumentException::class, 'PUSH_SCOPE_OR_PAYLOAD_INVALID');
    expect(F::db()->getQueryLog())->toBe([])->and(F::$sent)->toBe([]);
    F::db()->disableQueryLog();
});

it('creates no obligation for withheld pending or hidden accepted messages', function (string $status): void {
    $model = app(SpaceDefinitions::class)->default()->model('message');
    $model::creating(static function (Message $message) use ($status): void {
        $message->setAttribute('status', $status);
    });
    F::send();
    expect(F::rows()->count())->toBe(0)->and(F::rows('core.push')->count())->toBe(0)->and(F::$bulk)->toBe([]);
})->with(['pending', 'hidden']);

it('creates no extra push obligation for rejected sends edits deletes or restores', function (): void {
    $channel = F::channel();
    ChatomConfig::override(['chatom.content_filters.blocklist' => ['private']]);
    expect(fn () => F::send($channel))->toThrow(MessageRejectedException::class);
    expect(F::rows()->count())->toBe(0);
    ChatomConfig::override(['chatom.content_filters.blocklist' => []]);
    $sent = F::send($channel)->message;
    $messages = app(Messages::class);
    $messages->edit(new EditMessage($sent->id, $sent->sender, MessageDocument::fromPlainText('edited'), $sent->revision));
    $messages->delete(new DeleteMessage($sent->id, $sent->sender, DeleteScope::Everyone, $sent->revision + 1));
    Message::withTrashed()->whereKey($sent->id->value)->firstOrFail()->restore();
    expect(F::rows()->count())->toBe(1)->and(F::rows('core.push')->count())->toBe(0)->and(F::$bulk)->toBe([]);
});

it('keeps ordinary recipient transport attempts bounded and redrives the same delivery identity', function (): void {
    F::send();
    F::drain(1);
    $child = F::rows('core.push')->sole();
    F::rows('core.push')->update(['attempts' => 11]);
    F::$fail = true;
    F::drain();
    expect(F::rows('core.push')->value('status'))->toBe('dead')->and(F::rows('core.push')->value('attempts'))->toBe(12);
    F::$fail = false;
    expect(app(DeliveryOperator::class)->redrive(F::space(), DeliveryId::from($child->delivery_id), 1,
        ActorRef::of('user', 'operator'), 'retry-transport'))->toBeTrue();
    F::drain();
    expect(F::rows('core.push')->value('status'))->toBe('succeeded')->and(F::rows('core.push')->value('delivery_id'))->toBe($child->delivery_id)
        ->and(F::$sent)->toHaveCount(2)->and(F::$sent[0][1]->data)->toBe(F::$sent[1][1]->data);
});

it('uses a generic safe sender name when the actor or its provider has gone away', function (string $exception): void {
    F::send();
    F::drain(1);
    $original = app(ActorDirectory::class);
    $directory = Mockery::mock(ActorDirectory::class);
    $directory->shouldReceive('resolve')->andReturnUsing(static function (ActorRef $actor) use ($original, $exception) {
        if ($actor->type === 'user' && $actor->id === '1') {
            throw $exception::forMessage('sender unavailable');
        }

        return $original->resolve($actor);
    });
    $directory->shouldReceive('refOf')->andReturnUsing($original->refOf(...));
    app()->instance(ActorDirectory::class, $directory);
    F::drain();
    expect(F::$sent)->toHaveCount(1)->and(F::$sent[0][1]->title)->toBe('New message')
        ->and(F::rows('core.push')->value('status'))->toBe('succeeded');
})->with([ActorNotFoundException::class, UnknownActorTypeException::class]);

it('requires current owner permission even when message classification would be visible', function (): void {
    F::send();
    F::drain(1);
    $access = Mockery::mock(ChannelAccess::class);
    $access->shouldReceive('view')->once()->andReturn(false);
    app()->instance(ChannelAccess::class, $access);
    F::drain();
    expect(F::$sent)->toBe([])->and(F::rows('core.push')->value('status'))->toBe('cancelled')
        ->and(F::rows('core.push')->value('last_error_code'))->toBe('PUSH_MESSAGE_NOT_VISIBLE');
});
