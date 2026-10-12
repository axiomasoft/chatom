<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixEntries;
use Chatom\Tests\Support\Security\MatrixFixture;
use Chatom\Tests\Support\Security\MatrixPolicyCheck;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('security');
dataset('authorization-matrix', MatrixRows::shard(MatrixRows::expand(uploads: false), 0, 4));
// Shards 1 to 3 are the files next to this one.

it('AuthorizationMatrix applies the declared policy without unauthorized side effects', function (array $row, string $entry, string $role, string $expected, ?string $route): void {
    MatrixPolicyCheck::policy($row, $entry, $role, $expected, $route);
})->with('authorization-matrix');

it('AuthorizationMatrix first-party poll obeys the HandlerContract replay rule', function (): void {
    $row = array_find(MatrixRows::all(), static fn ($row) => $row['op'] === 'node.act');
    $fixture = new MatrixFixture($row, 'member');
    $before = $fixture->snapshot();
    expect(MatrixEntries::run($fixture, 'php'))->toBe('allow');
    $after = $fixture->snapshot();
    expect($after)->not->toBe($before)
        ->and(MatrixEntries::run($fixture, 'php'))->toBe('allow')
        ->and($fixture->snapshot())->toBe($after);
});
