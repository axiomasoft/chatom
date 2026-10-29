<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Audits;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Data\AuditSinkDefinition;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Enums\AuditAppendResult;
use Chatom\Audit\Exceptions\AuditContentConflict;
use Chatom\Audit\Internal\AuditContent;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Audit\AuditSinkPlugin;
use Chatom\Tests\Fixtures\Audit\FaultAuditSink;

pest()->group('committed-baseline');

function sinkRecord(string $outcome = 'created', ?AuditId $id = null): AuditRecord
{
    return AuditContent::capture(new AuditIntent($id ?? AuditId::generate(), SpaceId::from('default'), AuditAction::Moderate,
        ActorRef::of('user', 'moderator'), ['message_id' => '42'], $outcome, new DateTimeImmutable('2026-10-27T10:00:00Z')));
}

it('keeps bounded reason identifiers while excluding free-form moderation text from audit targets', function (): void {
    foreach (['spam', 'MOD-SPAM', 'policy.abuse:1'] as $code) {
        expect(DatabaseAuditRecorder::target(['reason_code' => $code]))->toBe(['reason_code' => $code]);
    }
    foreach (['private reason', "private\nnote", str_repeat('x', 101)] as $text) {
        expect(DatabaseAuditRecorder::target(['reason_code' => $text, 'note' => $text, 'message_id' => 'm-1']))->toBe(['message_id' => 'm-1']);
    }
});

it('keeps legacy custom recorder synchronous with nullable IDs and rejects it as a required sink', function (): void {
    $legacy = new class implements AuditRecorder
    {
        public array $rows = [];

        public function record(AuditRecord $record): void
        {
            $this->rows[] = $record;
        }

        public function recorded(): array
        {
            return $this->rows;
        }
    };
    (new Audits($legacy))->record(AuditAction::Repair, ActorRef::of('operator', 'ops'), ['space' => 'default', 'note' => 'private'], 'dry_run');
    expect($legacy->recorded())->toHaveCount(1)->and($legacy->recorded()[0]->id)->toBeNull()
        ->and($legacy->recorded()[0]->target)->toBe(['space' => 'default']);
    $proofObservations = [];
    expect(ConformanceProofControl::observeException(fn () => new AuditSinkDefinition('legacy', $legacy::class, 1), $proofObservations, 'sink-definition'))
        ->toThrow(InvalidArgumentException::class, 'IDEMPOTENT_AUDIT_SINK_REQUIRED');
    ChatomConfig::set('chatom.operations.audit_recorder', $legacy::class);
    expect(ConformanceProofControl::observeException(fn () => app(RuntimeDefinitions::class), $proofObservations, 'runtime-definitions'))->toThrow(InvalidConfigurationException::class, 'IDEMPOTENT_AUDIT_SINK_REQUIRED');
    ChatomConfig::set('chatom.audit.enabled', false);
    expect(app(RuntimeDefinitions::class))->toBeInstanceOf(RuntimeDefinitions::class);
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/IdempotentAuditSinkContractTest.php::keeps legacy custom recorder synchronous with nullable IDs and rejects it as a required sink', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('caches sink descriptors without constructing destination adapters', function (): void {
    $graph = (new PluginGraphCompiler)->compile([AuditSinkPlugin::class]);
    $codec = new DefinitionsCodec;
    expect($codec->decode($codec->encode($graph))->auditSinks['test.audit'])
        ->toEqual(new AuditSinkDefinition('test.audit', FaultAuditSink::class, 1));
});

it('uses the fixed UUIDv5 namespace and length framing to avoid ambiguous source identities', function (): void {
    $id = AuditId::derive(TenantKey::from('acme'), SpaceId::from('forum'), 'event-42', 'chatom.forum.flag-audit');
    expect($id->value)->toBe('c8e30ee1-1791-5cb4-a52b-dbec29a0e119')
        ->and(AuditId::derive(null, SpaceId::from('a'), 'bc', 'd')->value)
        ->not->toBe(AuditId::derive(null, SpaceId::from('ab'), 'c', 'd')->value);
    expect(fn () => new AuditId('not-an-id'))->toThrow(InvalidArgumentException::class, 'AUDIT_ID_INVALID');
});

