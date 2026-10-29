<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\MessageAccess;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Pipeline\LockPostAuthority;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Enums\MessageVisibilityRequirement;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Notifications\Internal\CapturePushDispatchPolicy;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\SignalsOperationObserver;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Security\MatrixEntries;
use Chatom\Tests\Support\Security\MatrixFixture;
use Chatom\Tests\Support\Security\MatrixPolicyCheck;
use Chatom\Tests\Support\Security\MatrixRows;
use Chatom\Tests\Support\Security\ThreatMatrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;

uses(RefreshDatabase::class)->group('security');

it('detects omitted threats empty controls and invented case selectors', function (): void {
    $proofObservations = [];
    $matrix = ThreatMatrix::load();
    expect(ConformanceProofControl::observeFindings(ThreatMatrix::errors($matrix), $proofObservations, 'valid-matrix'))->toBe([]);
    $missing = $matrix;
    $missing['threats'] = array_values(array_filter($missing['threats'], static fn ($row) => $row['id'] !== 'idor'));
    expect(ConformanceProofControl::observeFindings(ThreatMatrix::errors($missing), $proofObservations, 'omitted-threat'))->toContain('missing or duplicate threat: idor');
    $empty = $matrix;
    $empty['threats'][0]['negative'] = [];
    expect(ConformanceProofControl::observeFindings(ThreatMatrix::errors($empty), $proofObservations, 'empty-control'))->toContain('idor: missing negative');
    $fake = $matrix;
    $fake['threats'][0]['positive'] = ['tests/Integration/Security/AuthorizationMatrixCoverageTest.php::invented proof'];
    expect(ConformanceProofControl::observeFindings(ThreatMatrix::errors($fake), $proofObservations, 'invented-selector'))->toContain('idor: missing positive case '.$fake['threats'][0]['positive'][0]);
    // A directory of tests and a name written in a comment are not executable proof bindings.
    $directoryCase = ThreatMatrix::hasCase('tests/Integration/Security::invented proof');
    expect($directoryCase)->toBeFalse();
    $detected = $proofObservations['omitted-threat'] !== [] && $proofObservations['empty-control'] !== [] && $proofObservations['invented-selector'] !== [] && ! $directoryCase;
    ConformanceProofControl::verify('tests/Integration/Security/AuthorizationMatrixSensitivityTest.php::detects omitted threats empty controls and invented case selectors', 'authorization-threat-matrix/v1', [
        ...$proofObservations, 'directory-selector-has-case' => $directoryCase,
        'outcome' => $detected ? 'rejected' : 'accepted', 'diagnostic' => implode("\n", array_merge($proofObservations['omitted-threat'], $proofObservations['empty-control'], $proofObservations['invented-selector'])),
    ], $this->dataName() === '' ? null : $this->dataName());
});

$cases = [];
foreach (MatrixRows::all() as $row) {
    if (isset($row['kind']) || isset($cases[$row['op']]) || ($row['authorize'] ?? true) === false) {
        continue;
    }
    foreach (['guest', 'member', 'muted', 'outsider'] as $role) {
        if (str_starts_with(MatrixRows::expected($row, 'php', $role), 'deny:')) {
            $cases[$row['op']] = [$row, $role];

            break;
        }
    }
}
dataset('authorization-mutants', $cases);

