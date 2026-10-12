<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixPolicyCheck;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\DatabaseMigrations;

// An upload refuses to run inside a transaction, so these cases need real migrations instead of RefreshDatabase.
// Shard 1 of 4 of the upload matrix (see AuthorizationMatrixUploadTest): parallel workers share the cases.
uses(DatabaseMigrations::class)->group('security');
dataset('authorization-matrix-uploads-shard-1', MatrixRows::shard(MatrixRows::expand(uploads: true), 1, 4));

it('AuthorizationMatrix applies the declared upload policy without unauthorized side effects', function (array $row, string $entry, string $role, string $expected, ?string $route): void {
    MatrixPolicyCheck::policy($row, $entry, $role, $expected, $route);
})->with('authorization-matrix-uploads-shard-1');