it('isolates duplicate inserts in PostgreSQL and rejects changed stored content under the same ID', function (): void {
    $proofObservations = [];
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));
    $sink = new DatabaseAuditRecorder($connection);
    $record = sinkRecord();
    $connection->transaction(function () use ($connection, $sink, $record, &$proofObservations): void {
        expect($sink->append($record, AuditContent::hash($record)))->toBe(AuditAppendResult::Appended)
            ->and($sink->append($record, AuditContent::hash($record)))->toBe(AuditAppendResult::AlreadyPresent);
        // A successful unrelated statement proves a PG duplicate did not poison the outer transaction.
        expect($connection->selectOne('SELECT 41 + 1 AS answer')->answer)->toBe(42);
        $changed = sinkRecord('changed', new AuditId($record->id));
        expect(ConformanceProofControl::observeException(fn () => $sink->append($changed, AuditContent::hash($changed)), $proofObservations, 'attempt-1'))->toThrow(AuditContentConflict::class);
        expect($connection->selectOne('SELECT 41 + 1 AS answer')->answer)->toBe(42);
    });
    expect($sink->recorded())->toHaveCount(1)->and($sink->recorded()[0]->outcome)->toBe('created');
    $connection->table('chatom_audit_records')->where('id', $record->id)->update(['target' => '{"message_id":"changed outside adapter"}']);
    expect(ConformanceProofControl::observeException(fn () => $sink->append($record, AuditContent::hash($record)), $proofObservations, 'attempt-2'))->toThrow(AuditContentConflict::class);
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/IdempotentAuditSinkContractTest.php::isolates duplicate inserts in PostgreSQL and rejects changed stored content under the same ID', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('retries a destination commit with a lost response and parks a conflicting record', function (): void {
    app()->instance('chatom.plugins', [...Plugins::registered(app()), AuditSinkPlugin::class]);
    ChatomConfig::set('chatom.audit.destination', 'test.audit');
    $sink = new FaultAuditSink;
    app()->instance(FaultAuditSink::class, $sink);
    $space = SpaceId::from('default');
    $connection = app(SpaceTransactions::class)->connection($space);
    $intent = new AuditIntent(AuditId::generate(), $space, AuditAction::Moderate, ActorRef::of('user', 'actor'),
        ['message_id' => '42', 'note' => 'private'], 'created', new DateTimeImmutable);
    app(SpaceTransactions::class)->run($space, fn () => app(AuditIntents::class)->record($intent));
    $rows = app(DeliveryLeases::class)->rows($space)->where('consumer_key', 'core.audit');
    expect($sink->ids)->toBe([])->and($rows->count())->toBe(1);
    $sink->loseResponse = true;
    app(DeliveryRelay::class)->processSpace($space, 1);
    $lost = ['status' => $rows->value('status'), 'sink_rows' => $sink->database->table('audit')->count()];
    expect($rows->value('status'))->toBe('pending')->and($sink->database->table('audit')->count())->toBe(1);
    $rows->update(['available_at' => DeliveryClock::now($connection)]);
    app(DeliveryRelay::class)->processSpace($space, 1);
    $retried = ['status' => app(DeliveryLeases::class)->rows($space)->where('source_id', $intent->id->value)->sole()->status,
        'attempts_used_same_id' => $sink->ids === [$intent->id->value, $intent->id->value], 'sink_rows' => $sink->database->table('audit')->count()];
    expect(app(DeliveryLeases::class)->rows($space)->where('source_id', $intent->id->value)->sole()->status)->toBe('succeeded')->and($sink->ids)->toBe([$intent->id->value, $intent->id->value])
        ->and($sink->database->table('audit')->count())->toBe(1);

    $conflict = new AuditIntent(AuditId::generate(), $space, AuditAction::Moderate, $intent->actor, ['message_id' => '42'], 'created', $intent->occurredAt);
    $different = new AuditIntent($conflict->id, $space, $conflict->action, $conflict->actor, ['message_id' => 'other'], 'created', $conflict->occurredAt);
    $record = AuditContent::capture($different);
    $sink->append($record, AuditContent::hash($record));
    app(SpaceTransactions::class)->run($space, fn () => app(AuditIntents::class)->record($conflict));
    app(DeliveryRelay::class)->processSpace($space, 1);
    $dead = app(DeliveryLeases::class)->rows($space)->where('source_id', $conflict->id->value)->sole();
    expect($dead->status)->toBe('dead')->and($dead->last_error_code)->toBe('AUDIT_CONTENT_CONFLICT');
    ConformanceProofControl::verify('tests/Integration/Outbox/IdempotentAuditSinkContractTest.php::retries a destination commit with a lost response and parks a conflicting record', 'outbox-idempotent-audit-sink/v1', ['lost_response' => $lost, 'retried' => $retried,
        'conflict' => ['status' => $dead->status, 'last_error_code' => $dead->last_error_code],
        'outcome' => $dead->status === 'dead' ? 'rejected' : 'accepted', 'diagnostic' => (string) $dead->last_error_code], $this->dataName() === '' ? null : $this->dataName());
});

it('rejects an unsanitized direct sink append instead of persisting private notes', function (): void {
    $record = new AuditRecord(AuditAction::Moderate, ActorRef::of('user', 'actor'), ['note' => 'private'], 'created',
        new DateTimeImmutable('2026-10-27T10:00:00Z'), id: AuditId::generate()->value);
    expect(fn () => app(DatabaseAuditRecorder::class)->append($record, AuditContent::hash($record)))
        ->toThrow(InvalidArgumentException::class, 'AUDIT_CANONICAL_RECORD_REQUIRED');
});

it('pins the captured destination and never reroutes an old intent after a destination switch', function (): void {
    app()->instance('chatom.plugins', [...Plugins::registered(app()), AuditSinkPlugin::class]);
    ChatomConfig::set('chatom.audit.destination', 'test.audit');
    $space = SpaceId::from('default');
    $intent = new AuditIntent(AuditId::generate(), $space, AuditAction::Repair, ActorRef::of('operator', 'ops'), [], 'dry_run', new DateTimeImmutable);
    app(SpaceTransactions::class)->run($space, fn () => app(AuditIntents::class)->record($intent));
    ChatomConfig::set('chatom.audit.destination', 'test.audit.other');
    $sink = new FaultAuditSink;
    app()->instance(FaultAuditSink::class, $sink);
    app(DeliveryRelay::class)->processSpace($space, 1);
    $row = app(DeliveryLeases::class)->rows($space)->where('source_id', $intent->id->value)->sole();
    expect($row->destination_key)->toBe('test.audit')->and($row->status)->toBe('dead')
        ->and($row->last_error_code)->toBe('AUDIT_DESTINATION_UNAVAILABLE')->and($sink->ids)->toBe([]);
});
