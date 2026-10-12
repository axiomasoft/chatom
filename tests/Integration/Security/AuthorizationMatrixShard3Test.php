<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixPolicyCheck;
use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\RefreshDatabase;

// Shard 3 of 4 of the authorization matrix (see AuthorizationMatrixTest): parallel workers share the cases.
uses(RefreshDatabase::class)->group('security');
dataset('authorization-matrix-shard-3', MatrixRows::shard(MatrixRows::expand(uploads: false), 3, 4));

it('AuthorizationMatrix applies the declared policy without unauthorized side effects', function (array $row, string $entry, string $role, string $expected, ?string $route): void {
    MatrixPolicyCheck::policy($row, $entry, $role, $expected, $route);
})->with('authorization-matrix-shard-3');
