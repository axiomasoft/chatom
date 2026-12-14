<?php

declare(strict_types=1);

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeAccess;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Bridge\UnavailableBridge;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Platform\PostgresAssistantDirectory;
use AgenTools\Chatom\Platform\PostgresDeliveryOwner;
use AgenTools\Chatom\Platform\PostgresInbox;
use AgenTools\Chatom\Platform\PostgresSourceInvalidator;
use AgenTools\Chatom\TranscriptNodes;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\TranscriptServiceProvider;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\IntegrityConflict;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\RunStatus;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Claims\ClaimRepository;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;
use AgenToolsPlatform\Postgres\Inbox\IntakeRepository;
use AgenToolsPlatform\Postgres\Inbox\SourceAdmission;
use AgenToolsPlatform\Postgres\Migrator;
use AgenToolsPlatform\Postgres\Payloads\FileEncryptedPayloadStore;
use AgenToolsPlatform\Postgres\Payloads\PayloadDescriptor;
use AgenToolsPlatform\Postgres\Payloads\PayloadHandle;
use AgenToolsPlatform\Postgres\Payloads\PayloadPolicy;
use AgenToolsPlatform\Postgres\Payloads\PayloadRepository;
use AgenToolsPlatform\Postgres\Runtime\RunRepository;
use AgenToolsPlatform\Postgres\Runtime\SessionRepository;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Tests\Fixtures\AgenToolsChatom\HumanProvider;
use Chatom\Tests\Fixtures\AgenToolsChatom\OwnerContractsDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\PlatformIntakeFixture;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Fixtures/AgenToolsChatom/ContractDoubles.php';
pest()->group('committed-baseline');

