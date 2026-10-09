<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Authorization\Contracts\Authorizer;
use Mockery;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Matrix checks shared by the transactional suites and the upload suite. An attachment upload refuses to run inside a
 * transaction, so its cases cannot sit in a RefreshDatabase test and live in a suite with real migrations instead.
 */
final class MatrixPolicyCheck
{
    public static function isUpload(array $row): bool
    {
        return $row['op'] === 'attachments.upload';
    }

    public static function policy(array $row, string $entry, string $role, string $expected, ?string $route): void
    {
        $fixture = new MatrixFixture($row, $role);
        $before = $fixture->snapshot();
        $actual = MatrixEntries::run($fixture, $entry, $route);
        expect($actual)->toBe($expected, $row['why']);

        if (str_starts_with($expected, 'deny:') || ($entry === 'realtime' || ($row['readonly'] ?? false)) || in_array($role, $row['unchanged_roles'][$entry] ?? [], true)) {
            expect($fixture->snapshot())->toBe($before, 'Denied or read-only work must not write messages, outbox, committed receipts, membership, plugin state or files.');
        } elseif (! isset($row['kind']) || in_array($row['op'], ['attachments.upload', 'webhooks.assign-egress-profile', 'worker.agent'], true)) {
            expect($fixture->snapshot())->not->toBe($before, 'Allowed fixture must exercise a real transition.');
        }
    }

    public static function permissiveAuthorizerIsDetected(string $operation, string $role): void
    {
        $row = array_find(MatrixRows::all(), static fn ($row) => $row['op'] === $operation);
        $fixture = new MatrixFixture($row, $role);
        expect(MatrixEntries::run($fixture, 'php'))->toBe(MatrixRows::expected($row, 'php', $role));
        $permissive = Mockery::mock(Authorizer::class);
        $permissive->shouldReceive('can')->andReturnTrue();
        $permissive->shouldReceive('authorize')->andReturnNull();
        app()->instance(Authorizer::class, $permissive);
        $before = $fixture->snapshot();
        $actual = MatrixEntries::run($fixture, 'php');
        expect($actual)->toBe('allow')->and($fixture->snapshot())->not->toBe($before);
        expect(fn () => expect($actual)->toBe(MatrixRows::expected($row, 'php', $role)))
            ->toThrow(AssertionFailedError::class);
    }
}
