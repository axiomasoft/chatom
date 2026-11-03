<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Internal\Services\AgentInvocationFactory;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Internal\Services\AuditRecordFactory;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Data\DoctorReport;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeActionResult;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Events\EventDelivery;
use Chatom\Events\EventEnvelope;
use Chatom\Events\IntegrationEvent;
use Chatom\Http\RouteContribution;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Operations\Data\ReceiptRequest;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\ReadonlyValues;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\ValueObjectPurity;
use Illuminate\Container\Container;
use Illuminate\Http\Request;

function purityFixture(string $name): ValueObjectPurity
{
    return ValueObjectPurity::fixture(dirname(__DIR__).'/Arch/fixtures/value-purity/'.$name);
}

function purityTrigger(string $agentId = 'a', string $messageId = 'm-1'): AgentTrigger
{
    $channel = ChannelId::from('c-1');

    return new AgentTrigger(
        space: SpaceId::from('default'),
        channel: $channel,
        message: new MessageView(
            id: MessageId::from($messageId), channel: $channel, sender: ActorRef::of('user', '1'), type: MessageType::Regular,
            status: MessageStatus::Sent, content: MessageDocument::fromPlainText('hi'), body: 'hi', silent: false, replyTo: null, parent: null,
            reactions: [], clientMessageId: null, position: 1, revision: 1, extraData: null, nodes: [], contributions: [], extra: [],
            editedAt: null, createdAt: new DateTimeImmutable('2026-01-01T00:00:00Z'), updatedAt: new DateTimeImmutable('2026-01-01T00:00:00Z'),
        ),
        agent: ActorRef::of('agent', $agentId),
    );
}