beforeEach(function (): void {
    if (! class_exists(DeliveryRepository::class) || getenv('DB_CONNECTION') !== 'pgsql') {
        test()->markTestSkipped('Requires installed owner delivery candidate and isolated PostgreSQL.');
    }
    require_once __DIR__.'/../../Fixtures/AgenToolsChatom/PlatformIntakeFixture.php';
    $this->platform = new PlatformIntakeFixture(PlatformIntakeFixture::connect(), 'ai_'.bin2hex(random_bytes(12)));
    $this->platform->pdo->exec('create schema "'.$this->platform->schema.'"');
    (new Migrator($this->platform->pdo, $this->platform->schema))->migrate();
    $this->platform->bind();
    app()->instance('chatom.plugins', [...Plugins::registered(app()), TranscriptPlugin::class]);
    app()->register(TranscriptServiceProvider::class);
    app()->instance(IncomingSelection::class, new class implements IncomingSelection
    {
        public function targets(SpaceId $origin, MessageSnapshot $message): array
        {
            return [new IncomingTarget(OwnerContractsDouble::ASSISTANT, 'policy-v1')];
        }
    });
    ChatomConfig::override(['chatom.actors.providers' => [HumanProvider::class, AssistantProvider::class], 'chatom.drivers.broadcast' => 'null']);
    app()->instance(TenantContext::class, new class implements TenantContext
    {
        public function current(): ?TenantKey
        {
            return TenantKey::from('tenant-a');
        }
    });
    $host = $this->platform;
    app()->instance(AssistantDirectory::class, new PostgresAssistantDirectory(
        new SessionRepository($host->environment), app(TenantContext::class),
        static fn (): ExecutionContext => $host->context()));
    app()->instance(IncomingInbox::class, new UnavailableBridge);
    \Chatom\Tests\Fixtures\AgenToolsChatom\migrateLifecycleForTests();
    $this->human = ActorRef::of('user', '00000000-0000-4000-8000-000000000001');
    $this->assistant = ActorRef::of('agentools', OwnerContractsDouble::ASSISTANT);
    $this->channel = Channel::query()->create(['type' => 'team', 'created_by_type' => 'user', 'created_by_id' => $this->human->id]);
    foreach ([$this->human, $this->assistant] as $actor) {
        ChannelMember::query()->create(['channel_id' => $this->channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id,
            'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);
    }
    app(AgentRouteGuard::class)->assign(OwnerContractsDouble::ASSISTANT, $this->channel->getKey(), AgentRouteGuard::ROUTE_OUTBOX, SpaceId::from('default'));
    app(Messages::class)->send(SendMessage::text(ChannelId::from($this->channel->getKey()), $this->human, 'REAL-OWNER-INPUT'));
    $rows = app(DeliveryLeases::class)->rows(SpaceId::from('default'))->where('consumer_key', IncomingConsumer::KEY);
    $this->input = IncomingInput::fromArray(json_decode($rows->value('payload'), true, flags: JSON_THROW_ON_ERROR));
    $input = $this->input;
    $sourceValue = 'chatom:source:'.BridgeKeys::hash(['space' => $input->space->value, 'source' => $input->source->toArray()]);
    $sourceAccess = static function (ExecutionContext $context, Ref $source, string $operation) use ($input, $sourceValue): void {
        if ($source->value !== $sourceValue || $context->identity->tenant->value !== $input->tenant) {
            throw new RuntimeException('SOURCE_SCOPE_REJECTED');
        }

        if ($operation !== 'close') {
            app(BridgeAccess::class)->assertSource($input->tenant, $input->origin, $input->space,
                $input->target->assistant, $input->source, $input->revision);
        }
    };
    $this->sourceAccess = $sourceAccess;
    $this->deliveries = new DeliveryRepository($this->platform->environment, $sourceAccess);
    $binding = $this->platform->prepare($input);
    $this->deliveries->bindInput($binding->execution, $binding->payload->inputRef,
        new Ref($binding->execution->identity->tenant, $sourceValue), $input->revision);
    $this->fencedInbox = new PostgresInbox(
        new IntakeRepository($this->platform->environment, new SourceAdmission),
        $this->platform->hasher, $this->platform->prepare(...));
    app()->instance(IncomingInbox::class, $this->fencedInbox);
    $rows->where('status', 'pending')->update(['available_at' => '2000-01-01 00:00:00']);
    $this->artisan('chatom:relay', ['--expect-tenant' => 'tenant-a', '--limit' => 100])->assertExitCode(0);
    $accepted = $this->fencedInbox->accept($this->input);
    $identity = ResponseIdentity::fromArray(['assistant_ref' => OwnerContractsDouble::ASSISTANT, 'session_ref' => 'session',
        'turn_ref' => $accepted->turnRef, 'response_version' => 1, 'state' => 'final', 'supersedes' => null]);
    $document = new MessageDocument(1, [...MessageDocument::fromPlainText('REAL-OWNER-VISIBLE-RESPONSE')->content, TranscriptNodes::response($identity, 'response')]);
    $this->intent = new DeliveryIntent('tenant-a', SpaceId::from('default'), ChannelId::from($this->channel->getKey()),
        'response-1', $identity, $document, $this->input, 'policy-v1');
    $this->payloadDirectory = sys_get_temp_dir().'/chatom-owner-data-'.bin2hex(random_bytes(12));
    mkdir($this->payloadDirectory, 0700);
    $key = sodium_crypto_secretbox_keygen();
    $this->keyFile = $this->payloadDirectory.'/test-key';
    file_put_contents($this->keyFile, $key);
    chmod($this->keyFile, 0600);
    $this->store = new FileEncryptedPayloadStore($this->payloadDirectory, static fn (Ref $ref): string => $key);
    $host = $this->platform;
    $this->deliveryContext = ExecutionContext::fromHost($host, $host->context()->session, 'chatom.delivery',
        new Correlation('delivery-test', 'delivery-request'));
    $deliveryContext = $this->deliveryContext;
    $policy = new class($host) implements PayloadPolicy
    {
        public function __construct(private PlatformIntakeFixture $host) {}

        public function authorize(ExecutionContext $context, PayloadDescriptor $payload, string $operation): Ref
        {
            $this->host->authorize($context->session, $context->purpose);
            $payload->ref->tenant->assertSame($context->identity->tenant);

            if ($payload->classification !== 'visible-response' || $payload->purpose !== 'chatom.delivery') {
                throw new RuntimeException('PAYLOAD_POLICY_REJECTED');
            }

            return new Ref($context->identity->tenant, 'host:payload-decision');
        }
    };
    $this->payloads = new PayloadRepository($this->platform->environment, $policy, $this->store);
    $this->owner = new PostgresDeliveryOwner($this->deliveries, $this->payloads, $this->store,
        new SessionRepository($this->platform->environment), $this->platform->hasher,
        static fn (ResponseIdentity $identity): ExecutionContext => $deliveryContext);
    app()->instance(OwnerDeliveryGate::class, $this->owner);
    app()->instance(ResponseAuthority::class, $this->owner);
    $proposal = $this->owner->submission($this->intent, $this->deliveryContext);
    $this->handle = new PayloadHandle($proposal->payload, new Ref($proposal->payload->tenant, 'encrypted:response-1'),
        new Ref($proposal->payload->tenant, 'key:response-1'));
    $this->expiry = new UtcInstant(gmdate('Y-m-d\TH:i:s\Z', time() + 3600));
});

afterEach(function (): void {
    if (isset($this->platform)) {
        $this->platform->pdo->exec('drop schema "'.$this->platform->schema.'" cascade');
    }

    if (isset($this->payloadDirectory)) {
        foreach (glob($this->payloadDirectory.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->payloadDirectory);
    }
});

it('persists encrypted response and immutable intent before actual Chatom delivery', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $context = $this->deliveryContext;
    expect($this->platform->count('responses'))->toBe(1)->and($this->platform->count('delivery_intents'))->toBe(1)
        ->and($this->deliveries->pending($context))->toBe([$this->intent->key()]);
    foreach (glob($this->payloadDirectory.'/*') as $file) {
        expect(file_get_contents($file))->not->toContain('REAL-OWNER-VISIBLE-RESPONSE');
    }
    $claim = $this->deliveries->claim($context, $this->intent->key());
    $this->owner->deliver($context, $claim, app(OutgoingDelivery::class));
    $status = $this->deliveries->status($context, $this->intent->key());
    expect($status['state'])->toBe('delivered')->and($status['receipt'])->toStartWith('chatom:message:')
        ->and(Message::query()->where('sender_type', 'agentools')->count())->toBe(1);
});

it('rechecks a prepared delivery fence under SQL locks without repeating host IO', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $context = $this->deliveryContext;
    $claim = $this->deliveries->claim($context, $this->intent->key());
    $check = $this->owner->prepareCommit($this->intent, $claim->token());
    // The fixture's host rejects IO while this actual owner connection is in a transaction.
    $this->platform->pdo->beginTransaction();

    try {
        $check();
        expect($this->platform->pdo->inTransaction())->toBeTrue();
    } finally {
        $this->platform->pdo->rollBack();
    }
    $this->deliveries->cancel($context, $this->intent->key());
    expect($check)->toThrow(ContractViolation::class);
    expect(Message::query()->where('sender_type', 'agentools')->count())->toBe(0);
});

it('rejects a forged assistant reusing another instance session and turn before persistence', function (): void {
    $input = $this->input->toArray();
    $input['assistant'] = 'another-instance';
    $response = $this->intent->response->toArray();
    $response['assistant_ref'] = 'another-instance';
    $identity = ResponseIdentity::fromArray($response);
    $intent = new DeliveryIntent($this->intent->tenant, $this->intent->space, $this->intent->destination,
        $this->intent->responseRef, $identity, new MessageDocument(1, [TranscriptNodes::response($identity, 'response')]),
        IncomingInput::fromArray($input), 'policy-v1');
    expect(fn () => $this->owner->persist($intent, $this->handle, $this->expiry))
        ->toThrow(BridgeFailure::class, 'OWNER_INPUT_BINDING_INVALID');
    expect($this->platform->count('responses'))->toBe(0)->and($this->platform->count('payload_refs'))->toBe(0)
        ->and($this->platform->count('delivery_intents'))->toBe(0);
    expect($this->owner->permits($intent->space, $intent->destination, ActorRef::of('agentools', 'another-instance'),
        $identity, $intent->content))->toBeFalse();
});

it('keeps request identity on replay and rejects changed output without overwrite', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $changed = new DeliveryIntent($this->intent->tenant, $this->intent->space, $this->intent->destination, $this->intent->responseRef,
        $this->intent->response, MessageDocument::fromPlainText('changed'), $this->input, 'policy-v1');
    expect(fn () => $this->owner->persist($changed, $this->handle, $this->expiry))->toThrow(IntegrityConflict::class);
    expect($this->platform->count('responses'))->toBe(1)->and($this->platform->count('delivery_intents'))->toBe(1);
});

