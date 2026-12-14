<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Internal\Services\AuditIdFactory;
use Chatom\Outbox\Exceptions\DeliveryIntentConflict;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Repair\Contracts\EnumeratesProjectionTargets;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Data\ScanPage;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Internal\Services\ProjectionRepairRegistry;
use Chatom\Repair\Internal\Services\RepairService;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Enums\ProjectionCode;
use Chatom\Telemetry\Signals;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Services\DlqRedrive;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

pest()->group('committed-baseline');

function nonOperationIntents(string $space = 'default'): Builder
{
    return app(DeliveryLeases::class)->rows(SpaceId::from($space))->where('consumer_key', 'core.audit');
}

function auditProbeRepair(): array
{
    DB::statement('CREATE TABLE audit_probe (id VARCHAR(32) PRIMARY KEY, value INTEGER NOT NULL)');
    DB::table('audit_probe')->insert(['id' => 'item', 'value' => 0]);
    $rebuilder = new class implements EnumeratesProjectionTargets, ProjectionRebuilder
    {
        public bool $fail = false;

        public function projection(): Projection
        {
            return ProjectionCode::MemberCount;
        }

        public function rebuildable(): bool
        {
            return true;
        }

        public function catchUp(): bool
        {
            return true;
        }

        public function inspect(Space $space, RepairScope $scope): RepairManifest
        {
            return new RepairManifest($scope->projection, $scope->spaceId, $scope->ids, count($scope->ids), 1,
                RepairManifest::digestForScope($scope), RepairOutcome::DryRun);
        }

        public function scan(Space $space, RepairScope $scope, int $limit, ?string $cursor): ScanPage
        {
            return new ScanPage(['item'], null, 'item');
        }

        public function applyOne(Space $space, string $id): void
        {
            DB::table('audit_probe')->where('id', $id)->update(['value' => 1]);

            if ($this->fail) {
                throw new RuntimeException('private failure details');
            }
        }
    };

    return [new RepairService(app(SpaceTransactions::class), app(SpaceRegistry::class), new ProjectionRepairRegistry([$rebuilder]),
        app(AuditIntents::class), app(Signals::class), new AuditIdFactory), $rebuilder];
}

it('keeps scan write-free and durably audits repair dry-run refusal and every local apply', function (): void {
    [$repair] = auditProbeRepair();
    $actor = ActorRef::of('operator', 'ops');
    $scope = new RepairScope('default', ProjectionCode::MemberCount, ['item'], $actor);
    $repair->scan($scope, 10, null);
    expect(nonOperationIntents()->count())->toBe(0)->and(DB::table('chatom_audit_records')->count())->toBe(0);
    $manifest = $repair->dryRun($scope);
    expect(nonOperationIntents()->count())->toBe(1)->and(DB::table('audit_probe')->value('value'))->toBe(0);
    expect($repair->apply($scope)->outcome)->toBe(RepairOutcome::Refused)->and(nonOperationIntents()->count())->toBe(2);
    $apply = new RepairScope('default', $scope->projection, $scope->ids, $actor, expectedDigest: $manifest->digest);
    expect(fn () => app(SpaceTransactions::class)->run(SpaceId::from('default'), function () use ($repair, $apply): void {
        $repair->apply($apply);
        expect(nonOperationIntents()->count())->toBe(3)->and(DB::table('audit_probe')->value('value'))->toBe(1);

        throw new RuntimeException('outer rollback');
    }))->toThrow(RuntimeException::class, 'outer rollback');
    expect(nonOperationIntents()->count())->toBe(2)->and(DB::table('audit_probe')->value('value'))->toBe(0);
    expect($repair->apply($apply)->outcome)->toBe(RepairOutcome::Applied)->and(nonOperationIntents()->count())->toBe(3);
    DB::statement('DROP TABLE audit_probe');
});

