<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Internal\Compatibility\LegacyHostAgentAdapter;
use Chatom\Agents\Internal\Services\AgentDelivery;
use Chatom\Agents\Internal\Services\InvocationPayload;
use Chatom\Agents\Internal\Services\TransactionalAgentReply;
use Chatom\Agents\Testing\AgentJobs;
use Chatom\Audit\Internal\AuditDelivery;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Outbox\AgentFixture as F;
use Chatom\Tests\Support\Outbox\AgentFixturePlugin;
use Chatom\Tests\Support\Outbox\LegacyAgentHandler;
use ChatomTooling\Quality\LegacyHostDeprecatedScope;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('records selected invocation before commit and recovers a lost wake with the existing identity', function (): void {
    $db = app(SpaceTransactions::class)->connection(F::space());
    $channel = F::channel();
    $db->beginTransaction();
    $sent = F::send($channel);
    $row = F::rows()->sole();
    $invocation = InvocationPayload::decode(json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
    $legacy = new AgentTrigger($invocation->space, $invocation->channel, $sent->message, $invocation->agent)->withInvocation('matrix');
    $staged = ['invocation_key_matches_legacy' => $invocation->invocationKey === $legacy->invocationKey(), 'handler_version' => $invocation->handlerVersion,
        'content_matches_sent' => CanonicalJson::of($invocation->message->content->toArray()) === CanonicalJson::of($sent->message->content->toArray()),
        'destination_matches_legacy_key' => $row->destination_key === 'matrixbot:'.$legacy->invocationKey(), 'status' => $row->status,
        'leaked_internal_fields' => array_values(array_filter(['contributions', 'extra_data', 'credentials'], static fn (string $needle): bool => str_contains($row->payload, $needle))),
        'invocations' => F::$invocations];
    expect($invocation->invocationKey)->toBe($legacy->invocationKey())
        ->and($invocation->handlerVersion)->toBe(1)->and($invocation->message->content->toArray())->toBeSameJson($sent->message->content->toArray())
        ->and($row->destination_key)->toBe('matrixbot:'.$legacy->invocationKey())->and($row->status)->toBe('pending')
        ->and($row->payload)->not->toContain('contributions', 'extra_data', 'credentials')->and(F::$invocations)->toBe([]);
    $db->commit();
    F::$work = function (AgentInvocation $invocation, DurableAgentReply $reply): void {
        $reply->send('answer', MessageDocument::fromPlainText('recovered'));
    };
    app(DeliveryRelay::class)->processSpace(F::space(), 1);
    $recovered = ['invocations' => count(F::$invocations), 'status' => F::rows()->value('status'), 'messages' => Message::query()->count()];
    expect(F::$invocations)->toHaveCount(1)->and(F::rows()->value('status'))->toBe('succeeded')
        ->and(Message::query()->count())->toBe(2);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableAgentInvocationTest.php::records selected invocation before commit and recovers a lost wake with the existing identity', 'outbox-agent-invocation/v1', ['staged' => $staged, 'recovered' => $recovered,
        'outcome' => $recovered['status'] === 'succeeded' ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('rolls back the message event and invocation when local agent staging fails', function (): void {
    $proofObservations = [];
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'outbox_deliveries') && str_starts_with(strtolower($query->sql), 'insert')) {
            $fail = false;

            throw new RuntimeException('agent staging fault');
        }
    });
    expect(ConformanceProofControl::observeException(fn () => F::send(), $proofObservations, 'attempt-1'))->toThrow(RuntimeException::class, 'agent staging fault');
    expect(Message::query()->count())->toBe(0)->and(F::rows()->count())->toBe(0)
        ->and(F::journal('outbox')->count())->toBe(0)->and(F::$invocations)->toBe([]);
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/DurableAgentInvocationTest.php::rolls back the message event and invocation when local agent staging fails', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('rechecks membership visibility and handler identity before invoking a host', function (string $revocation, string $reason): void {
    $sent = F::send();

    if ($revocation === 'member') {
        ChannelMember::query()->where('actor_type', 'matrixbot')->delete();
    } elseif ($revocation === 'hidden') {
        Message::query()->whereKey($sent->message->id->value)->update(['status' => 'hidden']);
    } elseif ($revocation === 'deleted') {
        Message::query()->whereKey($sent->message->id->value)->delete();
    } else {
        F::$key = 'changed';
        ChatomConfig::override([]);
    }
    app(DeliveryRelay::class)->processSpace(F::space(), 1);
    expect(F::$invocations)->toBe([])->and(F::rows()->value('status'))->toBe('cancelled')
        ->and(F::rows()->value('last_error_code'))->toBe($reason)->and(F::journal()->count())->toBe(0);
})->with([
    ['member', 'AGENT_MEMBERSHIP_REVOKED'], ['hidden', 'AGENT_TRIGGER_NOT_VISIBLE'],
    ['deleted', 'AGENT_TRIGGER_NOT_VISIBLE'], ['identity', 'AGENT_HANDLER_IDENTITY_CHANGED'],
]);

