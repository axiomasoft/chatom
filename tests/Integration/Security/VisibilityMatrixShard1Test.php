<?php

declare(strict_types=1);

use Chatom\Tests\Support\Security\MatrixRows;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once dirname(__DIR__, 2).'/Support/Security/VisibilityMatrix.php';

// Shard 1 of 4 of the visibility oracle matrix (see VisibilityMatrixTest): parallel workers share the cases.
uses(RefreshDatabase::class);

afterEach(function (): void {
    visibilityMatrixUninstall();
});

beforeEach(function (): void {
    visibilityMatrixBoot($this);
});

it('answers a reader the target is not shown to exactly as if it never existed', function (string $route, string $space, string $status): void {
    visibilityMatrixCheck($route, $space, $status);
})->with(MatrixRows::shard(iterator_to_array(visibilityMatrixCases()), 1, 4));
