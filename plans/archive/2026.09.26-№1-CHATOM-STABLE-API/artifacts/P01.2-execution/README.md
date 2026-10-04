# P01.2 — execution GREEN

All nine source packages have independent Composer manifests, local vendors,
Testbench boot checks and dependency analysis. `composer test:packages` discovers
packages from `packages/*/src` and fails on installation, test or analysis failure.
The metapackage remains validation-only.

## Validation

- PHP 8.4.25 container, Pest 5.2.1, Testbench 11.3.0, analyser 1.8.4.
- Each package: Composer validate, fresh local vendor installation, boot/migration
  tests and dependency analysis pass in a disposable source copy with no root
  vendor or autoloader. The copy matches every delivered harness input byte.
- 22 package tests, 38 assertions, no skipped package tests. Root aggregator passes.
- Root suite: 1725 passed, 38 existing skips, 6855 assertions; type coverage 99.8%.
  P01.2 adds no skips and changes no existing tests or production source.
- Pint: 908 project files, including 41 harness PHP files; nested package vendors
  are excluded. PHPStan: all 537 production files pass with the unchanged baseline.
  Rector, Composer validation of root/full, shell syntax and diff whitespace pass.
- Voice cannot autoload the forum provider; poll cannot autoload the voice provider.
- Removing `illuminate/support` from poll in a copy fails with a shadow dependency
  for `Illuminate\Support\ServiceProvider`. An additional source reference to
  undeclared `Illuminate\Cache\Repository` also fails. Neither control modifies
  production inputs.
- Every PHP container command first proves the disposable PostgreSQL `_test`
  target and SELECT 1. Package tests explicitly use their own SQLite memory
  connection. Wrappers remove only their own resources.

Machine results and full raw-log hashes are in [verification.json](verification.json).
Committed log tails are in `logs/`; raw logs remain in ignored `var/p012-validation/`.

## Dependency findings

`verification.json` records each added/removed production dependency. Actual
Illuminate, Carbon, Ramsey UUID, Symfony and extension usages are declared directly.
Core and forum directly use Foundation classes, so they declare `laravel/framework`
with the same supported `^12.0|^13.0` range. No source classes or package names move.

Unused `illuminate/queue` in core and `illuminate/contracts` in forum, poll, push and
voice were removed after both analysis and source inspection confirmed no actual
usage. Attachments retains contracts because its Filesystem PHPDoc uses that type.

## Known deviations and narrow exceptions

1. Testbench installs `laravel/framework`, whose replacement of Illuminate packages
   causes analyser 1.8.4 to report false framework shadows and unused components.
   Each standalone configuration uses the installed analyser's own usage extraction
   and public result API, resolves Illuminate classes by their actual framework
   source path and rejects missing or development-only production components.
   Only verified component usage gets an unused-dependency exception. The physical
   framework shadow is ignored after that check; Laravel application helpers are
   supplied by the host. No global error category or unknown-class regex is disabled.
   This configuration is local to each independently installable package.
2. Direct `orchestra/testbench-core` development requirements reflect the TestCase
   and WithWorkbench imports; relying only on transitive Testbench hid those usages.
3. Explicit fresh-migration checks live in `Feature/MigrationTest.php` under the
   same package harness. Boot checks use RefreshDatabase where migrations exist;
   fresh-migration checks use a separate memory application without that trait's
   transaction. Calling `migrate:fresh` inside its transaction fails on Laravel 13's
   SQLite VACUUM. The explicit exit-status and table assertions remain intact.
4. Core boots without attachments, so no temporary core development dependency is
   needed. Core and forum each ignore only the exact existing F01 symbol
   `Chatom\Models\Attachments\Attachment`, verified against surface-catalog.json.
   Both configurations mark it `P02.4: remove`.
5. Other exact unused exceptions: attachments' `illuminate/contracts` (Filesystem
   PHPDoc); push's core host requirement (bootstrap has no direct core type yet);
   voice's attachments requirement (pipeline integration through a core contract).
   Unmatched ignores stay enabled.
6. To work around Docker bridge archive download timeouts, Composer downloads are
   cached on the host. Actual installation and all acceptance checks run in PHP 8.4
   containers. The fresh copy starts without package vendors or lockfiles; host
   download-only resolution then supplies lockfiles and cached archives. The owner
   worktree is preserved instead of executing `git clean -xfd` there.

P01.1 and P01.2 complete authorized B01-A. The next recommended item is P01.3;
it has not been started.
