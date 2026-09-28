<?php

declare(strict_types=1);

use Chatom\Forum\Votes\Internal\Services\WilsonScore;

/**
 * Slice forum-3 (votes) — pins the Wilson 80% lower-bound evaluator (the comment-best
 * ranking key, z = 1.281551565545) to EXACT numbers. A pure evaluator, no DB, so this
 * lives in Unit. The persisted-equals-service tie is asserted in the Feature suite
 * (the vote write recomputes and stores exactly this value).
 *
 * Reference values were computed independently from the published formula
 *   wilson = (p + z²/2n − z·√(p(1−p)/n + z²/4n²)) / (1 + z²/n),  p = up/n, n = up + down
 * and pinned to a tiny epsilon so a regression in the formula (a dropped term, a wrong
 * z) fails loudly.
 */
it('returns 0.0 with no evidence (n = 0)', function (): void {
    expect((new WilsonScore)->lowerBound(up: 0, down: 0))->toBe(0.0);
});

it('returns the exact 80% lower bound for a fixed 9/1 case', function (): void {
    // n = 10, p = 0.9, z = 1.281551565545.
    expect((new WilsonScore)->lowerBound(up: 9, down: 1))
        ->toBeGreaterThan(0.717555698609 - 1e-9)
        ->toBeLessThan(0.717555698609 + 1e-9);
})->note('reference 0.717555698609624 from the Wilson formula at z=1.281551565545');

it('returns the exact 80% lower bound for a fixed 50/3 case', function (): void {
    // A second pinned numeric case (n = 53) so two independent inputs guard the formula.
    expect((new WilsonScore)->lowerBound(up: 50, down: 3))
        ->toBeGreaterThan(0.887847873439 - 1e-9)
        ->toBeLessThan(0.887847873439 + 1e-9);
})->note('reference 0.887847873439325 from the Wilson formula at z=1.281551565545');

it('ranks strong evidence above a single up-vote (the plan invariant)', function (): void {
    $wilson = new WilsonScore;

    // A lone up-vote (1/0) must NOT outrank 50/3 — the whole point of the lower bound.
    expect($wilson->lowerBound(up: 1, down: 0))
        ->toBeLessThan($wilson->lowerBound(up: 50, down: 3))
        // ...and 9/1 sits between them.
        ->and($wilson->lowerBound(up: 9, down: 1))
        ->toBeGreaterThan($wilson->lowerBound(up: 1, down: 0))
        ->toBeLessThan($wilson->lowerBound(up: 50, down: 3));
});

it('exposes the 80% z-score as the single-source constant', function (): void {
    expect(WilsonScore::Z)->toBe(1.281551565545);
});
