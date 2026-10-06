# pplx-04 — Performance regression gates in CI on hosted runners

**Tool:** perplexity-web search, 2026-10-06.
**Query:** Best practice for detecting performance regressions in CI on GitHub-hosted runners: noise levels, relative
comparison against base commit in the same job vs stored baseline, threshold percentages, repetitions and median; query
count / EXPLAIN plan regression tests as deterministic alternative

## Answer (condensed)

- No universal noise figure for GitHub runners. Published reference: CodSpeed (2025-07-30) — 4 suites × 100 runs on hosted
  runners, overall CV 2.66% (vendor evidence, workload-specific). MooBench reproduced an apparent regression caused by a
  runner kernel change → cross-job comparisons mix environment drift.
- Use **paired base-vs-candidate in the same job**: build both revisions first, fixed seed/workload/config, warm each, 7–10
  measurement pairs in balanced order (B→C, C→B), sequential not concurrent, reset mutating state between runs, keep every
  raw measurement + SHAs. Gate statistic = **median of paired ratios** (document it; ≠ ratio of medians). Median/MAD for
  unstable results.
- Compare merge-base vs PR head (branch change) — record exact SHAs. Also keep a historical accepted baseline: per-merge
  re-baselining lets small regressions accumulate.
- Thresholds: calibrate with unchanged-code (A/A) comparisons before blocking; combine practical (% slower) and absolute
  (ms) significance, e.g. "≥10% and ≥5 ms slower"; give unstable results an **inconclusive** outcome; never retry until green.
- Query-count contracts are deterministic when the counted scope is controlled (fixtures outside the counter; vary result
  size 1/20/100 to expose per-row queries; assert correctness alongside count). Laravel `expectsDatabaseQueryCount()` is
  exact equality; use a custom scoped counter for "at most N".
- EXPLAIN tests are less timing-sensitive but not fully deterministic (ANALYZE samples, platform-dependent costs): assert
  narrow access-path invariants, never costs or whole-plan snapshots; include the full plan in failure output; prove the
  assertion with a negative control (drop the protected index in an isolated DB).

Sources: codspeed.io/blog/benchmarks-in-ci-without-noise · oceanrep.geomar.de/id/eprint/63315/1/SSP25_paper_9.pdf ·
pyperf.readthedocs.io/en/stable/analyze.html · laravel.com/framework/docs/12.x/database-testing ·
postgresql.org/docs/current/using-explain.html

## Impact

D26 §6: blocking PR gate = deterministic checks (query budgets + plan tests, P11.3); timing gate = same-job paired A/B of
merge-base vs head, 7 balanced pairs, median paired p95 ratio; thresholds ≥ +20% **and** ≥ +5 ms ⇒ fail, MAD-based
inconclusive ⇒ warning (non-blocking); A/A calibration recorded before the timing gate becomes blocking; nightly compares to the
committed accepted baseline (drift detector).
