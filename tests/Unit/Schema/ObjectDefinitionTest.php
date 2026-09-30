<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Services\ObjectDefinition;

it('normalises the one supported CHECK grammar', function (string $sql, string $normalised): void {
    expect(ObjectDefinition::check($sql))->toBe($normalised);
})->with([
    ['score >= 0', 'score >= 0'],
    ['(score >= 0)', 'score >= 0'],
    ['((score<>-1))', 'score <> -1'],
    ['`score` <= 10', 'score <= 10'],
    ['"score" = 3', 'score = 3'],
]);

it('refuses everything outside the narrow grammar', function (string $sql): void {
    expect(ObjectDefinition::check($sql))->toBeNull();
})->with([
    'cast' => ['(score)::integer >= 0'],
    'in list' => ["state IN ('a', 'b')"],
    'function' => ['length(name) > 0'],
    'boolean logic' => ['a > 0 AND b > 0'],
    'interior grouping' => ['(a > 0) AND (b > 0)'],
    'uppercase identifier' => ['Score >= 0'],
    'string literal' => ["state = 'a'"],
    'decimal literal' => ['score >= 0.5'],
]);
