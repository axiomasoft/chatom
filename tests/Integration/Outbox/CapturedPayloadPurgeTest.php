<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated;
use Chatom\Broadcasting\Internal\Settings\BroadcastingSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Support\Outbox\AgentFixture as F;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('purges captured source and reply proposals while retaining content-free identities and canonical replies', function (): void {
    $source = F::send(body: 'SOURCE-PURGE-PRIVATE')->message;
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r): void {
        $r->draft('answer', MessageDocument::fromPlainText('REPLY-PURGE-PRIVATE'));
        $r->revise('answer', 'change-1', MessageDocument::fromPlainText('CHANGE-PURGE-PRIVATE'));
    };
    F::retry();
    expect(F::rows()->value('payload'))->toContain('SOURCE-PURGE-PRIVATE')
        ->and(F::journal()->value('initial_content'))->toContain('REPLY-PURGE-PRIVATE')
        ->and(F::journal('agent_reply_changes')->value('content'))->toContain('CHANGE-PURGE-PRIVATE');
    $hash = F::rows()->value('content_hash');
    $delivery = DeliveryId::from(F::rows()->value('delivery_id'));
    app(MessageService::class)->purge(Message::query()->findOrFail($source->id->value));
    expect(F::rows()->value('payload'))->not->toContain('SOURCE-PURGE-PRIVATE')
        ->and(F::journal()->value('initial_content'))->not->toContain('REPLY-PURGE-PRIVATE')
        ->and(F::journal('agent_reply_changes')->value('content'))->not->toContain('CHANGE-PURGE-PRIVATE')
        ->and(json_encode(F::journal('outbox')->get()->all()))->not->toContain('SOURCE-PURGE-PRIVATE')
        ->and(F::rows()->value('content_hash'))->toBe($hash)
        ->and(Message::query()->where('body', 'CHANGE-PURGE-PRIVATE')->count())->toBe(1)
        ->and(app(DeliveryOperator::class)->redrive(F::space(), $delivery, 1, ActorRef::of('user', '1'), 'RECOVER'))->toBeFalse();
});

it('scrubs real broadcast snapshots and fences captured native work without disclosing diagnostics', function (string $phase): void {
    $wire = new stdClass;
    $wire->calls = 0;
    DriverTesting::register(app(), 'broadcast', 'purge-spy', static fn () => new class($wire) implements BroadcastDriver
    {
        public function __construct(public object $wire) {}

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->wire->calls++;
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void
        {
            $this->wire->calls++;
        }

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
    });
    ChatomConfig::set('chatom.drivers.broadcast', 'purge-spy');
    app()->bind(PublishMessageCreated::class, static function (): Stage {
        throw new RuntimeException('LOST_WAKE_FIXTURE');
    });
    $source = F::send(body: 'BROADCAST-PURGE-PRIVATE')->message;
    $rows = F::journal('outbox_deliveries')->whereIn('consumer_key', ['core.agent', 'core.broadcast']);
    expect((clone $rows)->where('consumer_key', 'core.broadcast')->value('payload'))->toContain('BROADCAST-PURGE-PRIVATE');
    $hashes = (clone $rows)->pluck('content_hash', 'delivery_id')->all();
    $claims = $phase === 'claimed' ? app(DeliveryLeases::class)->claim(F::space(), 10) : [];

    if ($phase === 'pruned') {
        app(DeliveryRelay::class)->processSpace(F::space(), 100);
        expect($wire->calls)->toBe(1);
        $wire->calls = 0;
        F::journal('outbox')->update(['created_at' => '2000-01-01 00:00:00']);
        $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful(); // Explicit component age fixture.
        expect(F::journal('outbox')->count())->toBe(0);
    }
    app(MessageService::class)->purge(Message::query()->findOrFail($source->id->value));
    foreach ($claims as $claim) {
        expect(app(DeliveryRelay::class)->dispatch($claim))->toBeFalse();
    }
    app(DeliveryRelay::class)->processSpace(F::space(), 100);
    expect($wire->calls)->toBe(0);
    expect((clone $rows)->where('status', $phase === 'pruned' ? 'succeeded' : 'cancelled')->count())->toBe(2)
        ->and((clone $rows)->pluck('content_hash', 'delivery_id')->all())->toBe($hashes)
        ->and(json_encode(F::journal('outbox')->get()->all()))->not->toContain('BROADCAST-PURGE-PRIVATE')
        ->and(json_encode((clone $rows)->get()->all()))->not->toContain('BROADCAST-PURGE-PRIVATE')
        ->and(F::$invocations)->toHaveCount($phase === 'pruned' ? 1 : 0);

    if ($phase === 'claimed') {
        expect((clone $rows)->where('last_error_code', 'RESOURCE_PURGED_AFTER_DISPATCH_POSSIBLE')->count())->toBe(2);
    }
})->with(['pending', 'claimed', 'pruned']);

