# P06.4 validation

- 19 operations, each committed separately after its affected SQLite and PostgreSQL checks; operation-validations.json links actual commands/results.
- composer check: exit 0, 744 passed / 4 skipped / 4594 assertions; Pint, PHPStan, Rector, API/config and architecture gates passed.
- composer test:packages: exit 0, 1238 passed / 33 skipped; all package dependency gates passed.
- composer test:golden: exit 0, 84 passed / 1 skipped / 1330 assertions; no wire fixture changes.
- Full PostgreSQL Evidence: exit 0, 34 passed / 1 skipped / 175 assertions; disposable PostgreSQL 17, guarded _test database, per-test schemas. The existing SQLite-profile sentinel test skips in the PostgreSQL profile.
- Pipeline graph: 20 IDs, exact stage/phase catalog for all 19 new operations; send golden remains unchanged.
- Agent test uses public Messages API and ActorRef bot:echo, proves origin Agent and common nonmember denial.
- New node-action evidence proves event deferral until outer commit, complete outer rollback, and under-lock denial after concurrent membership removal.
- Original PostgreSQL assertions are preserved. Race actors now classify event creation after their outer commit. New harness attempts, initial broader-check failures and repairs are retained honestly in attempt logs.
- Source transaction inventory: one OutboundIntent staging site; only message.purge retains a service transaction; broad runner->run matches are expected.

The unarchive intermediate static-analysis run found an obsolete view-mapper property; the channel.delete cleanup removed it and final full analysis passed. Final checks include the cleanup and follow-up tests. No result is claimed from the failed intermediate run.

After the initial independent review found the stale pre-lock document, the real edit/action PostgreSQL regression reproduced it (red3) and passed after b4bcee59. The whole Composer check/packages/golden commands all exited 0 again on that correction; PostgreSQL Evidence passed 34 tests, 1 sentinel skip, 175 assertions. Initial and correction evidence are retained in review-initial.md and review-fix.md.