it('AuthorizationMatrix detects authorization removed from each gated operation', function (array $row, string $role): void {
    $fixture = new MatrixFixture($row, $role);
    $baseline = MatrixEntries::run($fixture, 'php');
    expect($baseline)->toBe(MatrixRows::expected($row, 'php', $role));
    $pipeline = app(RuntimeDefinitions::class)->pipelines->get($row['op']);
    $gates = array_filter($pipeline->stages, static fn ($stage) => in_array($stage->phase->value, ['authorize', 'reauthorize'], true));
    expect($gates)->not->toBeEmpty();

    // Core policies partly use SenderAuthorization rather than the public port.
    // Replace decision handlers without editing graphs. Keep authority issuance in
    // the real dispatcher: a no-op cannot replace the channel/message lock stage.
    $definition = app(SpaceDefinitions::class)->get($fixture->space);
    $member = $definition->model('member')::query()->where('channel_id', $fixture->channel->getKey())->where('actor_id', MatrixFixture::OWNER)->firstOrFail();
    $view = app(MemberViewMapper::class)->map($member);
    $permissive = Mockery::mock(Authorizer::class);
    $permissive->shouldReceive('can')->andReturnTrue();
    $permissive->shouldReceive('authorize')->andReturnNull();
    $permissive->shouldReceive('memberOf')->andReturn($view);
    app()->instance(Authorizer::class, $permissive);
    $membershipLockCalls = 0;

    if (in_array($row['op'], ['forum.flag-post', 'message.send', 'node.act'], true)) {
        // Mutate the actual membership/mute decision input, retaining real row
        // locks and live handle issuance. No fixture row is changed in the DB.
        $operation = $row['op'];
        $channels = app(ChannelRepository::class);
        $mutant = Mockery::mock(ChannelRepository::class, $channels);
        $mutant->shouldReceive('lockActiveMember')->andReturnUsing(
            static function (string $channelId, ActorRef $userId, ?string $space = null) use ($channels, $operation, &$membershipLockCalls): ?ChannelMember {
                $membershipLockCalls++;
                $member = $channels->lockActiveMember($channelId, $operation === 'forum.flag-post' ? ActorRef::of('user', MatrixFixture::OWNER) : $userId, $space);

                if ($member !== null && in_array($operation, ['message.send', 'node.act'], true)) {
                    $member = clone $member;
                    $member->setAttribute('muted_until', null);
                }

                return $member;
            },
        );
        app()->instance(ChannelRepository::class, $mutant);
        app()->forgetInstance(OperationHandles::class);
    }

    if (($row['scenario'] ?? '') === 'creator-denied') {
        // CreateTopic does not call Authorizer: its deployment creator grant is
        // the real gate. Keep taxonomy resolution and first-post authorization.
        ChatomConfig::set('chatom-forum.creator_role', 'member');
    } else {
        $classes = array_unique(array_column($gates, 'handler'));
        app()->bind(OperationRunner::class, static fn ($app) => new OperationRunner(
            pipelines: $app->make(RuntimeDefinitions::class)->pipelines,
            resolver: new class($classes) implements StageResolver
            {
                public function __construct(private array $classes) {}

                public function make(string $class): object
                {
                    return in_array($class, $this->classes, true) && ! in_array($class, [LockPostAuthority::class, CapturePushDispatchPolicy::class], true) ? new class implements Stage
                    {
                        public function handle(OperationContext $context): void
                        {
                            // Dropping the permission decision must retain real
                            // authority for the downstream node-state owners.
                            $action = match ($context->operation()) {
                                'message.send' => ChannelAction::SendMessage,
                                'message.edit' => ChannelAction::EditOwnMessage,
                                'node.act' => ChannelAction::InteractWithExtension,
                                default => null,
                            };

                            if ($context->phase() === Phase::Reauthorize && $action !== null && ! $context->has(AuthorizedChannel::class)) {
                                $authorized = app(ChannelAccess::class)->reauthorize(
                                    $context, $context->get(LockedChannel::class), $action, ChannelAccessIntent::Write,
                                );

                                if ($action === ChannelAction::InteractWithExtension) {
                                    app(MessageAccess::class)->requireVisible($context, $authorized, $context->get(LockedMessage::class), MessageVisibilityRequirement::Stream);
                                }
                                $context->put($authorized);
                            }
                        }
                    } : app($class);
                }
            },
            transactions: $app->make(OperationTransactions::class),
            receipts: $app->make(ReceiptGate::class),
            observer: $app->make(SignalsOperationObserver::class),
            reasons: $app->make(RejectionReasons::class),
            currentReads: static fn (Closure $work): mixed => $app->make(SenderAuthorization::class)->deciding($work),
            handles: $app->make(OperationHandles::class),
            complete: static function (OperationContext $context) use ($app): void {
                if ($context->has(PersistedMessage::class)) {
                    $message = $app->make(MessageRepository::class)->findWithTrashed(
                        $context->get(PersistedMessage::class)->message->id->value, $context->space()->value,
                    );
                    $context->put(new CompletedMessage($app->make(MessageViewMapper::class)->map($message, $app->make(SpaceDefinitions::class)->get($context->space()))));
                }
            },
        ));
    }
    $beforeMutation = $fixture->snapshot();
    // Let an unrelated fixture/phase failure retain its cause and stack trace.
    // Success must perform the transition, rather than merely return a denial code.
    $fixture->php();

    if (in_array($row['op'], ['forum.flag-post', 'message.send', 'node.act'], true)) {
        expect($membershipLockCalls)->toBeGreaterThan(0);
    }
    $transitioned = $fixture->snapshot() !== $beforeMutation;
    expect($fixture->snapshot())->not->toBe($beforeMutation, 'Permissive mutant must perform a real unauthorized transition.');
    $proofObservations = [];
    expect(ConformanceProofControl::observeException(fn () => expect('allow')->toBe(MatrixRows::expected($row, 'php', $role)), $proofObservations, 'mutant-matches-expected'))
        ->toThrow(AssertionFailedError::class);
    ConformanceProofControl::verify('tests/Integration/Security/AuthorizationMatrixSensitivityTest.php::AuthorizationMatrix detects authorization removed from each gated operation', 'authorization-matrix-mutant/v1', [
        'operation' => $row['op'], 'role' => $role, 'baseline_decision' => $baseline,
        'gate_phases' => array_values(array_unique(array_map(static fn ($stage) => $stage->phase->value, $gates))),
        'mutant_transition_performed' => $transitioned,
        'mutant_vs_expected' => ['class' => $proofObservations['mutant-matches-expected']['class'] ?? null, 'rejected' => ($proofObservations['mutant-matches-expected'] ?? null) !== null],
        'outcome' => str_starts_with($baseline, 'deny:') ? 'rejected' : 'accepted', 'diagnostic' => $baseline,
    ], $this->dataName() === '' ? null : $this->dataName());
})->with('authorization-mutants');