it('stores unknown after a lost destination acknowledgement and reconciles by strict replay', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $context = $this->deliveryContext;
    $claim = $this->deliveries->claim($context, $this->intent->key());
    // Commit destination, then lose the acknowledgement at the owner boundary.
    app(OutgoingDelivery::class)->deliver($this->intent, $claim->token());
    $this->deliveries->settle($context, $claim, 'unknown');
    expect($this->deliveries->status($context, $this->intent->key())['state'])->toBe('unknown');
    $retry = $this->deliveries->claim($context, $this->intent->key());
    $this->owner->deliver($context, $retry, app(OutgoingDelivery::class));
    expect($this->deliveries->status($context, $this->intent->key())['state'])->toBe('delivered')
        ->and(Message::query()->where('sender_type', 'agentools')->count())->toBe(1)
        ->and($this->platform->count('responses'))->toBe(1);
});

it('rejects stale claim fences and source closure preserves possible destination facts', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $context = $this->deliveryContext;
    $claim = $this->deliveries->claim($context, $this->intent->key());
    app(OutgoingDelivery::class)->deliver($this->intent, $claim->token());
    $this->deliveries->closeSource($context, $claim->submission->source, 2);
    expect(fn () => $this->owner->assertCurrent($this->intent, $claim->token()))->toThrow(BridgeFailure::class);
    expect($this->deliveries->status($context, $this->intent->key()))->toMatchArray(['state' => 'unknown', 'cancelled' => true]);
    expect(fn () => $this->deliveries->openSource($context, $claim->submission->source, 1))->toThrow(ContractViolation::class);
    expect(Message::query()->where('sender_type', 'agentools')->count())->toBe(1);
});