it('keeps unselected and legacy handlers outside the required invocation guarantee', function (): void {
    F::$selected = false;
    F::send();
    expect(F::rows()->count())->toBe(0);
    F::$selected = true;
    F::$handler = LegacyAgentHandler::class;
    expect(fn () => ChatomConfig::override([]) ?: F::send())->toThrow(InvalidPluginGraphException::class, 'DURABLE_AGENT_HANDLER_REQUIRED');
    F::$durable = false;
    ChatomConfig::override([]);
    $sent = F::send();
    $job = AgentJobs::make(new AgentTrigger(F::space(), $sent->message->channel, $sent->message,
        ActorRef::of('matrixbot', 'bot'))->withInvocation('matrix'));
    app()->call([$job, 'handle']);
    expect(F::rows()->count())->toBe(0)->and(Message::query()->where('body', 'legacy')->count())->toBe(1);
});

it('binds an immutable snapshot and stable external idempotency key across attempts', function (): void {
    F::send();
    F::$work = static function (AgentInvocation $invocation, DurableAgentReply $reply): void {
        expect(new ReflectionClass($invocation)->isReadOnly())->toBeTrue()
            ->and(serialize(unserialize(serialize($invocation))))->toBe(serialize($invocation));

        if (count(F::$invocations) === 1) {
            throw new RuntimeException('remote response lost');
        }
    };
    F::retry();
    F::retry();
    expect(F::$invocations)->toHaveCount(2)
        ->and(F::$invocations[0]->idempotencyKey)->toBe(F::$invocations[1]->idempotencyKey)
        ->and(F::$invocations[0]->idempotencyKey)->toBe('chatom.agent:'.F::$invocations[0]->invocationKey)
        ->and(F::rows()->value('status'))->toBe('succeeded');
});

it('never runs a captured tenant invocation under another initialized tenant', function (): void {
    $tenant = new class implements TenantContext
    {
        public string $key = 'A';

        public function current(): ?TenantKey
        {
            return TenantKey::from($this->key);
        }
    };
    app()->instance(TenantContext::class, $tenant);
    F::send();
    $tenant->key = 'B';
    app(DeliveryRelay::class)->processSpace(F::space(), 1);
    expect(F::$invocations)->toBe([])->and(F::rows()->value('status'))->toBe('dead')
        ->and(F::rows()->value('last_error_code'))->toBe('DELIVERY_SCOPE_OR_PAYLOAD_INVALID');
});

