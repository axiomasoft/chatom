<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Tests\Support\Outbox\RelayFixture as F;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('conditionally cancels pending and dead rows without resurrecting or claiming them', function (string $status): void {
    $id = F::stage();
    F::row()->update(['status' => $status]);
    $operator = app(DeliveryOperator::class);
    $actor = ActorRef::of('operator', 'ops');
    expect($operator->cancel(F::space(), $id, $status, 2, $actor, 'REVOKED'))->toBeFalse()
        ->and($operator->cancel(F::space(), $id, $status, 1, $actor, 'REVOKED'))->toBeTrue()
        ->and($operator->cancel(F::space(), $id, $status, 1, $actor, 'REVOKED'))->toBeFalse()
        ->and(F::row()->value('status'))->toBe('cancelled')
        ->and(app(DeliveryLeases::class)->claim(F::space()))->toBe([]);
})->with(['pending', 'dead']);

it('preserves a leased token on operator cancel and rechecks before external dispatch', function (): void {
    $id = F::stage();
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    app(DeliveryOperator::class)->cancel(F::space(), $id, 'leased', 1, ActorRef::of('operator', 'ops'), 'REVOKED');
    expect(F::row()->value('lease_token'))->toBe($claim->token)
        ->and(app(DeliveryLeases::class)->renew($claim, 60))->toBeFalse()
        ->and(app(DeliveryRelay::class)->dispatch($claim))->toBeFalse()
        ->and(F::$sent)->toBe([])->and(F::row()->value('status'))->toBe('cancelled')
        ->and(F::row()->value('last_error_code'))->toBe('DELIVERY_CANCELLED_BEFORE_SEND');
});

it('records cancellation after dispatch as possible effect and never reclaims an expired cancelled lease', function (): void {
    $id = F::stage();
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    F::$handler = function () use ($id): DeliveryResult {
        app(DeliveryOperator::class)->cancel(F::space(), $id, 'leased', 1, ActorRef::of('operator', 'ops'), 'REVOKED');

        return DeliveryResult::succeeded();
    };
    app(DeliveryRelay::class)->dispatch($claim);
    expect(F::row()->value('last_error_code'))->toBe('cancel_requested_after_dispatch_possible');
    F::stage('another');
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    app(DeliveryOperator::class)->cancel(F::space(), $claim->record->deliveryId, 'leased', 1, ActorRef::of('operator', 'ops'), 'REVOKED');
    F::expire();
    app(DeliveryLeases::class)->recover(F::space());
    expect(F::row()->where('status', 'cancelled')->count())->toBe(2)
        ->and(app(DeliveryLeases::class)->claim(F::space()))->toBe([]);
});