it('records a repair failure only after its failed domain transaction has rolled back', function (): void {
    [$repair, $rebuilder] = auditProbeRepair();
    $rebuilder->fail = true;
    $scope = new RepairScope('default', ProjectionCode::MemberCount, ['item'], ActorRef::of('operator', 'ops'));
    $apply = new RepairScope('default', $scope->projection, $scope->ids, $scope->actor, expectedDigest: RepairManifest::digestForScope($scope));
    expect(fn () => $repair->apply($apply))->toThrow(RuntimeException::class, 'private failure details');
    expect(DB::table('audit_probe')->value('value'))->toBe(0)->and(nonOperationIntents()->count())->toBe(1);
    $payload = nonOperationIntents()->value('payload');
    expect($payload)->toContain('apply_failed', 'refused')->not->toContain('private failure details');
    DB::statement('DROP TABLE audit_probe');
});

it('deduplicates identical immutable intents rejects changed content and keeps spaces distinct', function (): void {
    $id = app(AuditIds::class)->generate();
    $time = new DateTimeImmutable;
    foreach (['default', 'forum'] as $name) {
        $space = SpaceId::from($name);
        $identity = AuditId::derive(null, $space, $id->value, 'repair:0');
        $intent = new AuditIntent($identity, $space, AuditAction::Repair, ActorRef::of('operator', 'ops'),
            ['space' => $name, 'note' => 'private'], 'dry_run', $time);
        app(SpaceTransactions::class)->run($space, function () use ($intent): void {
            expect(app(AuditIntents::class)->record($intent))->toEqual($intent->id);
            expect(app(AuditIntents::class)->record($intent))->toEqual($intent->id);
        });
        $changed = new AuditIntent($identity, $space, $intent->action, $intent->actor, ['space' => $name], 'refused', $time);
        expect(fn () => app(SpaceTransactions::class)->run($space, fn () => app(AuditIntents::class)->record($changed)))
            ->toThrow(DeliveryIntentConflict::class);
        expect(nonOperationIntents($name)->count())->toBe(1);
    }
    expect(DB::table('chatom_audit_records')->count())->toBe(2);
});

it('rolls back endpoint lifecycle mutation and DLQ redrive if local intent storage fails', function (): void {
    $endpoint = WebhookEndpoint::query()->create(['space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
        'signing_secret' => 'whsec_LCoWxS+h2JvUDAxCCgsTq8Yb0Nt0Me6WSKS+ZhO2zTE=', 'is_active' => true, 'revision' => 1]);
    $delivery = WebhookDelivery::query()->create(['endpoint_id' => $endpoint->getKey(), 'event' => 'message.created',
        'event_id' => 'redrive-event', 'destination_revision' => $endpoint->getKey().':1', 'payload' => ['note' => 'private'], 'status' => 'dead', 'attempts' => 5]);
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'outbox_deliveries') && str_starts_with(strtolower($query->sql), 'insert')) {
            throw new RuntimeException('intent write failed');
        }
    });
    expect(fn () => app(EndpointAudience::class)->disable($endpoint))->toThrow(RuntimeException::class, 'intent write failed');
    expect($endpoint->fresh()->is_active)->toBeTrue()->and(nonOperationIntents()->count())->toBe(0);
    expect(fn () => app(DlqRedrive::class)->apply([$delivery->event_id.'|'.$delivery->destination_revision], ActorRef::of('operator', 'ops')))
        ->toThrow(RuntimeException::class, 'intent write failed');
    expect($delivery->fresh()->status)->toBe('dead')->and($delivery->fresh()->attempts)->toBe(5)->and(nonOperationIntents()->count())->toBe(0);
    $fail = false;
    $result = app(DlqRedrive::class)->apply([$delivery->event_id.'|'.$delivery->destination_revision], ActorRef::of('operator', 'ops'));
    expect($result['rows'][0]['outcome'])->toBe('applied')->and($delivery->fresh()->status)->toBe('pending')
        ->and(nonOperationIntents()->count())->toBe(1)->and(nonOperationIntents()->value('payload'))->not->toContain('private');
});

