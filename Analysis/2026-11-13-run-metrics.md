# Initial CI metrics, 2026-11-13

Historical scope: the four commits `45739391`, `40c49e7e`, `d3dac2de`, and `bd1b0df6`,
starting at `main` revision `909d11e1` and ending at `bd1b0df6`. The notes were added in
`810f1eff`. Statements below about the before/after trees refer only to those revisions.

Those four commits did not change `packages/*/src`, application behavior, the PHP API or schema.
Later commits and the acceptance repairs do change those surfaces. In particular, server jobs
subsequently began selecting a subset of the root suite, and their invalid multiple-path parallel
invocation was repaired during acceptance. See [acceptance.md](acceptance.md) for current evidence
and [proposals.md](proposals.md) for the disposition of the original deferred notes.

## The four commits

| Commit | Change | Basis |
| --- | --- | --- |
| `45739391` | Test PostgreSQL 18 and MySQL 9.7, remove PostgreSQL 17/MySQL 8.4 cells. | The branch narrowed its declared support matrix to the qualified current families. PostgreSQL 19 was still a release candidate; MySQL 26.10 is a separate innovation line. |
| `40c49e7e` | Run the SQLite suite on four workers. | The server lanes already used four workers; local `composer test` used eight. Four workers are not evidence of a measured fourfold speedup. |
| `d3dac2de` | Run package suites beside each root server job. | Package phpunit files inherit the job's database engine. The owning suites remain, but their installs and runs no longer precede the root suite in the same job. |
| `bd1b0df6` | Remove repeated lint and mutation commands. | `check-clients.sh` already ran package lint; `test-quality-sensitivity.sh --p12-only` already ran `MutationPlanTest` and `MutationReportTest`. |

The platform premise was independently checked during acceptance against the
[PostgreSQL release announcement](https://www.postgresql.org/about/news/postgresql-187-1712-1616-1520-1425-and-19-rc-2-released-3442/)
and the [MySQL release-family documentation](https://dev.mysql.com/doc/refman/26.10/en/which-version.html).
It does not establish that this repository's server tests passed.

## Structure before the four commits

Counted from `909d11e1:.github/workflows/ci.yml` and the seven package manifests.

| Work | Resolved cells |
| --- | --- |
| SQLite root suite, PHP 8.4 and 8.5 | 2, one process each |
| Root suite on a server | 4: PostgreSQL 17/18 and MySQL 8.4/9.7, four workers per cell |
| Owning package suites | 35: seven SQLite plus seven inside each of four server cells |
| Coverage | 1 additional full SQLite suite |
| Server package-loop commands | 2 workflow definitions, expanded across four matrix cells; each runs seven packages |

The server matrix ran in parallel, so its wall time was the slowest cell, not their sum.
Each cell ran package installs and suites before the root suite. An existing workflow comment
recorded 323 seconds for a root server suite on tmpfs and 712 seconds on disk. These are an
older measurement of that server run, not a before/after measurement of this branch.

## Structure at `bd1b0df6`

| Work | Resolved cells | Difference |
| --- | --- | --- |
| SQLite root suite, PHP 8.4 and 8.5 | 2, four workers each | Same cells, more workers |
| Full root server suite | 2: PostgreSQL 18 and MySQL 9.7 | Two fewer server cells, 50% |
| Owning package suites | 21: seven per engine | Fourteen fewer cells, 40% |
| Coverage | 1 | Unchanged |
| Package loops inside root server jobs | 0 | Separate package matrix jobs |

Full root-suite invocations, including coverage, were seven before and five at that revision:
two SQLite, one coverage, and either four or two server runs. The reduction is two invocations
out of seven, about 29%. This count is not the count of full root runs in the final branch:
the later server selector intentionally omits static tests already covered on SQLite.

## What the counts establish

Removing two server cells reduces repeated work. Because the removed cells ran beside the
retained cells, their removal alone does not prove a shorter critical path. Moving each
package to a separate job allows package and root work to overlap after their prerequisites
finish. Actual wait time also depends on runner availability, installs and the lint dependency.

No before/after timing was collected for the four commits. No percentage reduction in wall
time, CPU time or billed CI minutes follows from these counts. SQLite workers each build
process state and a schema, so worker count is not a measured speedup either.

## What remained at that historical revision

- Schema catalog tests recognized PostgreSQL 17/18 and MySQL 8.4, so the MySQL 9.7 catalog
  proofs skipped. Acceptance later extended the predicates and requires a real 9.7 run.
- Forum and voice-message tests ran under the root bootstrap and their package bootstrap.
  Those distinct compositions were retained.
- Coverage remained a separate full SQLite execution. PHP 8.4/8.5 and Node 22/24 remained.
- JS quality still overlapped the full client script. Later commits introduced `--after-quality`
  and reused the Node 24 lint-job checks; that overlap is not an outstanding proposal now.
- The bench stand and published capture remained PostgreSQL 17. Actions bench jobs used 18.
  The recorded capture was not relabelled or remeasured.
- Local server defaults became `postgres:18` and `mysql:9.7`.

## Validation recorded by the original author

The original note reported focused checks on PHP 8.4.27: support-matrix positive/negative
controls, `SupportMatrixTest`, `DbTestEnvironmentTest`, `CiDbWorkersTest`, `CiGateTest`,
`RenderEnvelopeTest`, and tag/quality-only release-gate cases. It explicitly did not report
full suites, package suites or a live database run. That report is historical evidence of
those focused checks only; current qualification belongs in [acceptance.md](acceptance.md).
