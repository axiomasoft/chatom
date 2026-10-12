<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixPolicyCheck;
use Chatom\Tests\Support\Security\MatrixRows;

// An upload refuses to run inside a transaction, so these cases commit for real: the committed-baseline group puts the
// migrated schema back between tests instead of migrating it again.
// Shard 1 of 4 of the upload matrix (see AuthorizationMatrixUploadTest): parallel workers share the cases.
pest()->group('security', 'committed-baseline');
dataset('authorization-matrix-uploads-shard-1', MatrixRows::shard(MatrixRows::expand(uploads: true), 1, 4));

it('AuthorizationMatrix applies the declared upload policy without unauthorized side effects', function (array $row, string $entry, string $role, string $expected, ?string $route): void {
    MatrixPolicyCheck::policy($row, $entry, $role, $expected, $route);
})->with('authorization-matrix-uploads-shard-1');