it('retains delivered receipt evidence across cancellation and duplicate settlement', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $context = $this->deliveryContext;
    $claim = $this->deliveries->claim($context, $this->intent->key());
    $this->owner->deliver($context, $claim, app(OutgoingDelivery::class));
    $before = $this->deliveries->status($context, $this->intent->key());
    $ref = new Ref($context->session->tenant, $before['receipt']);
    $this->deliveries->settle($context, $claim, 'success', $ref);
    $this->deliveries->cancel($context, $this->intent->key());
    expect($this->deliveries->status($context, $this->intent->key()))->toMatchArray(['state' => 'delivered', 'cancelled' => true, 'receipt' => $before['receipt']]);
    expect($this->platform->count('delivery_receipts'))->toBe(1);
});

it('recovers stored work on a fresh owner connection and fences expired claims', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $context = $this->deliveryContext;
    $old = $this->deliveries->claim($context, $this->intent->key(), 30);
    $fresh = new PlatformIntakeFixture(PlatformIntakeFixture::connect(), $this->platform->schema);
    $repository = new DeliveryRepository($fresh->environment, $this->sourceAccess);
    $deadline = hrtime(true) + 5_000_000_000;
    do {
        $expired = $this->platform->pdo->query('select lease_until<=clock_timestamp() from "'.$this->platform->schema.'".delivery_controls')->fetchColumn();

        if ($expired === true) {
            break;
        }
        $this->platform->pdo->query('select pg_sleep(0.01)');
    } while (hrtime(true) < $deadline);
    expect($expired)->toBeTrue()->and($repository->pending($context))->toBe([$this->intent->key()]);
    $next = $repository->claim($context, $this->intent->key());
    expect($next->epoch)->toBeGreaterThan($old->epoch);
    expect(fn () => $this->owner->assertCurrent($this->intent, $old->token()))->toThrow(BridgeFailure::class);
    expect(fn () => $this->deliveries->settle($context, $old, 'unknown'))->toThrow(ContractViolation::class);
    $this->owner->deliver($context, $next, app(OutgoingDelivery::class));
    expect($repository->status($context, $this->intent->key())['state'])->toBe('delivered');
});

it('expires temporary owner bytes through the real policy and preserves delivered receipts', function (): void {
    $expiry = new UtcInstant(gmdate('Y-m-d\\TH:i:s\\Z', time() + 2));
    $this->owner->persist($this->intent, $this->handle, $expiry);
    $context = $this->deliveryContext;
    $claim = $this->deliveries->claim($context, $this->intent->key());
    $this->owner->deliver($context, $claim, app(OutgoingDelivery::class));
    $before = $this->deliveries->status($context, $this->intent->key());
    $statement = $this->platform->pdo->prepare('select clock_timestamp()>=CAST(:expiry AS timestamptz)');
    $deadline = hrtime(true) + 5_000_000_000;
    do {
        $statement->execute(['expiry' => $expiry->value]);
        $expired = $statement->fetchColumn();

        if ($expired === true) {
            break;
        }
        $this->platform->pdo->query('select pg_sleep(0.01)');
    } while (hrtime(true) < $deadline);
    expect($expired)->toBeTrue();
    $this->payloads->purge($context, $this->handle->slot);
    $this->payloads->purge($context, $this->handle->slot);
    expect($this->payloads->status($context, $this->handle->slot))->toBe('purged')
        ->and($this->deliveries->status($context, $this->intent->key()))->toBe($before);
    expect(fn () => $this->store->read($context, $this->handle))->toThrow(ContractViolation::class);
    expect(fn () => $this->owner->persist($this->intent, $this->handle, $expiry))->toThrow(BridgeFailure::class, 'OWNER_PAYLOAD_UNAVAILABLE');
});

