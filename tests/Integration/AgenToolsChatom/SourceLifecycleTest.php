<?php

declare(strict_types=1);

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\ResponseBinding;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Lifecycle\InvalidationDelivery;
use AgenTools\Chatom\Lifecycle\LifecyclePurge;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Lifecycle\UnavailableInvalidator;
use AgenTools\Chatom\TranscriptNodes;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\TranscriptServiceProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\AgenToolsChatom\BridgeOwnerContractDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\ExternalLifecycleContractDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\HumanProvider;
use Chatom\Tests\Fixtures\AgenToolsChatom\LifecyclePolicyFixture;
use Chatom\Tests\Fixtures\AgenToolsChatom\OwnerContractsDouble;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Fixtures/AgenToolsChatom/BridgeContractDoubles.php';
require_once __DIR__.'/../../Fixtures/AgenToolsChatom/ExternalLifecycleContractDouble.php';
require_once __DIR__.'/../../Fixtures/AgenToolsChatom/LifecyclePolicyFixture.php';
pest()->group('committed-baseline');

beforeEach(function (): void {
    // Testbench already booted core: declare the candidate, then rebuild with ChatomConfig below.
    LifecyclePolicyFixture::$hold = false;
    LifecyclePolicyFixture::$cleanupCalls = 0;
    app()->instance('chatom.plugins', [...Plugins::registered(app()), TranscriptPlugin::class, LifecyclePolicyFixture::class]);
    app()->register(TranscriptServiceProvider::class);
    $this->lifecycleOwner = new ExternalLifecycleContractDouble;
    app()->instance(SourceInvalidator::class, $this->lifecycleOwner);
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

function i4Space(): SpaceId
{
    return SpaceId::from('default');
}
function i4Channel(): ChannelId
{
    return ChannelId::from(test()->channel->getKey());
}
function i4Rows(): Builder
{
    return app(DeliveryLeases::class)->rows(i4Space())->where('consumer_key', IncomingConsumer::KEY);
}
function i4Send(string $body = 'INPUT-PRIVATE-SENTINEL'): MessageView
{
    return app(Messages::class)->send(SendMessage::text(i4Channel(), test()->human, $body))->message;
}
function i4Input(): IncomingInput
{
    return IncomingInput::fromArray(json_decode(i4Rows()->value('payload'), true, flags: JSON_THROW_ON_ERROR));
}
function i4Due(): void
{
    i4Rows()->where('status', 'pending')->update(['available_at' => '2000-01-01 00:00:00']);
}
function i4Relay(): void
{
    test()->artisan('chatom:relay', ['--central' => true, '--limit' => 100])->assertSuccessful();
}
function i4Intent(?IncomingInput $input = null, string $body = 'Persisted visible response', int $version = 1, ?string $previous = null, string $state = 'final'): DeliveryIntent
{
    $input ??= i4Input();
    $response = ResponseIdentity::fromArray(['assistant_ref' => OwnerContractsDouble::ASSISTANT, 'session_ref' => 'session-private',
        'turn_ref' => 'turn-1', 'response_version' => $version, 'state' => $state,
        'supersedes' => $previous === null ? null : ['owner' => 'chatom', 'id' => $previous, 'channel_id' => i4Channel()->value]]);
    $content = new MessageDocument(1, [...MessageDocument::fromPlainText($body)->content, TranscriptNodes::response($response, 'response')]);
    $intent = new DeliveryIntent(null, i4Space(), i4Channel(), 'response-'.$version, $response, $content, $input, 'policy-v1');
    test()->owners->attest(i4Space(), i4Channel(), test()->assistant, $response, $content);

    return $intent;
}
function i4StageEvent(string $family, string $event, string $message, int $revision): void
{
    app(OutboxWriter::class)->stage(app(SpaceDefinitions::class)->get(i4Space()), $family, $event,
        ['id' => $message, 'channel_id' => i4Channel()->value, '__resource_revision' => $revision], i4Channel()->value);
}

function i4Invalidations(): Builder
{
    return app(DeliveryLeases::class)->rows(i4Space())->where('consumer_key', SourceLifecycle::DELIVERY);
}
function i4Mutate(string $kind, MessageView $message): void
{
    match ($kind) {
        'edit' => app(Messages::class)->edit(new EditMessage($message->id, test()->human, MessageDocument::fromPlainText('REVISED-PRIVATE'), $message->revision)),
        'delete' => app(Messages::class)->delete(new DeleteMessage($message->id, test()->human, DeleteScope::Everyone, $message->revision)),
        'purge' => app(MessageService::class)->purge(Message::query()->findOrFail($message->id->value)),
    };
}

it('closes source changes before claim after claim and after owner response persist', function (string $mutation, string $phase): void {
    $message = i4Send();
    $input = i4Input();
    $intent = i4Intent($input);
    $claim = null;

    if ($phase === 'claimed') {
        $claim = app(DeliveryLeases::class)->claim(i4Space())[0];
    } elseif ($phase === 'response-persisted') {
        i4Relay();
        $this->bridge->generateForTest($intent); // EXTERNAL contract double, not a production response store.
    }
    i4Mutate($mutation, $message);

    if ($claim !== null) {
        app(DeliveryRelay::class)->dispatch($claim);
    }
    i4Relay();
    expect($this->bridge->acceptCalls)->toBe($phase === 'response-persisted' ? 1 : 0)
        ->and(Message::query()->where('sender_type', 'agentools')->count())->toBe(0)
        ->and(app(SourceLifecycle::class)->rows(i4Space())->value('closed'))->toBeTruthy()
        ->and(i4Invalidations()->where('status', 'succeeded')->count())->toBe(8);

    if ($phase === 'response-persisted') {
        expect(fn () => $this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toThrow(BridgeFailure::class, 'SOURCE_SUPERSEDED');
    }
})->with(['edit', 'delete', 'purge'])->with(['before-claim', 'claimed', 'response-persisted']);

it('rolls back source edits watermarks and invalidation staging without external dispatch', function (): void {
    $message = i4Send();
    $connection = app(SpaceTransactions::class)->connection(i4Space());
    $connection->beginTransaction();
    i4Mutate('edit', $message);
    expect(i4Invalidations()->count())->toBe(8)->and($this->lifecycleOwner->calls)->toBe([]);
    $connection->rollBack();
    expect(i4Invalidations()->count())->toBe(0)
        ->and(app(SourceLifecycle::class)->rows(i4Space())->value('closed'))->toBeFalsy()
        ->and(Message::query()->findOrFail($message->id->value)->body)->toBe('INPUT-PRIVATE-SENTINEL');
    i4Relay();
    expect($this->bridge->inputs)->toHaveCount(1);
});

it('recovers commit before dispatch and lost owner ack with durable adapter receipts and native scanner', function (): void {
    $message = i4Send();
    i4Mutate('edit', $message);
    expect($this->lifecycleOwner->calls)->toBe([])->and(i4Invalidations()->where('status', 'pending')->count())->toBe(8);
    $this->lifecycleOwner->loseAck = true;
    i4Relay();
    expect(i4Invalidations()->where('status', 'pending')->count())->toBe(1);
    i4Invalidations()->where('status', 'pending')->update(['available_at' => '2000-01-01 00:00:00']);
    i4Relay();
    expect(i4Invalidations()->where('status', 'succeeded')->count())->toBe(8)
        ->and(app(SourceLifecycle::class)->rows(i4Space(), 'agentools_cleanup_receipts')->count())->toBe(8)
        ->and($this->lifecycleOwner->calls)->toHaveCount(9);
    $stored = json_encode(i4Invalidations()->get()->all());
    expect($stored)->not->toContain('PRIVATE')->not->toContain('body')->not->toContain('document');
});

it('recovers after local receipt commit before native settlement without another external call', function (): void {
    $message = i4Send();
    i4Relay();
    i4Mutate('purge', $message);
    $claim = app(DeliveryLeases::class)->claim(i4Space())[0];
    app(InvalidationDelivery::class)->deliver($claim->record);
    expect($this->lifecycleOwner->calls)->toHaveCount(1);
    $this->lifecycleOwner->unavailable = true;
    // New handler instance reads a real DB receipt after the simulated settlement crash.
    app(InvalidationDelivery::class)->deliver($claim->record);
    expect($this->lifecycleOwner->calls)->toHaveCount(1)
        ->and(app(SourceLifecycle::class)->rows(i4Space(), 'agentools_cleanup_receipts')->count())->toBe(1);
});

it('keeps max watermarks and closed latches under duplicate reordered invalidations and restore', function (): void {
    $message = i4Send();
    i4StageEvent('message.updated', 'revision-9', $message->id->value, 9);
    i4StageEvent('message.updated', 'revision-3', $message->id->value, 3);
    i4StageEvent('message.updated', 'revision-9', $message->id->value, 9);
    i4StageEvent('message.restored', 'restore-1', $message->id->value, 1);
    expect(i4Rows()->count())->toBe(1)->and(i4Invalidations()->count())->toBe(16);
    i4Relay();
    expect($this->bridge->acceptCalls)->toBe(0)
        ->and(app(SourceLifecycle::class)->rows(i4Space())->value('watermark'))->toBe(9);
    foreach ($this->lifecycleOwner->watermarks as $watermark) {
        expect($watermark)->toBe(9); // Explicit EXTERNAL max-watermark double only.
    }
});

it('bounds poison invalidation work and redrives the same refs after source purge', function (): void {
    $message = i4Send();
    i4Mutate('purge', $message);
    $this->lifecycleOwner->atInvalidate = static function ($intent): void {
        if ($intent->dependency === 'summary') {
            throw new RuntimeException('POISON-PRIVATE-SENTINEL');
        }
    };
    $poison = i4Invalidations()->where('payload->dependency', 'summary')->first();
    expect($poison)->not->toBeNull();
    for ($i = 0; $i < 12; $i++) {
        i4Invalidations()->where('status', 'pending')->update(['available_at' => '2000-01-01 00:00:00']);
        i4Relay();
    }
    expect(i4Invalidations()->where('status', 'succeeded')->count())->toBe(7)
        ->and(i4Invalidations()->where('status', 'dead')->count())->toBe(1)
        ->and(json_encode(i4Invalidations()->get()->all()))->not->toContain('POISON-PRIVATE-SENTINEL');
    $this->lifecycleOwner->atInvalidate = null;
    expect(app(DeliveryOperator::class)->redrive(i4Space(), DeliveryId::from($poison->delivery_id), 1, $this->human, 'OWNER_RECOVERED'))->toBeTrue();
    i4Relay();
    $after = i4Invalidations()->where('delivery_id', $poison->delivery_id)->first();
    expect($after->payload)->toBe($poison->payload)->and($after->content_hash)->toBe($poison->content_hash)
        ->and($after->status)->toBe('succeeded')->and(Message::query()->count())->toBe(0);
});

it('does not acknowledge an owner that did not fence its dependency', function (): void {
    $message = i4Send();
    i4Mutate('delete', $message);
    $this->lifecycleOwner->invalidAck = true;
    i4Relay();
    expect(i4Invalidations()->where('status', 'pending')->count())->toBe(8)
        ->and(app(SourceLifecycle::class)->rows(i4Space(), 'agentools_cleanup_receipts')->count())->toBe(0);
});

it('keeps tenant watermarks distinct for identical resource IDs and fences a warm worker switch', function (): void {
    $message = i4Send();
    $source = i4Input()->source;
    $lifecycle = app(SourceLifecycle::class);
    foreach (['tenant-a', 'tenant-b'] as $tenant) {
        $this->tenantContext->tenant = $tenant;
        app(SpaceTransactions::class)->run(i4Space(), fn () => $lifecycle->invalidate(i4Space(), $source, $tenant === 'tenant-a' ? 7 : 2, 'same-event', 'message.updated'));
    }
    expect($lifecycle->rows(i4Space())->count())->toBe(3)
        ->and($lifecycle->sourceKey('tenant-a', i4Space(), $source))->not->toBe($lifecycle->sourceKey('tenant-b', i4Space(), $source));
    $this->tenantContext->tenant = null;
    $claim = app(DeliveryLeases::class)->claim(i4Space())[0];
    $this->tenantContext->tenant = 'tenant-b';
    expect(fn () => app(DeliveryRelay::class)->dispatch($claim))->toThrow(TenantContextMismatchException::class);
    expect($this->lifecycleOwner->calls)->toBe([]);
    $this->tenantContext->tenant = null;
    app(DeliveryRelay::class)->dispatch($claim);
    expect($this->bridge->inputs)->toHaveCount(1);
    expect($this->lifecycleOwner->calls)->toBe([]);
});

it('keeps possible delivery effects when source is purged after a lost acknowledgement', function (): void {
    $message = i4Send();
    $intent = i4Intent();
    $this->bridge->generateForTest($intent);
    $this->bridge->attempt(app(OutgoingDelivery::class), $intent, loseAck: true);
    i4Mutate('purge', $message);
    expect(fn () => $this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toThrow(BridgeFailure::class, 'SOURCE_SUPERSEDED');
    expect($this->bridge->deliveryStates[$intent->key()])->toBe('unknown')->and($this->bridge->generationCalls)->toBe(1)
        ->and(Message::query()->where('sender_type', 'agentools')->count())->toBe(1);
});
it('honors all purge vetoes before local or irreversible cleanup and rolls back cleanup coordination', function (): void {
    $message = i4Send();
    $model = Message::query()->findOrFail($message->id->value);
    LifecyclePolicyFixture::$hold = true;
    expect(fn () => app(MessageService::class)->purge($model))->toThrow(MessageRejectedException::class);
    expect(LifecyclePolicyFixture::$cleanupCalls)->toBe(0)
        ->and(i4Invalidations()->count())->toBe(0)->and(i4Rows()->value('payload'))->toContain('source')
        ->and(Message::query()->findOrFail($message->id->value)->body)->toBe('INPUT-PRIVATE-SENTINEL');
    LifecyclePolicyFixture::$hold = false;
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_starts_with(strtolower($query->sql), 'delete') && str_contains($query->sql, 'chatom_messages')) {
            $fail = false;

            throw new RuntimeException('PURGE_ROLLBACK_FIXTURE');
        }
    });
    expect(fn () => app(MessageService::class)->purge($model))->toThrow(RuntimeException::class, 'PURGE_ROLLBACK_FIXTURE');
    expect(Message::query()->count())->toBe(1)->and(i4Invalidations()->count())->toBe(0)
        ->and(app(SourceLifecycle::class)->rows(i4Space())->value('closed'))->toBeFalsy()
        ->and($this->lifecycleOwner->calls)->toBe([]);
    app(MessageService::class)->purge($model->fresh());
    i4Relay();
    expect(Message::query()->count())->toBe(0)->and(i4Invalidations()->where('status', 'succeeded')->count())->toBe(8);
});

it('does not regenerate or release the delivery key on explicit external expiry before or after lost ack', function (bool $lostAck): void {
    i4Send();
    $intent = i4Intent();
    $this->bridge->generateForTest($intent);

    if ($lostAck) {
        $this->bridge->attempt(app(OutgoingDelivery::class), $intent, loseAck: true);
    }
    $this->bridge->expireForTest($intent->key());
    expect(fn () => $this->bridge->store(i4Intent(body: 'Changed after expiry')))->toThrow(BridgeFailure::class, 'DELIVERY_PAYLOAD_CONFLICT');
    expect($this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toBeNull()
        ->and($this->bridge->deliveryStates[$intent->key()])->toBe($lostAck ? 'unknown' : 'cancelled')
        ->and($this->bridge->intents)->toBe([])->and($this->bridge->generationCalls)->toBe(1)
        ->and(Message::query()->count())->toBe($lostAck ? 2 : 1);
    expect(fn () => app(OutgoingDelivery::class)->deliver($intent, 'fence-1'))->toThrow(BridgeFailure::class, 'OWNER_FENCE_REJECTED');

    // Retained destination receipt still prevents resurrection after authorized purge of a delivered output.
    if ($lostAck) {
        $reply = Message::query()->where('sender_type', 'agentools')->sole();
        app(MessageService::class)->purge($reply);
        expect(fn () => app(Messages::class)->send(new SendMessage($intent->destination, $this->assistant, $intent->content, $intent->space, $intent->key(), replyTo: MessageId::from($intent->input->source->id), contributions: [ResponseBinding::KEY => [new ResponseBinding($intent->response)]])))->toThrow(MessageNotFoundException::class);
        expect(Message::query()->count())->toBe(1);
    }
})->with([false, true]);

it('fences a stale publisher behind a real committed invalidation on independent PostgreSQL sessions', function (string $mutation): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    $message = i4Send();
    $intent = i4Intent();
    $connection = app(SpaceTransactions::class)->connection(i4Space());
    $directory = sys_get_temp_dir().'/chatom-i4-race-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $process = null;

    try {
        $connection->beginTransaction();
        i4Mutate($mutation, $message);
        file_put_contents($directory.'/intent.json', json_encode(['channel' => i4Channel()->value,
            'response' => $intent->response->toArray(), 'content' => $intent->content->toArray(), 'input' => $intent->input->toArray()], JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/AgenToolsChatom/delivery-worker.php',
            $directory.'/intent.json', $directory.'/start'], getcwd(), timeout: 30);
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
        $parent = $connection->selectOne('select pg_backend_pid() as pid')->pid;
        expect($ready['ready'] ?? false)->toBeTrue()->and($ready['pid'])->not->toBe($parent);
        touch($directory.'/start');
        do {
            $waiter = $connection->selectOne("select count(*) as n from pg_stat_activity where pid = ? and wait_event_type = 'Lock'", [$ready['pid']])->n;

            if ((int) $waiter === 1) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect((int) $waiter)->toBe(1);
        $connection->commit();
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $lines = explode("\n", trim($process->getOutput()));
        $result = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
        expect($result['status'])->toBe('DELIVERY_UNKNOWN')
            ->and(Message::query()->where('sender_type', 'agentools')->count())->toBe(0)
            ->and(app(SourceLifecycle::class)->rows(i4Space())->value('closed'))->toBeTruthy();
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        if ($process?->isRunning()) {
            $process->stop(0);
        }
        foreach (glob($directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($directory);
    }
})->with(['edit', 'delete', 'purge'])->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::SQLITE_SKIP_REASON);

it('serializes generic purge with an in-flight edit before enumerating captured content', function (): void {
    $message = i4Send();
    $connection = app(SpaceTransactions::class)->connection(i4Space());
    $directory = sys_get_temp_dir().'/chatom-i4-purge-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $process = null;

    try {
        $connection->beginTransaction();
        i4Mutate('edit', $message);
        file_put_contents($directory.'/source.json', json_encode(['message_id' => $message->id->value], JSON_THROW_ON_ERROR));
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
            ->and($ready['pid'])->not->toBe($connection->selectOne('select pg_backend_pid() as pid')->pid);
        touch($directory.'/start');
        do {
            $waiter = $connection->selectOne("select count(*) as n from pg_stat_activity where pid = ? and wait_event_type = 'Lock'", [$ready['pid']])->n;

            if ((int) $waiter === 1) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect((int) $waiter)->toBe(1);
        $connection->commit();
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $table = app(SpaceDefinitions::class)->get(i4Space())->table('outbox');
        expect(Message::query()->count())->toBe(0)
            ->and(json_encode($connection->table($table)->get()->all()))->not->toContain('REVISED-PRIVATE')->not->toContain('INPUT-PRIVATE-SENTINEL');
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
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

it('rejects a source invalidated at the final destination gate', function (): void {
    $message = i4Send();
    $intent = i4Intent();
    $this->bridge->store($intent);
    $this->bridge->atGate = static function ($proposal, int $calls) use ($message): void {
        if ($calls === 2) {
            i4Mutate('edit', $message);
        }
    };
    expect(fn () => app(OutgoingDelivery::class)->deliver($intent, 'fence-1'))->toThrow(BridgeFailure::class, 'DELIVERY_UNKNOWN');
    expect(Message::query()->where('sender_type', 'agentools')->count())->toBe(0);
});
it('repeats purge cleanup without reopening work or losing durable receipts', function (): void {
    $message = i4Send();
    $snapshot = app(MessageSnapshotReader::class)->find(i4Space(), $message->id);
    i4Mutate('purge', $message);
    i4Relay();
    $receipts = app(SourceLifecycle::class)->rows(i4Space(), 'agentools_cleanup_receipts')->get()->all();
    app(SpaceTransactions::class)->run(i4Space(), fn () => app(LifecyclePurge::class)->purge(i4Space(), $snapshot));
    i4Relay();
    expect(i4Invalidations()->count())->toBe(8)->and($this->lifecycleOwner->calls)->toHaveCount(8)
        ->and(app(SourceLifecycle::class)->rows(i4Space(), 'agentools_cleanup_receipts')->get()->all())->toEqual($receipts)
        ->and(Message::query()->count())->toBe(0);
});

it('preserves delivered evidence after explicit external expiry drops the temporary payload', function (): void {
    i4Send();
    $intent = i4Intent();
    $this->bridge->generateForTest($intent);
    $receipt = $this->bridge->attempt(app(OutgoingDelivery::class), $intent);
    $this->bridge->expireForTest($intent->key());
    expect(fn () => $this->bridge->store(i4Intent(body: 'Changed after expiry')))->toThrow(BridgeFailure::class, 'DELIVERY_PAYLOAD_CONFLICT');
    expect($this->bridge->deliveryStates[$intent->key()])->toBe('delivered')->and($this->bridge->intents)->toBe([])
        ->and($this->bridge->receipts[$intent->key()])->toEqual($receipt)
        ->and($this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toBeNull()
        ->and(Message::query()->count())->toBe(2);
});
it('requires external owner claim response persist and publication to honor the invalidation fence', function (string $phase): void {
    $message = i4Send();
    $input = i4Input();
    i4Relay();
    $this->lifecycleOwner->assertOpenForTest($input, $phase);
    i4Mutate('edit', $message);
    i4Relay();
    expect(fn () => $this->lifecycleOwner->assertOpenForTest($input, $phase))->toThrow(BridgeFailure::class, 'EXTERNAL_SOURCE_CLOSED_'.$phase);
})->with(['CLAIM', 'HYDRATE', 'RESPONSE_PERSIST', 'PUBLISH']);

it('fails closed on imported pre-lifecycle work without a captured source watermark', function (): void {
    i4Send();
    $intent = i4Intent();
    $this->bridge->store($intent);
    app(SourceLifecycle::class)->rows(i4Space())->delete(); // Explicit upgrade/import fixture.
    expect(fn () => app(OutgoingDelivery::class)->deliver($intent, 'fence-1'))->toThrow(BridgeFailure::class, 'SOURCE_SUPERSEDED');
    i4Relay();
    expect($this->bridge->inputs)->toBe([])->and(Message::query()->where('sender_type', 'agentools')->count())->toBe(0);
});

it('retains delivered owner evidence when a purged source forbids further writes', function (): void {
    $source = i4Send();
    $intent = i4Intent();
    $this->bridge->generateForTest($intent);
    $receipt = $this->bridge->attempt(app(OutgoingDelivery::class), $intent);
    i4Mutate('purge', $source);
    expect(fn () => $this->bridge->attempt(app(OutgoingDelivery::class), $intent))->toThrow(BridgeFailure::class, 'SOURCE_SUPERSEDED');
    expect($this->bridge->deliveryStates[$intent->key()])->toBe('delivered')
        ->and($this->bridge->receipts[$intent->key()])->toEqual($receipt)
        ->and(Message::query()->where('sender_type', 'agentools')->count())->toBe(1);
});

it('rejects a warm tenant switch after external cleanup ack before persisting an adapter receipt', function (): void {
    $source = i4Send();
    i4Relay();
    i4Mutate('edit', $source);
    $claim = app(DeliveryLeases::class)->claim(i4Space())[0];
    $this->lifecycleOwner->atInvalidate = function (): void {
        $this->tenantContext->tenant = 'another-tenant';
    };
    expect(fn () => app(DeliveryRelay::class)->dispatch($claim))->toThrow(TenantContextMismatchException::class);
    $this->tenantContext->tenant = null;
    expect(app(SourceLifecycle::class)->rows(i4Space(), 'agentools_cleanup_receipts')->count())->toBe(0);
    $this->lifecycleOwner->atInvalidate = null;
    app(DeliveryRelay::class)->dispatch($claim);
    expect(app(SourceLifecycle::class)->rows(i4Space(), 'agentools_cleanup_receipts')->count())->toBe(1);
});

it('does not retain source text behind unavailable invalidation work during native pruning', function (): void {
    $this->bridge->targets = [];
    app()->instance(SourceInvalidator::class, new UnavailableInvalidator);
    $source = i4Send();
    app(Messages::class)->edit(new EditMessage($source->id, $this->human, MessageDocument::fromPlainText('PRUNE-PRIVATE-SENTINEL'), 1));
    $outbox = app(SpaceTransactions::class)->connection(i4Space())->table(app(SpaceDefinitions::class)->get(i4Space())->table('outbox'));
    expect(json_encode((clone $outbox)->get()->all()))->toContain('PRUNE-PRIVATE-SENTINEL');
    i4Relay();
    expect(i4Invalidations()->count())->toBe(8);
    $outbox->update(['created_at' => '2000-01-01 00:00:00']);
    $this->artisan('chatom:prune', ['--days' => 1])->assertSuccessful();
    expect(json_encode((clone $outbox)->get()->all()))->not->toContain('PRUNE-PRIVATE-SENTINEL');
    expect(i4Invalidations()->where('status', 'pending')->count())->toBe(8);
});

it('settles legacy invalidations still bound to their original source event without rekeying', function (): void {
    $source = i4Send();
    app(Messages::class)->edit(new EditMessage($source->id, $this->human, MessageDocument::fromPlainText('Edited'), 1));
    $rows = i4Invalidations()->get();
    // Build valid pre-review native records through DeliveryWriter, including its source-bound content hash.
    app(SpaceTransactions::class)->run(i4Space(), function () use ($rows): void {
        i4Invalidations()->delete();
        foreach ($rows as $row) {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            app(DeliveryWriter::class)->stage(i4Space(), DeliverySource::event($payload['event_id']),
                SourceLifecycle::DELIVERY, $row->destination_key, $payload);
        }
    });
    $hashes = i4Invalidations()->orderBy('delivery_id')->pluck('content_hash', 'delivery_id')->all();
    i4Relay();
    expect(i4Invalidations()->where('status', 'succeeded')->count())->toBe(8)
        ->and(i4Invalidations()->orderBy('delivery_id')->pluck('content_hash', 'delivery_id')->all())->toBe($hashes);
});
