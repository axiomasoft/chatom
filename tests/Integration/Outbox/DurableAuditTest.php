<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Audit\AuditSinkPlugin;
use Chatom\Tests\Fixtures\Audit\FaultAuditSink;
use Chatom\Tests\Support\Composition\ForumPortFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Opis\JsonSchema\Validator;

pest()->group('committed-baseline');

beforeEach(function (): void {
    ForumPortFixture::configure();
});

function durableAuditHide(object $topic): void
{
    $space = SpaceId::from('forum');
    $channel = app(ChannelSnapshotReader::class)->find($space, ChannelId::from((string) $topic->channel_id));
    $message = app(MessageSnapshotReader::class)->find($space, MessageId::from((string) $topic->first_message_id));
    $actor = new TestActor(ForumPortFixture::OWNER);
    app(ForumOperations::class)->run(ForumPlugin::HIDE_POST, $actor,
        new HidePostCommand($message, $channel, $actor, $message->revision, 'private reason', 'private moderator note'));
}

it('captures sanitized moderation audit in Record before commit and survives a lost wake', function (): void {
    app()->instance('chatom.plugins', [...Plugins::registered(app()), AuditSinkPlugin::class]);
    ChatomConfig::set('chatom.audit.destination', 'test.audit');
    $sink = new FaultAuditSink;
    app()->instance(FaultAuditSink::class, $sink);
    $topic = ForumPortFixture::topic();
    $space = SpaceId::from('forum');
    $connection = app(SpaceTransactions::class)->connection($space);
    $connection->beginTransaction();
    durableAuditHide($topic);
    $row = app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->sole();
    $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
    $schema = json_decode(file_get_contents(dirname(__DIR__, 3).'/packages/core/resources/contracts/audit-intent.json'), flags: JSON_THROW_ON_ERROR);
    $validator = new Validator;
    $data = json_decode($row->payload, flags: JSON_THROW_ON_ERROR);
    $schemaValid = $validator->validate($data, $schema)->isValid();
    expect($validator->validate($data, $schema)->isValid())->toBeTrue();
    $data->record->target->note = 'private note';
    $tamperedValid = $validator->validate($data, $schema)->isValid();
    expect($validator->validate($data, $schema)->isValid())->toBeFalse();
    $staged = ['schema_valid' => $schemaValid, 'tampered_schema_valid' => $tamperedValid, 'source_kind' => $row->source_kind, 'status' => $row->status,
        'actor_is_owner' => $payload['record']['actor_id'] === ForumPortFixture::OWNER, 'record_id_is_source_id' => $payload['record']['id'] === $row->source_id,
        'originating_space' => $row->originating_space,
        'leaked_private_text' => array_values(array_filter(['private moderator note', 'private reason', '__integration', 'private body'], static fn (string $needle): bool => str_contains($row->payload, $needle))),
        'sink_ids' => $sink->ids];
    expect($row->source_kind)->toBe('audit')->and($row->status)->toBe('pending')
        ->and($payload['record']['actor_id'])->toBe(ForumPortFixture::OWNER)
        ->and($payload['record']['id'])->toBe($row->source_id)
        ->and($row->originating_space)->toBe('forum')
        ->and($staged['leaked_private_text'])->toBe([])
        ->and($sink->ids)->toBe([]);
    $connection->commit();
    // No queue/wake is run. Polling alone recovers the committed required work.
    app(DeliveryRelay::class)->processSpace($space, 10);
    $recovered = ['sink_audit_rows' => $sink->database->table('audit')->count(), 'status' => app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->value('status')];
    expect($sink->database->table('audit')->count())->toBe(1)
        ->and(app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->value('status'))->toBe('succeeded');
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableAuditTest.php::captures sanitized moderation audit in Record before commit and survives a lost wake', 'outbox-audit/v1', ['staged' => $staged, 'recovered' => $recovered,
        'outcome' => $recovered['status'] === 'succeeded' ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('rolls back the mutation event and audit intent together when Record fails', function (): void {
    $proofObservations = [];
    $topic = ForumPortFixture::topic();
    $space = SpaceId::from('forum');
    $connection = app(SpaceTransactions::class)->connection($space);
    $events = $connection->table('chatom_forum_outbox')->count();
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'outbox_deliveries') && str_starts_with(strtolower($query->sql), 'insert')) {
            $fail = false;

            throw new RuntimeException('local audit intent unavailable');
        }
    });
    expect(ConformanceProofControl::observeException(fn () => durableAuditHide($topic), $proofObservations, 'attempt-1'))->toThrow(RuntimeException::class, 'local audit intent unavailable');
    expect(ForumMessage::query()->findOrFail($topic->first_message_id)->status->value)->toBe('sent')
        ->and(app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->count())->toBe(0)
        ->and($connection->table('chatom_forum_outbox')->count())->toBe($events)
        ->and(DB::table('chatom_audit_records')->count())->toBe(0);
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/DurableAuditTest.php::rolls back the mutation event and audit intent together when Record fails', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('writes the built-in same-connection audit synchronously and rolls it back with the outer transaction', function (): void {
    $topic = ForumPortFixture::topic();
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('forum'));
    $connection->beginTransaction();
    durableAuditHide($topic);
    expect(DB::table('chatom_audit_records')->count())->toBe(1);
    $connection->rollBack();
    expect(DB::table('chatom_audit_records')->count())->toBe(0)
        ->and(app(DeliveryLeases::class)->rows(SpaceId::from('forum'))->where('consumer_key', 'core.audit')->count())->toBe(0);
    durableAuditHide($topic);
    expect(DB::table('chatom_audit_records')->count())->toBe(1);
});

