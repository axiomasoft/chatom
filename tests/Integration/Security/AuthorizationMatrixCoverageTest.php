<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixRows;

pest()->group('database-free');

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