it('AuthorizationMatrix sensitivity declares a deny case for every compiled authorize operation', function (): void {
    foreach (app(RuntimeDefinitions::class)->pipelines->pipelines as $pipeline) {
        if (array_filter($pipeline->stages, static fn ($stage) => $stage->phase->value === 'authorize') === []) {
            continue;
        }
        $negative = array_filter(MatrixRows::all(), static fn ($row) => $row['op'] === $pipeline->operation && array_any(array_keys($row['expect']), static fn ($role) => str_starts_with(MatrixRows::expected($row, 'php', $role), 'deny:')));
        expect($negative)->not->toBeEmpty($pipeline->operation);
    }
});

it('AuthorizationMatrix detects a permissive public Authorizer at its actual callers', function (string $operation, string $role): void {
    MatrixPolicyCheck::permissiveAuthorizerIsDetected($operation, $role);
})->with([['channel.update', 'guest']]);

it('AuthorizationMatrix: a permissive public Authorizer does not open a forum operation past its locked recheck', function (string $role): void {
    // A host grant override is respected for an active seat. It cannot create a
    // missing or muted seat: Reauthorize checks the channel handle's current row.
    $row = array_find(MatrixRows::all(), static fn ($row) => $row['op'] === 'forum.cast-vote');
    $fixture = new MatrixFixture($row, $role);
    $definition = app(SpaceDefinitions::class)->get($fixture->space);
    $member = $definition->model('member')::query()->where('channel_id', $fixture->channel->getKey())->where('actor_id', MatrixFixture::OWNER)->firstOrFail();
    $permissive = Mockery::mock(Authorizer::class);
    $permissive->shouldReceive('can')->andReturnTrue();
    $permissive->shouldReceive('authorize')->andReturnNull();
    $permissive->shouldReceive('memberOf')->andReturn(app(MemberViewMapper::class)->map($member));
    app()->instance(Authorizer::class, $permissive);
    $before = $fixture->snapshot();

    expect(MatrixEntries::run($fixture, 'php'))->toBe('deny:action_not_allowed')
        ->and($fixture->snapshot())->toBe($before);
})->with(['outsider', 'removed', 'muted']);
