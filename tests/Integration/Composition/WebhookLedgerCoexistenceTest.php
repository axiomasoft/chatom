<?php

declare(strict_types=1);

use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Outbox\RelayFixture as F;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Support\Facades\Queue;

pest()->group('committed-baseline');
beforeEach(function (): void {
    F::boot();
    Queue::fake();
    // Fanout stages only a catalogued shared family. This fixture wire key is not a core family.
    $catalog = app(EventFamilyRegistry::class);
    app()->instance(EventFamilyRegistry::class, new EventFamilyRegistry([
        ...$catalog->all(),
        new EventFamily(
            family: 'test.relay.accepted',
            wireKey: 'test.relay.accepted',
            kind: EventKind::DomainFact,
            audience: EventAudience::Shared,
            schema: 'test.relay.accepted',
            revisionScope: 'message',
            recovery: 'snapshot',
        ),
    ]));
    WebhookEndpoint::query()->create(['space' => 'default', 'url' => 'https://hooks.test/receive',
        'events' => ['test.relay.accepted'], 'signing_secret' => 'whsec_dGVzdA==', 'is_active' => true, 'failure_count' => 0]);
});

it('stages webhook work once in its own ledger without a core shadow or relay transport', function (): void {
    $space = app(SpaceDefinitions::class)->default();
    app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'coexist', []);
    app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'coexist', []);
    expect(WebhookDelivery::query()->count())->toBe(1)->and(F::row()->count())->toBe(3)
        ->and(F::row()->where('consumer_key', 'like', '%webhook%')->exists())->toBeFalse();
    $this->artisan('chatom:relay', ['--central' => true])->assertSuccessful();
    expect(WebhookDelivery::query()->count())->toBe(1)->and(WebhookDelivery::query()->value('attempts'))->toBe(0)
        ->and(F::row()->where('status', 'succeeded')->count())->toBe(3);
});

it('rolls back webhook staging with a later required fanout fault', function (): void {
    $proofObservations = [];
    F::$failFanout = true;
    $space = app(SpaceDefinitions::class)->default();
    expect(ConformanceProofControl::observeException(fn () => app(OutboxWriter::class)->stage($space, 'test.relay.accepted', 'rollback', []), $proofObservations, 'attempt-1'))->toThrow(RuntimeException::class);
    expect(WebhookDelivery::query()->count())->toBe(0)->and(F::row()->count())->toBe(0)
        ->and(app(SpaceTransactions::class)->connection(F::space())->table($space->table('outbox'))->count())->toBe(0);
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/WebhookLedgerCoexistenceTest.php::rolls back webhook staging with a later required fanout fault', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});