it('erases purged destination proposals and preserves committed semantic slot tombstones', function (): void {
    F::send();
    $replyId = null;
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use (&$replyId): void {
        $replyId = $r->draft('answer', MessageDocument::fromPlainText('INITIAL-DESTINATION-PRIVATE'));
        $r->revise('answer', 'checkpoint', MessageDocument::fromPlainText('REVISED-DESTINATION-PRIVATE'));
    };
    F::retry();
    $slot = F::journal()->sole();
    app(MessageService::class)->purge(Message::query()->findOrFail($replyId->value));
    expect(F::journal()->value('initial_content'))->toBe('{}')
        ->and(F::journal('agent_reply_changes')->value('content'))->toBe('{}')
        ->and(F::journal()->value('message_id'))->toBe($slot->message_id)
        ->and(F::journal()->value('initial_content_hash'))->toBe($slot->initial_content_hash)
        ->and(F::journal()->value('state'))->toBe('committed');
    F::rows()->update(['status' => 'dead']); // Imported operational retry fixture, same original invocation identity.
    app(DeliveryOperator::class)->redrive(F::space(), DeliveryId::from(F::rows()->value('delivery_id')), 1, ActorRef::of('user', '1'), 'RETRY_AFTER_PURGE');
    F::retry();
    expect(Message::query()->whereKey($replyId->value)->exists())->toBeFalse()->and(Message::query()->count())->toBe(1);
});

it('vetoes captured webhook payloads in the actual message event shape before purge cleanup', function (string $state): void {
    Bus::fake([DeliverWebhook::class]);
    WebhookEndpoint::query()->create(['space' => 'default', 'url' => 'https://hooks.example.test/in',
        'events' => ['message.created'], 'signing_secret' => 'component-fixture-secret']);
    $source = F::send(body: 'WEBHOOK-PURGE-PRIVATE')->message;
    $delivery = WebhookDelivery::query()->sole();
    $delivery->update(['status' => $state]);
    expect($delivery->payload['id'])->toBe($source->id->value)->and(json_encode($delivery->payload))->toContain('WEBHOOK-PURGE-PRIVATE');
    expect(fn () => app(MessageService::class)->purge(Message::query()->findOrFail($source->id->value)))
        ->toThrow(MessageRejectedException::class);
    expect(Message::query()->whereKey($source->id->value)->exists())->toBeTrue()
        ->and(F::rows()->value('payload'))->toContain('WEBHOOK-PURGE-PRIVATE');
})->with(['pending', 'leased', 'retryable', 'failed']);

