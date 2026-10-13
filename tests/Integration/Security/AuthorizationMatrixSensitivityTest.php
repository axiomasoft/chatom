<?php

declare(strict_types=1);

use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\Contracts\StageResolver;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\SignalsOperationObserver;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Tests\Support\Security\MatrixEntries;
use Chatom\Tests\Support\Security\MatrixFixture;
use Chatom\Tests\Support\Security\MatrixPolicyCheck;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;

uses(RefreshDatabase::class)->group('security');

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
    expect(MatrixEntries::run($fixture, 'php'))->toBe(MatrixRows::expected($row, 'php', $role));
    $pipeline = app(RuntimeDefinitions::class)->pipelines->get($row['op']);
    $gates = array_filter($pipeline->stages, static fn ($stage) => in_array($stage->phase->value, ['authorize', 'reauthorize'], true));
    expect($gates)->not->toBeEmpty();

    // Core policies partly use SenderAuthorization rather than the public port.
    // Replace the actual authorize/reauthorize handlers, without editing graphs;
    // permit the public port too for defense-in-depth checks inside forum persist.
    $definition = app(SpaceDefinitions::class)->get($fixture->space);
    $member = $definition->model('member')::query()->where('channel_id', $fixture->channel->getKey())->where('actor_id', MatrixFixture::OWNER)->firstOrFail();
    $view = app(MemberViewMapper::class)->map($member);
    $permissive = Mockery::mock(Authorizer::class);
    $permissive->shouldReceive('can')->andReturnTrue();
    $permissive->shouldReceive('authorize')->andReturnNull();
    $permissive->shouldReceive('memberOf')->andReturn($view);
    app()->instance(Authorizer::class, $permissive);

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
                    return in_array($class, $this->classes, true) ? new class implements Stage
                    {
                        public function handle(OperationContext $context): void {}
                    } : app($class);
                }
            },
            transactions: $app->make(OperationTransactions::class),
            receipts: $app->make(ReceiptGate::class),
            observer: $app->make(SignalsOperationObserver::class),
            reasons: $app->make(RejectionReasons::class),
            currentReads: static fn (Closure $work): mixed => $app->make(SenderAuthorization::class)->deciding($work),
        ));
    }
    $beforeMutation = $fixture->snapshot();
    $actual = MatrixEntries::run($fixture, 'php');
    expect($actual)->toBe('allow', 'A mutation must reach an authorized result, not an unrelated fixture failure.');
    expect($fixture->snapshot())->not->toBe($beforeMutation, 'Permissive mutant must perform a real unauthorized transition.');
    expect(fn () => expect($actual)->toBe(MatrixRows::expected($row, 'php', $role)))
        ->toThrow(AssertionFailedError::class);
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

it('AuthorizationMatrix: a permissive public Authorizer does not open a forum operation past its locked recheck', function (): void {
    // Forum Reauthorize decides on the locked channel row and seat (ForumActorGuard::lockedAllows), not on the
    // Authorizer's plain reads, which an enclosing REPEATABLE READ transaction could serve from an older snapshot.
    $row = array_find(MatrixRows::all(), static fn ($row) => $row['op'] === 'forum.cast-vote');
    $fixture = new MatrixFixture($row, 'guest');
    $permissive = Mockery::mock(Authorizer::class);
    $permissive->shouldReceive('can')->andReturnTrue();
    $permissive->shouldReceive('authorize')->andReturnNull();
    app()->instance(Authorizer::class, $permissive);
    $before = $fixture->snapshot();

    expect(MatrixEntries::run($fixture, 'php'))->toBe('deny:action_not_allowed')
        ->and($fixture->snapshot())->toBe($before);
});
