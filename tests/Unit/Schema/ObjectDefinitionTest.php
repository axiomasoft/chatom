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
    ["score >= '-1'::integer", 'score >= -1'],
    ['score >= -(1)', 'score >= -1'],
    ["state IN ('b', 'a')", "state IN ('a', 'b')"],
    ["state <> ''", "state <> ''"],
    ['(a > 0) AND (b > 0)', '(a > 0 AND b > 0)'],
]);

it('proves PostgreSQL ANY rewrites only with safe typed text coercions', function (): void {
    $columns = ['state' => ['type' => 'string']];
    expect(ObjectDefinition::check("((state)::text = ANY ((ARRAY['b'::character varying, 'a'::character varying])::text[]))", $columns))
        ->toBe(ObjectDefinition::check("state IN ('a', 'b')", $columns));
    expect(ObjectDefinition::check("state::text = 'a'", ['state' => ['type' => 'integer']]))->toBeNull()
        ->and(ObjectDefinition::check("state IN ('a')", $columns))->not->toBe(ObjectDefinition::check("state IN ('a', 'b')", $columns))
        ->and(ObjectDefinition::check('a >= 0 AND b >= 0'))->not->toBe(ObjectDefinition::check('a >= 0 OR b >= 0'));
});

it('refuses everything outside the narrow grammar', function (string $sql): void {
    expect(ObjectDefinition::check($sql))->toBeNull();
})->with([
    'cast' => ['(score)::integer >= 0'],
    'function' => ['length(name) > 0'],
    'uppercase quoted identifier' => ['"Score" >= 0'],
    'collation' => ["state COLLATE c = 'a'"],
    'subquery' => ['score IN (SELECT score FROM other)'],
    'comment' => ['score >= 0 /* operator note */'],
    'decimal literal' => ['score >= 0.5'],
]);
