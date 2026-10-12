<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixPolicyCheck;
use Chatom\Tests\Support\Security\MatrixRows;

// An upload refuses to run inside a transaction, so these cases commit for real: the committed-baseline group puts the
// migrated schema back between tests instead of migrating it again.
pest()->group('security', 'committed-baseline');
dataset('authorization-matrix-uploads', MatrixRows::shard(MatrixRows::expand(uploads: true), 0, 4));
// Shards 1 to 3 are the files next to this one.

it('AuthorizationMatrix applies the declared upload policy without unauthorized side effects', function (array $row, string $entry, string $role, string $expected, ?string $route): void {
    MatrixPolicyCheck::policy($row, $entry, $role, $expected, $route);
})->with('authorization-matrix-uploads');

it('AuthorizationMatrix detects a permissive public Authorizer at the upload caller', function (): void {
    MatrixPolicyCheck::permissiveAuthorizerIsDetected('attachments.upload', 'muted');
});