it('bounds agent execution timeout below its lease and preserves append-only schema upgrade order', function (): void {
    $definition = app(PluginContributions::class)->graph()->deliveries['core.agent'];
    expect($definition->timeoutSeconds)->toBe(60)->and($definition->leaseSeconds - $definition->timeoutSeconds)->toBeGreaterThanOrEqual(10);
    $steps = array_keys(new CoreSchemaComponent()->steps());
    $slots = '2026_10_24_000010_create_agent_reply_slots';
    $changes = '2026_10_24_000011_create_agent_reply_changes';
    $joinPosition = '2026_10_24_000020_add_notification_join_position';
    expect($steps)->toContain('2026_10_24_000001_create_outbox_deliveries', $slots, $changes, $joinPosition)
        ->and(array_search('2026_10_24_000001_create_outbox_deliveries', $steps, true))->toBeLessThan(array_search($slots, $steps, true))
        ->and(array_search($slots, $steps, true))->toBeLessThan(array_search($changes, $steps, true))
        ->and(array_search($changes, $steps, true))->toBeLessThan(array_search($joinPosition, $steps, true));
    $runner = app(SchemaStepRunner::class);
    $schema = app(SpaceTransactions::class)->schema(F::space());
    $runner->down('default', 'core', $changes);
    $runner->down('default', 'core', $slots);
    expect($schema->hasTable('chatom_outbox_deliveries'))->toBeTrue()->and($schema->hasTable('chatom_agent_reply_slots'))->toBeFalse();
    $runner->up('default', 'core', $slots);
    expect($schema->hasTable('chatom_agent_reply_slots'))->toBeTrue()->and($schema->hasTable('chatom_agent_reply_changes'))->toBeFalse();
    // Resume the partial prefix using the same registered step, never a replacement migration ID.
    $runner->up('default', 'core', $changes);
    expect($schema->hasTable('chatom_agent_reply_changes'))->toBeTrue();
    F::send();
    F::$work = static fn (AgentInvocation $i, DurableAgentReply $r) => $r->draft('draft', MessageDocument::fromPlainText('upgraded'));
    F::retry();
    expect(F::journal()->where('state', 'committed')->count())->toBe(1);
});

it('rejects invalid durable handler keys and version declarations with a real compatible handler', function (): void {
    foreach ([['', 1, [1]], ['matrix', 2, [1]], ['matrix', 1, []], ['matrix', 1, [1, 1]]] as [$key, $version, $supported]) {
        F::$key = $key;
        F::$version = $version;
        F::$supported = $supported;
        expect(fn () => new PluginGraphCompiler()->compile([AgentFixturePlugin::class]))
            ->toThrow(InvalidPluginGraphException::class, 'DURABLE_AGENT_DEFINITION_INVALID');
    }
    F::$key = 'matrix';
    F::$version = 1;
    F::$supported = [1];
    expect(new PluginGraphCompiler()->compile([AgentFixturePlugin::class])->agents['matrixbot']->durable)->toBeTrue();
});

it('confines deprecated agent calls to the explicit host bridge and cancels visibility revoked during execution', function (): void {
    require_once dirname(__DIR__, 3).'/scripts/quality/LegacyHostDeprecatedScope.php';
    expect(LegacyHostDeprecatedScope::allows(LegacyHostAgentAdapter::class))->toBeTrue()
        ->and(LegacyHostDeprecatedScope::allows(AgentDelivery::class))->toBeFalse()
        ->and(LegacyHostDeprecatedScope::allows(TransactionalAgentReply::class))->toBeFalse();
    $sent = F::send();
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use ($sent): void {
        Message::query()->whereKey($sent->message->id->value)->update(['status' => 'hidden']);
        $r->send('answer', MessageDocument::fromPlainText('must remain private'));
    };
    F::retry();
    expect(F::rows()->value('status'))->toBe('cancelled')->and(F::rows()->value('last_error_code'))->toBe('AGENT_TRIGGER_NOT_VISIBLE')
        ->and(Message::query()->count())->toBe(1)->and(F::journal()->count())->toBe(0);
});

it('keeps private agent claim injection out of unrelated delivery constructors', function (): void {
    $id = app(SpaceTransactions::class)->run(F::space(), fn () => app(DeliveryWriter::class)->stage(
        F::space(), DeliverySource::event('host-constructor-probe'), 'core.audit', 'probe',
        ['version' => 1, 'destination_revision' => '1', 'audience_policy' => 'test'],
    ));
    $handler = new class implements DeliveryHandler
    {
        public function __construct(public string $claim = 'host-default') {}

        public function deliver(DeliveryRecord $delivery): DeliveryResult
        {
            expect($this->claim)->toBe('host-default');

            return DeliveryResult::succeeded();
        }
    };
    $container = Mockery::mock(Container::class);
    $container->shouldReceive('make')->with(AuditDelivery::class, [])->once()->andReturn($handler);
    app()->make(DeliveryRelay::class, ['container' => $container])->processSpace(F::space(), 1);
    expect(app(DeliveryLeases::class)->rows(F::space())->where('delivery_id', $id->value)->value('status'))->toBe('succeeded')
        ->and(F::$invocations)->toBe([]);
});