it('commits native source invalidation into real owner admission and worker fences', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $binding = $this->platform->prepare($this->input);
    $proposal = $this->owner->submission($this->intent, $this->deliveryContext);
    $claims = new ClaimRepository($this->platform->environment);
    $worker = $claims->claim($binding->execution, $binding->snapshot, $proposal->run, 0);
    expect($worker)->not->toBeNull();
    $context = $this->deliveryContext;
    $invalidator = new PostgresSourceInvalidator($this->deliveries,
        static fn (SourceInvalidation $intent): ExecutionContext => $context);
    app()->instance(SourceInvalidator::class, $invalidator);
    app(Messages::class)->edit(new EditMessage(MessageId::from($this->input->source->id),
        $this->human, MessageDocument::fromPlainText('EDITED-SOURCE'), $this->input->revision, SpaceId::from('default')));
    $this->artisan('chatom:relay', ['--expect-tenant' => 'tenant-a', '--limit' => 100])->assertExitCode(0);
    $rows = app(DeliveryLeases::class)->rows(SpaceId::from('default'))->where('consumer_key', SourceLifecycle::DELIVERY)->get();
    $source = null;
    foreach ($rows as $row) {
        $intent = SourceInvalidation::fromArray(json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));

        if ($intent->dependency === 'source') {
            $source = $intent;
            expect($row->status)->toBe('succeeded');
        } else {
            expect($row->status)->toBe('pending'); // No false ACK for unavailable derived owners.
        }
    }
    expect($source)->not->toBeNull();
    expect($this->platform->count('source_invalidation_receipts'))->toBe(1);
    $invalidator->invalidate($source);
    expect($this->platform->count('source_invalidation_receipts'))->toBe(1);
    expect($this->deliveries->status($context, $this->intent->key())['state'])->toBe('cancelled');
    expect(fn () => $this->fencedInbox->accept($this->input))->toThrow(BridgeFailure::class, 'SOURCE_SUPERSEDED');
    expect(fn () => $claims->checkpoint($binding->execution, $binding->snapshot, $worker,
        RunStatus::Preparing, []))->toThrow(ContractViolation::class);
    expect((new RunRepository($this->platform->environment))->get($binding->execution, $proposal->run)->status)
        // The current owner retains a claimed Run as cancelling until its possible work is resolved.
        ->toBe(RunStatus::Cancelling);
    expect($this->platform->count('turns'))->toBe(1);
});

it('recovers encrypted response in an independent process and resumes after that process dies', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $worker = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/AgenToolsChatom/owner-response-worker.php',
        (string) getenv('CHATOM_PLATFORM_BOOTSTRAP'), $this->platform->schema, $this->intent->key(), $this->payloadDirectory, $this->keyFile]);
    $worker->run();
    expect($worker->getExitCode())->toBe(73, $worker->getErrorOutput());
    $recovered = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($recovered['payload_hash'])->toBe($this->intent->hash())->and($recovered['key'])->toBe($this->intent->key());
    expect($recovered['pid'])->not->toBe($this->platform->pdo->query('select pg_backend_pid()')->fetchColumn());
    $deadline = hrtime(true) + 5_000_000_000;
    do {
        $expired = $this->platform->pdo->query('select lease_until<=clock_timestamp() from "'.$this->platform->schema.'".delivery_controls')->fetchColumn();

        if ($expired === true) {
            break;
        }
        $this->platform->pdo->query('select pg_sleep(0.01)');
    } while (hrtime(true) < $deadline);
    expect($expired)->toBeTrue();
    $context = $this->deliveryContext;
    $retry = $this->deliveries->claim($context, $this->intent->key());
    expect($retry->epoch)->toBeGreaterThan($recovered['epoch']);
    $this->owner->deliver($context, $retry, app(OutgoingDelivery::class));
    expect($this->deliveries->status($context, $this->intent->key())['state'])->toBe('delivered')
        ->and($this->platform->count('responses'))->toBe(1)->and(Message::query()->where('sender_type', 'agentools')->count())->toBe(1);
});

it('makes physical encrypted-store purge idempotent and prevents same-handle resurrection', function (): void {
    $this->owner->persist($this->intent, $this->handle, $this->expiry);
    $context = $this->deliveryContext;
    $this->store->purge($context, $this->handle, 'cleanup:1');
    $this->store->purge($context, $this->handle, 'cleanup:1');
    expect(fn () => $this->store->read($context, $this->handle))->toThrow(ContractViolation::class);
    expect(fn () => $this->store->put($context, $this->handle, 'new bytes'))->toThrow(IntegrityConflict::class);
});
