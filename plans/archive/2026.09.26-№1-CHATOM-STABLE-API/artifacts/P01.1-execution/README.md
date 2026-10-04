# P01.1 — GREEN (2026-09-27)

D18 platform installed in PHP 8.4.25: Pest 5.2.1, Testbench 11.3.0,
PHPStan 2.2.16. Root and all 10 package manifests validate.
Final suite: 1725 passed, 38 skipped, 6844 assertions; type coverage 99.8%
(equal to P00). Pint (867 files), Rector, PHPStan and sensitivity checks pass.

PHPStan analyses all nine src roots (537 files), level 6 unchanged,
reportUnmatchedIgnoredErrors enabled and HasChatomPanel exception preserved.
Generator output is committed unchanged: one entry/count in attachments
(SweepAttachmentsCommand::$created_at); core, delivery, forum, poll,
presence, push, search, voice each have zero entries/count. Delivery debug
analysis also passes. Baseline growth/new-key controls fail as intended;
reduction passes; malformed input and unknown Git ref fail closed.

Bootstrap baseline comparison uses --baseline-base-file=phpstan-baseline.neon,
then --base=HEAD after the implementation commit, as specified in dossier §4.
Comparing against a ref without the initial baseline intentionally rejects
that addition; the shrink-only guard does not silently bless new baselines.

Known deviations / repairs:
- Owner 2026-09-27 explicitly approved actual-stack dependency repair:
  voice symfony/process ^7.0 -> ^7.0|^8.1 (Pest 5 requires ^8.1).
- Nette Neon ^3.4 added per examples §4: PHPStan's phar does not expose Neon
  through root autoload.
- Test image also needs GD for UploadedFile fixtures, python3 for regression
  runner, and pcntl for crash injection. The original recipe lacked them.
- Updated PHP constraint activates Rector PHP 8.4 changes in 15 core files:
  typed constants preserve values; array_any/array_all preserve short-circuit
  and empty-array semantics; new-expression parentheses removed. Self-review
  found no behavior/contract-value change. Full suite and API snapshot pass.
- Pint excludes plans: immutable historic design/evidence PHP samples were
  the only style violations; production packages/tests/scripts remain checked.
- Fixed regression REG-CH-007 subprocess filter to the actual test description;
  old remove_rejoin selected no test. Assertions are unchanged. PostgreSQL
  regression self-check and sensitivity now pass on an owned disposable DB.
- Exactly two new skips prescribed by P01.1 playbook: frozen P12 candidate gate
  and current-documentation packed-bytes gate, reason 'retired by P02.1'.
  Existing 36 skips remain. No assertions deleted or weakened.
- GATE-DB-GUARD remains the script's existing optional skip: its referenced
  unit test does not exist. Live DB preflight checks are mandatory and passed.

Docker bridge outbound GitHub archive fetches timed out. Host download-only
filled shared var/composer-cache; actual update and all validation ran inside
PHP 8.4. Own PostgreSQL 17/MySQL 8.4 identities passed SELECT 1/exact _test
checks; wrapper cleaned only its own containers, volumes and network.

SafeDirs: owner-authorized project root added to machine allowlist; exact
local hook exception only for the exited named P01 solver container, from
this cwd. Container removed. Those machine settings are not committed.

verification.json and adjacent compact log tails record actual results;
complete raw logs remain in var/p01-validation. P01.2 follows in the same batch.
