<?php

declare(strict_types=1);

use Chatom\Tests\TestCase;

uses(TestCase::class)->in('Unit', 'Feature', 'Regression', 'Performance', 'Golden');

/**
 * A deterministic, syntactically valid UUID for a runtime-built fixture label (e.g.
 * inside a loop: `fakeId("up-{$i}")`). Every chatom id column is typed per the
 * configured id strategy — uuid7 by default, a native Postgres `uuid` column that
 * validates format strictly, unlike SQLite. For a label known at write-time, prefer
 * inlining its precomputed value as a plain string literal instead of calling this
 * (works in default parameter values too, where a function call is not legal PHP);
 * reach for this helper only when the label is genuinely assembled at runtime.
 */
function fakeId(string $label): string
{
    $hash = md5($label);

    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hash, 0, 8),
        substr($hash, 8, 4),
        substr($hash, 12, 4),
        substr($hash, 16, 4),
        substr($hash, 20, 12),
    );
}