it('keeps a real Forum mutation and its local intent when the default audit database is a different connection', function (): void {
    config()->set('database.connections.audit_source', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
    ChatomConfig::set('chatom-forum.connection', 'audit_source');
    $space = SpaceId::from('forum');
    app(SchemaFixtures::class)->migrate(app(SpaceDefinitions::class)->get($space));
    $topic = ForumPortFixture::topic();
    $source = app(SpaceTransactions::class)->connection($space);
    $source->beginTransaction();
    durableAuditHide($topic);
    $staged = ['default_store_records' => DB::table('chatom_audit_records')->count(),
        'intent_rows' => app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->count()];
    expect(DB::table('chatom_audit_records')->count())->toBe(0)
        ->and(app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->count())->toBe(1);
    $source->commit();
    $unavailable = true;
    DB::listen(static function (QueryExecuted $query) use (&$unavailable): void {
        if ($unavailable && str_contains($query->sql, 'chatom_audit_records') && str_starts_with(strtolower($query->sql), 'insert')) {
            throw new RuntimeException('default store response unavailable');
        }
    });
    app(DeliveryRelay::class)->processSpace($space, 1);
    $outage = ['message_status' => ForumMessage::query()->findOrFail($topic->first_message_id)->status->value,
        'delivery_status' => app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->value('status'), 'audit_records' => DB::table('chatom_audit_records')->count()];
    expect(ForumMessage::query()->findOrFail($topic->first_message_id)->status->value)->toBe('hidden')
        ->and(app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->value('status'))->toBe('pending');
    $unavailable = false;
    app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')
        ->update(['available_at' => DeliveryClock::now($source)]);
    app(DeliveryRelay::class)->processSpace($space, 1);
    expect(DB::table('chatom_audit_records')->count())->toBe(1)
        ->and(app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->value('status'))->toBe('succeeded');
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableAuditTest.php::keeps a real Forum mutation and its local intent when the default audit database is a different connection', 'outbox-audit/v1', ['staged_on_source' => $staged, 'during_outage' => $outage,
        'recovered' => ['audit_records' => DB::table('chatom_audit_records')->count(), 'delivery_status' => app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit')->value('status')],
        'outcome' => $outage['delivery_status'] === 'pending' && $outage['message_status'] === 'hidden' ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('creates no required rows with disabled audit and requires an active owning transaction', function (): void {
    ChatomConfig::set('chatom.audit.enabled', false);
    $topic = ForumPortFixture::topic();
    durableAuditHide($topic);
    expect(DB::table('chatom_audit_records')->count())->toBe(0)
        ->and(app(DeliveryLeases::class)->rows(SpaceId::from('forum'))->where('consumer_key', 'core.audit')->count())->toBe(0);
    ChatomConfig::set('chatom.audit.enabled', true);
    $intent = new AuditIntent(app(AuditIds::class)->generate(), SpaceId::from('forum'), AuditAction::Repair, ActorRef::of('operator', 'ops'), [], 'dry_run', new DateTimeImmutable);
    expect(fn () => app(AuditIntents::class)->record($intent))->toThrow(LogicException::class, 'DELIVERY_TRANSACTION_REQUIRED');
});

it('captures the current scoped tenant in audit payload and delivery identity after a scope reset', function (): void {
    $tenant = TenantKey::from('audit-first');
    $this->app->scoped(TenantContext::class, static function () use (&$tenant): TenantContext {
        return new class($tenant) implements TenantContext
        {
            public function __construct(private readonly TenantKey $tenant) {}

            public function current(): ?TenantKey
            {
                return $this->tenant;
            }
        };
    });
    $space = SpaceId::from('forum');
    $tenantFingerprints = [];

    foreach (['audit-first', 'audit-next'] as $key) {
        $this->app->forgetScopedInstances();
        $tenant = TenantKey::from($key);
        $intent = new AuditIntent(app(AuditIds::class)->generate(), $space, AuditAction::Repair, ActorRef::of('operator', 'ops'), [], 'dry_run', new DateTimeImmutable);
        app(SpaceTransactions::class)->run($space, fn () => app(AuditIntents::class)->record($intent));
        $row = app(DeliveryLeases::class)->rows($space)->where('source_id', $intent->id->value)->sole();
        $tenantFingerprints[] = json_decode($row->scope, true, flags: JSON_THROW_ON_ERROR)['tenant_fingerprint'];

        expect(json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['tenant'])->toBe($key);
    }

    expect($tenantFingerprints[0])->not->toBe($tenantFingerprints[1]);
});