it('accepts pure scalar and nested values and keeps EventEnvelope pure', function (): void {
    $proofObservations = [];
    $root = dirname(__DIR__, 2);
    $purity = ValueObjectPurity::repository($root);
    $scanned = $purity->scanned();

    expect(ConformanceProofControl::observeFindings(purityFixture('pure-scalar')->violations(), $proofObservations, 'attempt-1'))->toBe([])
        ->and(ConformanceProofControl::observeFindings(purityFixture('nested-value')->violations(), $proofObservations, 'attempt-2'))->toBe([])
        ->and(ConformanceProofControl::observeFindings($purity->violations(), $proofObservations, 'attempt-3'))->toBe([])
        ->and($scanned)->toContain(
            EventEnvelope::class,
            IntegrationEvent::class,
            EventDelivery::class,
            RouteContribution::class,
            AuditRecord::class,
            AgentTrigger::class,
            MessageDocument::class,
            ResolvedExtension::class,
        );

    foreach (ValueObjectPurity::EXCLUDED as $class => $reason) {
        expect($reason)->not->toBe('')
            ->and($scanned)->not->toContain($class);
    }
    ConformanceProofControl::verifyFindings('tests/Arch/ValueObjectPurityTest.php::accepts pure scalar and nested values and keeps EventEnvelope pure', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('rejects resolve helpers, static container lookups, mutable children and first-party legacy calls', function (): void {
    $proofObservations = [];
    $resolve = ConformanceProofControl::observeFindings(purityFixture('resolve-helper')->violations(), $proofObservations, 'resolve-helper');
    $container = ConformanceProofControl::observeFindings(purityFixture('static-container')->violations(), $proofObservations, 'static-container');
    $mutable = ConformanceProofControl::observeFindings(purityFixture('mutable-child')->violations(), $proofObservations, 'mutable-child');
    $legacy = ConformanceProofControl::observeFindings(purityFixture('legacy-host-factory')->violations(), $proofObservations, 'legacy-host-factory');
    $calls = ConformanceProofControl::observeFindings(purityFixture('first-party-legacy-call')->violations(), $proofObservations, 'first-party-legacy-call');
    $nested = ConformanceProofControl::observeFindings(purityFixture('nested-mutable')->violations(), $proofObservations, 'nested-mutable');
    $mint = ConformanceProofControl::observeFindings(purityFixture('context-mint')->violations(), $proofObservations, 'context-mint');
    $unclassified = ConformanceProofControl::observeFindings(purityFixture('unclassified-value')->violations(), $proofObservations, 'unclassified-value');
    $gap = ConformanceProofControl::observeFindings(purityFixture('data-gap')->violations(), $proofObservations, 'data-gap');

    expect(array_column($resolve, 'reason'))->toContain('calls resolve() at line 11', 'calls config() at line 13', 'calls env() at line 11')
        ->and($container[0]['code'])->toBe('static-container')
        ->and($container[0]['reason'])->toContain('Container::getInstance()')
        ->and(array_column($mutable, 'reason'))->each->toContain('ArrayObject')
        ->and($legacy)->toHaveCount(1)
        ->and($legacy[0]['subject'])->toBe('Chatom\\Audit\\Data\\UnsafeRecord::forActor')
        ->and($legacy[0]['reason'])->toContain('resolve()')
        ->and(array_column($calls, 'reason'))->toContain(
            'calls Chatom\\Audit\\Data\\AuditRecord::forActor',
            'calls AgentTrigger::withInvocation',
        )
        ->and(array_count_values(array_column($calls, 'reason'))['calls AgentTrigger::withInvocation'])->toBe(2)
        ->and($calls)->toHaveCount(3)
        ->and($nested[0]['code'])->toBe('unknown-mutable')
        ->and($nested[0]['reason'])->toContain('mixed')
        ->and($mint[0]['code'])->toBe('context-mint')
        ->and($mint[0]['reason'])->toContain('uuid7')
        ->and($unclassified[0]['code'])->toBe('unclassified-value')
        ->and($unclassified[0]['subject'])->toBe('Fixture\\Events\\LooseValue')
        ->and($gap[0]['code'])->toBe('unclassified-data')
        ->and($gap[0]['subject'])->toBe('Fixture\\Data\\MissingValue');
    ConformanceProofControl::verifyFindings('tests/Arch/ValueObjectPurityTest.php::rejects resolve helpers, static container lookups, mutable children and first-party legacy calls', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('names the deprecated host adapters exactly and keeps their replacement factories container-free', function (): void {
    expect((string) (new ReflectionMethod(AuditRecord::class, 'forActor'))->getDocComment())
        ->toContain('@deprecated 1.0', 'Host-only', 'AuditRecordFactory', 'No removal is scheduled')
        ->and((string) (new ReflectionMethod(AgentTrigger::class, 'withInvocation'))->getDocComment())
        ->toContain('@deprecated 1.0', 'Host-only', 'AgentInvocationFactory', 'No removal is scheduled')
        ->and((string) (new ReflectionMethod(AuditId::class, 'generate'))->getDocComment())
        ->toContain('@deprecated 1.0', 'Host-only', 'AuditIdFactory', 'No removal is scheduled')
        ->and(ValueObjectPurity::LEGACY_HOST_FACTORIES)->toBe([
            'Chatom\\Audit\\Data\\AuditRecord::forActor',
            'Chatom\\Audit\\Data\\AuditId::generate',
            'Chatom\\Agents\\Contracts\\AgentTrigger::withInvocation',
        ]);

    $root = dirname(__DIR__, 2);
    $factory = (string) file_get_contents($root.'/packages/core/src/Audit/Internal/Services/AuditRecordFactory.php');
    $agentFactory = (string) file_get_contents($root.'/packages/core/src/Agents/Internal/Services/AgentInvocationFactory.php');
    $trigger = (string) file_get_contents($root.'/packages/core/src/Agents/Internal/Pipeline/TriggerAgents.php');
    $capture = (string) file_get_contents($root.'/packages/core/src/Agents/Internal/Pipeline/CaptureAgentInvocations.php');

    expect($factory)->not->toContain('resolve(')
        ->and($agentFactory)->not->toContain('resolve(')
        ->and($trigger)->not->toContain('withInvocation(')
        ->and($capture)->not->toContain('withInvocation(');
});

it('rejects a nested ArrayObject stored in ResolvedExtension', function (): void {
    $child = new ArrayObject(['n' => 1]);

    expect(fn () => new ResolvedExtension('fixture', 1, 'node', null, ['child' => $child]))
        ->toThrow(InvalidArgumentException::class);
});

it('copies typed diagnostic slices and operation intent without retaining nested references', function (): void {
    $count = 1;
    $data = ['nested' => ['count' => &$count]];
    $report = new DoctorReport(true, [], ['DOC-CONFIG' => $data], 'default', '2026-10-28T00:00:00Z');
    $receipt = new ReceiptRequest('target', 'key', [$data, null, true]);
    $action = new ActOnNode(MessageId::from('m-1'), 'node', 'act', $data, ActorRef::of('user', '1'));
    $count = 2;

    expect($report->slices)->toBe(['DOC-CONFIG' => ['nested' => ['count' => 1]]])
        ->and($report->toArray()['slices'])->toBe($report->slices)
        ->and($receipt->intent)->toBe([['nested' => ['count' => 1]], null, true])
        ->and($action->value)->toBe(['nested' => ['count' => 1]])
        ->and(fn () => new DoctorReport(true, [], ['DOC-CONFIG' => ['child' => new ArrayObject]], 'default', 'now'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ReceiptRequest('target', 'key', ['child' => new ArrayObject]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ActOnNode(MessageId::from('m-1'), 'node', 'act', ['child' => new ArrayObject], ActorRef::of('user', '1')))->toThrow(InvalidArgumentException::class);
});

it('detaches declared message extra JSON values before resource serialization', function (): void {
    $count = 1;
    $extra = ['custom' => ['count' => &$count, 'selected' => false, 'optional' => null, 'items' => ['a', 2]]];
    $view = new MessageView(...[...get_object_vars(purityTrigger()->message), 'extra' => $extra]);
    $count = 2;
    $expected = ['custom' => ['count' => 1, 'selected' => false, 'optional' => null, 'items' => ['a', 2]]];
    $wire = new MessageResource($view)->toArray(Request::create('/'));

    expect($view->extra)->toBe($expected)
        ->and($wire['extra'])->toBe($expected)
        ->and(fn (): MessageView => new MessageView(...[...get_object_vars($view), 'extra' => ['mutable' => new ArrayObject]]))
        ->toThrow(InvalidArgumentException::class);
});

it('copies declared node action result JSON values without retaining references', function (): void {
    $count = 1;
    $data = ['nested' => ['count' => &$count, 'items' => [null, true, 'a']]];
    $result = new NodeActionResult('node', 1, $data, $data, ReceiptCode::Created);
    $count = 2;
    $expected = ['nested' => ['count' => 1, 'items' => [null, true, 'a']]];
    $serialized = json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

    expect($result->data)->toBe($expected)
        ->and($result->viewerState)->toBe($expected)
        ->and($serialized['data'])->toBe($expected)
        ->and($serialized['viewerState'])->toBe($expected)
        ->and(new NodeActionResult('node', 1, [], null, ReceiptCode::Unchanged)->viewerState)->toBeNull()
        ->and(fn (): NodeActionResult => new NodeActionResult('node', 1, ['mutable' => new ArrayObject], null, ReceiptCode::Created))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): NodeActionResult => new NodeActionResult('node', 1, [], ['mutable' => new ArrayObject], ReceiptCode::Created))
        ->toThrow(InvalidArgumentException::class);
});

it('keeps readonly group validation at the runtime boundary', function (): void {
    $actor = ActorRef::of('user', '1');

    expect(ReadonlyValues::groups(['members' => [$actor]]))->toBe(['members' => [$actor]])
        ->and(fn () => ReadonlyValues::groups([[$actor]]))->toThrow(InvalidArgumentException::class, 'CONTRIBUTION_GROUP_INVALID')
        ->and(fn () => ReadonlyValues::groups(['members' => 'invalid']))->toThrow(InvalidArgumentException::class, 'CONTRIBUTION_GROUP_INVALID')
        ->and(fn () => ReadonlyValues::groups(['members' => [new ArrayObject]]))->toThrow(InvalidArgumentException::class, 'CONTRIBUTION_MUTABLE')
        ->and(fn () => ReadonlyValues::groups(['members' => ['invalid']]))->toThrow(InvalidArgumentException::class, 'CONTRIBUTION_MUTABLE');
});

it('binds the same invocation digest from the factory and builds an audit value without a static resolver', function (): void {
    $previous = Container::getInstance();
    $tenants = new class implements TenantContext
    {
        public ?TenantKey $tenant = null;

        public function current(): ?TenantKey
        {
            return $this->tenant;
        }
    };
    $spaces = new SpaceRegistry;
    $definitions = new RuntimeDefinitions([], $spaces, new CapabilityRegistry([]), 'test', [], []);
    $container = new Container;
    $scopes = new ScopeResolver($spaces, $definitions, $tenants);
    $container->instance(ScopeResolver::class, $scopes);
    Container::setInstance($container);

    try {
        $tenants->tenant = TenantKey::from('acme');
        $trigger = purityTrigger();
        $factory = new AgentInvocationFactory($scopes);
        $bound = $factory->bind($trigger, 'echo');

        expect($bound)->not->toBe($trigger)
            ->and($bound->invocationKey())->toBe($trigger->withInvocation('echo')->invocationKey())
            ->and(fn () => $trigger->invocationKey())->toThrow(LogicException::class, 'Invocation is not bound');

        $actor = new class implements Actor
        {
            public function getChatomAvatar(): ?string
            {
                return null;
            }

            public function getChatomId(): int|string
            {
                return '7';
            }

            public function getChatomName(): string
            {
                return 'Ada';
            }
        };
        $directory = new class implements ActorDirectory
        {
            public function authenticate(Request $request): ?ActorRef
            {
                return null;
            }

            public function kindOf(ActorRef $ref): ActorKind
            {
                return ActorKind::Human;
            }

            public function refOf(Actor $actor): ActorRef
            {
                return ActorRef::of('user', (string) $actor->getChatomId());
            }

            public function resolve(ActorRef $ref): Actor
            {
                throw new LogicException('unused');
            }

            public function resolveMany(array $refs): array
            {
                return [];
            }
        };
        $record = (new AuditRecordFactory($directory))->forActor(AuditAction::Moderate, $actor, ['note' => 'ok'], 'created', 'corr');

        expect($record->actor->type)->toBe('user')
            ->and($record->actor->id)->toBe('7')
            ->and($record->outcome)->toBe('created')
            ->and($record->correlationId)->toBe('corr')
            ->and($record->occurredAt)->toBeInstanceOf(DateTimeImmutable::class);
    } finally {
        Container::setInstance($previous);
    }
});
