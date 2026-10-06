<?php

declare(strict_types=1);

use Chatom\Tests\Performance\QueryPlan\PlanCatalog;

/**
 * The "Query to index" table of docs/reference/data-model.md as `(query, table, index)` triples, one per index.
 *
 * @return list<string>
 */
function docsQueryIndexTriples(): array
{
    $markdown = (string) file_get_contents(dirname(__DIR__, 3).'/docs/reference/data-model.md');
    preg_match('/^## Query to index\s*$(.*?)(?=^## )/ms', $markdown, $section);
    $triples = [];

    foreach (explode("\n", $section[1] ?? '') as $line) {
        if (preg_match('/^\|\s*(?!Query\b)(?!---)([^|]+?)\s*\|\s*`([^`]+)`\s*\|\s*(.+?)\s*\|$/', $line, $match) !== 1) {
            continue;
        }

        preg_match_all('/`([^`]+)`/', $match[3], $indexes);

        foreach ($indexes[1] as $index) {
            $triples[] = $match[1].' | '.$match[2].' | '.$index;
        }
    }

    sort($triples);

    return $triples;
}

/** @return list<string> */
function catalogQueryIndexTriples(): array
{
    $triples = [];

    foreach (PlanCatalog::rows() as $row) {
        if (($row['docs'] ?? true) !== false) {
            $triples[] = $row['row'].' | '.$row['table'].' | '.$row['index'];
        }
    }

    sort($triples);

    return $triples;
}

it('reads the docs table', function (): void {
    expect(docsQueryIndexTriples())->toContain('Channel history by position | messages | channel_position_unique');
});

it('keeps every docs row covered by the catalog and every catalog row documented', function (): void {
    $docs = docsQueryIndexTriples();
    $catalog = catalogQueryIndexTriples();

    expect(array_values(array_diff($docs, $catalog)))->toBe([], 'docs rows without a plan test')
        ->and(array_values(array_diff($catalog, $docs)))->toBe([], 'plan tests without a docs row');
});

it('lets a pending row point at P11.4 only, with a reason, and no owner exactly when pending', function (): void {
    foreach (PlanCatalog::rows() as $row) {
        $label = $row['row'].' ['.$row['index'].']';

        if (isset($row['pending'])) {
            expect($row['pending'])->toStartWith('P11.4: ', $label);
            expect(strlen($row['pending']))->toBeGreaterThan(20, $label);
        }

        if ($row['probe'] === null) {
            expect($row['pending'] ?? null)->not->toBeNull($label.': a row without an owner must be pending');
        }
    }
});

it('allows a MySQL skip only on order rows and only with a reason', function (): void {
    foreach (PlanCatalog::rows() as $row) {
        $label = $row['row'].' ['.$row['index'].']';

        if ($row['mysql'] === 'natural') {
            continue;
        }

        expect($row['mysql'])->toStartWith('skip-small: ', $label);
        expect(strlen($row['mysql']))->toBeGreaterThan(30, $label);
        expect($row['kind'])->toBe('order', $label.': filter rows must pass the natural choice');
    }
});

it('names each index once per query and uses only known kinds', function (): void {
    $seen = [];

    foreach (PlanCatalog::rows() as $row) {
        $key = $row['row'].'|'.$row['index'];

        expect($seen)->not->toHaveKey($key);
        expect($row['kind'])->toBeIn(['filter', 'order']);
        $seen[$key] = true;
    }
});
