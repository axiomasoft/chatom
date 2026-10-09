<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixPolicyCheck;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\DatabaseMigrations;

// An upload refuses to run inside a transaction, so these cases need real migrations instead of RefreshDatabase.
uses(DatabaseMigrations::class)->group('security');
dataset('authorization-matrix-uploads', MatrixRows::expand(uploads: true));

it('AuthorizationMatrix applies the declared upload policy without unauthorized side effects', function (array $row, string $entry, string $role, string $expected, ?string $route): void {
    MatrixPolicyCheck::policy($row, $entry, $role, $expected, $route);
})->with('authorization-matrix-uploads');

it('AuthorizationMatrix detects a permissive public Authorizer at the upload caller', function (): void {
    MatrixPolicyCheck::permissiveAuthorizerIsDetected('attachments.upload', 'muted');
});
