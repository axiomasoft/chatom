<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixEntries;
use Chatom\Tests\Support\Security\MatrixFixture;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class)->group('security');
dataset('authorization-matrix', MatrixRows::expand());

it('AuthorizationMatrix applies the declared policy without unauthorized side effects', function (array $row, string $entry, string $role, string $expected, ?string $route): void {
    $fixture = new MatrixFixture($row, $role);
    $before = $fixture->snapshot();
    $actual = MatrixEntries::run($fixture, $entry, $route);
    expect($actual)->toBe($expected, $row['why']);

    if (str_starts_with($expected, 'deny:') || ($entry === 'realtime' || ($row['readonly'] ?? false)) || in_array($role, $row['unchanged_roles'][$entry] ?? [], true)) {
        expect($fixture->snapshot())->toBe($before, 'Denied or read-only work must not write messages, outbox, committed receipts, membership, plugin state or files.');
    } elseif (! isset($row['kind']) || in_array($row['op'], ['attachments.upload', 'webhooks.assign-egress-profile', 'worker.agent'], true)) {
        expect($fixture->snapshot())->not->toBe($before, 'Allowed fixture must exercise a real transition.');
    }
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