it('fences a broadcast purged during handler preflight after the relay accepted its claim', function (): void {
    $wire = new stdClass;
    $wire->calls = 0;
    DriverTesting::register(app(), 'broadcast', 'late-purge-spy', static fn () => new class($wire) implements BroadcastDriver
    {
        public function __construct(public object $wire) {}

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->wire->calls++;
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void
        {
            $this->wire->calls++;
        }

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
    });
    ChatomConfig::set('chatom.drivers.broadcast', 'late-purge-spy');
    app()->bind(PublishMessageCreated::class, static function (): Stage {
        throw new RuntimeException('LOST_WAKE_FIXTURE');
    });
    $source = F::send(body: 'LATE-PURGE-PRIVATE')->message;
    app()->instance(BroadcastingSettings::class,
        new BroadcastingSettings(1));
    $purged = false;
    Log::listen(static function ($event) use (&$purged, $source): void {
        if (! $purged && $event->message === 'chatom.broadcasting.payload_over_budget') {
            $purged = true;
            app(MessageService::class)->purge(Message::query()->findOrFail($source->id->value));
        }
    });
    app(DeliveryRelay::class)->processSpace(F::space(), 100);
    expect($purged)->toBeTrue()->and($wire->calls)->toBe(0)
        ->and(Message::query()->whereKey($source->id->value)->exists())->toBeFalse();
});

it('erases settled webhook payload copies and suppresses dead work while retaining delivery identities', function (string $state): void {
    Bus::fake([DeliverWebhook::class]);
    WebhookEndpoint::query()->create(['space' => 'default', 'url' => 'https://hooks.example.test/in',
        'events' => ['message.created'], 'signing_secret' => 'component-fixture-secret']);
    $source = F::send(body: 'WEBHOOK-PURGE-PRIVATE')->message;
    $delivery = WebhookDelivery::query()->sole();
    $delivery->update(['status' => $state, 'last_error' => 'DIAGNOSTIC-PRIVATE']);
    app(MessageService::class)->purge(Message::query()->findOrFail($source->id->value));
    $after = $delivery->fresh();
    expect($after->payload)->toBe([])->and($after->last_error)->toBeNull()->and($after->event_id)->toBe($delivery->event_id)
        ->and($after->destination_revision)->toBe($delivery->destination_revision)
        ->and($after->status)->toBe($state === 'delivered' ? 'delivered' : 'suppressed');
})->with(['delivered', 'dead', 'suppressed']);

it('purges without locking an unrelated webhook on an independent PostgreSQL backend', function (): void {
    TestDatabaseGuard::assertSafeForDestructiveWork(
        TestDatabaseGuard::connectionConfigFromEnvironment());
    Bus::fake([DeliverWebhook::class]);
    WebhookEndpoint::query()->create(['space' => 'default', 'url' => 'https://hooks.example.test/in',
        'events' => ['message.created'], 'signing_secret' => 'component-fixture-secret']);
    $target = F::send()->message;
    $other = F::send()->message;
    WebhookDelivery::query()->update(['status' => 'delivered']);
    $db = app(SpaceTransactions::class)->connection(F::space());
    $directory = sys_get_temp_dir().'/chatom-webhook-purge-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $process = null;

    try {
        $db->beginTransaction();
        WebhookDelivery::query()->where('payload->id', $other->id->value)->lockForUpdate()->sole();
        file_put_contents($directory.'/source.json', json_encode(['message_id' => $target->id->value, 'webhooks_only' => true], JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/AgenToolsChatom/purge-worker.php',
            $directory.'/source.json', $directory.'/start'], getcwd(), timeout: 30);
        $process->start();
        $deadline = microtime(true) + 15;
        do {
            $ready = json_decode(explode("\n", trim($process->getOutput()))[0], true);

            if ($ready['ready'] ?? false) {
                break;
            }

            if (! $process->isRunning()) {
                throw new RuntimeException($process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect($ready['ready'] ?? false)->toBeTrue()
            ->and($ready['pid'])->not->toBe($db->selectOne('select pg_backend_pid() as pid')->pid);
        touch($directory.'/start');
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());
        $db->commit();
        expect(Message::query()->whereKey($target->id->value)->exists())->toBeFalse()
            ->and(Message::query()->whereKey($other->id->value)->exists())->toBeTrue()
            ->and(WebhookDelivery::query()->where('payload->id', $other->id->value)->value('status'))->toBe('delivered');
    } finally {
        if ($db->transactionLevel() > 0) {
            $db->rollBack();
        }

        if ($process?->isRunning()) {
            $process->stop(0);
        }
        foreach (glob($directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($directory);
    }
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::SQLITE_SKIP_REASON);
