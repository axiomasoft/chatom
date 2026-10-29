<?php

declare(strict_types=1);

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Security\MatrixEntries;
use Chatom\Tests\Support\Security\MatrixFixture;
use Chatom\Tests\Support\Security\MatrixRows;
use Chatom\Tests\Support\Security\ThreatMatrix;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

uses()->group('security');

it('AuthorizationMatrix covers the live compiled catalog and mutating registered routes', function (): void {
    expect(MatrixRows::coverageErrors(MatrixRows::all()))->toBe([]);
});

it('AuthorizationMatrix coverage detects a missing operation and an invented operation', function (): void {
    $rows = MatrixRows::all();
    $missing = array_values(array_filter($rows, static fn ($row) => $row['op'] !== 'message.edit'));
    expect(MatrixRows::coverageErrors($missing))->toContain('missing operation: message.edit', 'missing mutation route: chatom.messages.update');
    $rows[] = [...$rows[0], 'op' => 'invented.operation', 'routes' => [], 'entries' => ['php']];
    expect(MatrixRows::coverageErrors($rows))->toContain('unknown operation: invented.operation');
});

it('binds all primary threats to exact positive and negative entrypoint cases', function (): void {
    $proofObservations = [];
    expect(ConformanceProofControl::observeFindings(ThreatMatrix::errors(ThreatMatrix::load()), $proofObservations, 'attempt-1'))->toBe([]);
    ConformanceProofControl::verifyFindings('tests/Integration/Security/AuthorizationMatrixCoverageTest.php::binds all primary threats to exact positive and negative entrypoint cases', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('uses current operation authority after resetting a cached HTTP controller and still refuses revoked membership', function (): void {
    $row = array_find(MatrixRows::all(), static fn ($row) => $row['op'] === 'message.send');
    $fixture = new MatrixFixture($row, 'member');
    $route = Route::getRoutes()->getByName('chatom.messages.store');
    $controller = $route->getController();
    $proofObservations = ['initial' => MatrixEntries::run($fixture, 'http', 'messages.store')];
    expect($proofObservations['initial'])->toBe('allow');
    $committed = $fixture->snapshot();

    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $proofObservations['controller_replaced'] = $route->getController() !== $controller;
    $proofObservations['after_reset'] = MatrixEntries::run($fixture, 'http', 'messages.store');
    $proofObservations['after_reset_snapshot_unchanged'] = $fixture->snapshot() === $committed;
    expect($route->getController())->not->toBe($controller)
        ->and($proofObservations['after_reset'])->toBe('allow')
        ->and($fixture->snapshot())->toBe($committed);

    $space = app(SpaceDefinitions::class)->get($fixture->space);
    $space->model('member')::query()->where('channel_id', $fixture->channel->getKey())
        ->where('actor_type', $fixture->ref->type)->where('actor_id', $fixture->ref->id)->update(['left_at' => now()]);
    $revoked = $fixture->snapshot();
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $proofObservations['revoked'] = MatrixEntries::run($fixture, 'http', 'messages.store');
    $proofObservations['revoked_snapshot_unchanged'] = $fixture->snapshot() === $revoked;
    expect($proofObservations['revoked'])->toBe('deny:channel_not_found')
        ->and($fixture->snapshot())->toBe($revoked);
    ConformanceProofControl::verify('tests/Integration/Security/AuthorizationMatrixCoverageTest.php::uses current operation authority after resetting a cached HTTP controller and still refuses revoked membership', 'authorization-matrix-entry/v1', [
        ...$proofObservations, 'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});

it('rechecks mutable membership at the actual lock boundary before a Forum mutation', function (bool $revoke): void {
    $row = array_find(MatrixRows::all(), static fn ($row) => $row['op'] === 'forum.cast-vote');
    $fixture = new MatrixFixture($row, 'member');
    $preflight = app(ChannelAccess::class)->decide($fixture->space, ChannelId::from($fixture->channel->getKey()),
        $fixture->ref, ChannelAction::InteractWithExtension)->allowed;
    expect($preflight)->toBeTrue();
    $space = app(SpaceDefinitions::class)->get($fixture->space);
    $member = new ($space->model('member'));
    $connection = $fixture->channel->getConnection();
    $depth = $connection->transactionLevel();
    $before = $fixture->snapshot();
    $injected = false;
    DB::listen(static function (QueryExecuted $query) use ($revoke, $fixture, $connection, $depth, $member, &$injected): void {
        if ($injected || ! $revoke || $query->connection !== $connection || $connection->transactionLevel() <= $depth
            || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, $fixture->channel->getTable())) {
            return;
        }
        $injected = true;
        // The public preflight allowed the actor. Change its permission input at the first transactional channel read.
        $connection->table($member->getTable())->where('channel_id', $fixture->channel->getKey())
            ->where('actor_type', $fixture->ref->type)->where('actor_id', $fixture->ref->id)->update(['left_at' => now()]);
    });
    $decision = MatrixEntries::run($fixture, 'php');
    expect($decision)->toBe($revoke ? 'deny:action_not_allowed' : 'allow');

    if ($revoke) {
        expect($injected)->toBeTrue()->and($fixture->snapshot())->toBe($before);
    } else {
        expect($fixture->snapshot())->not->toBe($before);
    }
    ConformanceProofControl::verify('tests/Integration/Security/AuthorizationMatrixCoverageTest.php::rechecks mutable membership at the actual lock boundary before a Forum mutation', 'authorization-lock-boundary/v1', [
        'preflight_allowed' => $preflight, 'revocation_injected' => $injected, 'decision' => $decision, 'state_changed' => $fixture->snapshot() !== $before,
        'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
})->with([false, true]);