it('captures endpoint create update rotate profile disable and revoke without credentials', function (): void {
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    $audience = app(EndpointAudience::class);
    $endpoint = $audience->create('https://hooks.test/hook', ['message.created']);
    $audience->update($endpoint, ['events' => ['message.updated']]);
    $audience->rotateSecret($endpoint);
    $audience->assignEgressProfile($endpoint, null, ActorRef::of('operator', 'named-operator'), operator: true);
    $audience->disable($endpoint);
    $audience->revoke($endpoint);
    expect(nonOperationIntents()->count())->toBe(6)->and(DB::table('chatom_audit_records')->count())->toBe(6);
    foreach (nonOperationIntents()->get() as $row) {
        expect($row->payload)->not->toContain('whsec_', 'https://', 'signing_secret', 'private');
    }
});

it('retains the endpoint audit ID time and canonical payload when its owning transaction retries', function (): void {
    $endpoint = WebhookEndpoint::query()->create(['space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
        'signing_secret' => 'whsec_LCoWxS+h2JvUDAxCCgsTq8Yb0Nt0Me6WSKS+ZhO2zTE=', 'is_active' => true, 'revision' => 1]);
    $delegate = app(SpaceTransactions::class);
    $retry = new class($delegate) implements SpaceTransactions
    {
        public function __construct(private SpaceTransactions $delegate) {}

        public function run(SpaceId $space, Closure $work): mixed
        {
            try {
                $this->delegate->run($space, function () use ($work): void {
                    $work();

                    throw new RuntimeException('retry probe');
                });
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== 'retry probe') {
                    throw $error;
                }
            }

            return $this->delegate->run($space, $work);
        }

        public function afterCommit(SpaceId $space, Closure $callback): void
        {
            $this->delegate->afterCommit($space, $callback);
        }

        public function connection(SpaceId $space): Connection
        {
            return $this->delegate->connection($space);
        }

        public function schema(SpaceId $space): Illuminate\Database\Schema\Builder
        {
            return $this->delegate->schema($space);
        }

        public function assertSame(SpaceId $space, Model $model): void
        {
            $this->delegate->assertSame($space, $model);
        }
    };
    app()->instance(SpaceTransactions::class, $retry);
    $payloads = [];
    DB::listen(static function (QueryExecuted $query) use (&$payloads): void {
        if (str_contains($query->sql, 'outbox_deliveries') && str_starts_with(strtolower($query->sql), 'insert')) {
            foreach ($query->bindings as $binding) {
                if (is_string($binding) && str_contains($binding, '"record"')) {
                    $payloads[] = $binding;
                }
            }
        }
    });
    app(EndpointAudience::class)->disable($endpoint);
    expect($payloads)->toHaveCount(2)->and($payloads[0])->toBe($payloads[1])
        ->and(nonOperationIntents()->count())->toBe(1)->and(DB::table('chatom_audit_records')->count())->toBe(1)
        ->and($endpoint->fresh()->revision)->toBe(2)->and($endpoint->fresh()->is_active)->toBeFalse();
    ConformanceProofControl::verify('tests/Integration/Outbox/NonOperationAuditIntentsTest.php::retains the endpoint audit ID time and canonical payload when its owning transaction retries', 'outbox-non-operation-audit/v1', ['insert_attempts' => count($payloads), 'payloads_identical' => count(array_unique($payloads)) === 1,
        'intent_rows' => nonOperationIntents()->count(), 'audit_records' => DB::table('chatom_audit_records')->count(),
        'endpoint_revision' => $endpoint->fresh()->revision, 'endpoint_active' => $endpoint->fresh()->is_active,
        'outcome' => count(array_unique($payloads)) === 1 && nonOperationIntents()->count() === 1 ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});
