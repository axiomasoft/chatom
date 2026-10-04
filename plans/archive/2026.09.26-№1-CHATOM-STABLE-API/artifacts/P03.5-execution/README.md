# P03.5 execution — GREEN

Generated product-only glossary data, deterministic pruned scanner, two tests (8 assertions), and GATE-GLOSSARY sensitivity control. Live scan is empty. The fixture reports exactly A01 at line 7 plus G07/S02 at line 9. Further controls prove precise rule/path/substring preservation, new same-rule and different-rule violations alongside accepted external inputs, binary skipping and dependency-directory pruning.

D42 carries bounded executable acceptance corrections under the existing owner delegation. D41's non-domain predicates are generated into JSON; `allow` remains empty. G10–G27 remove the observed glossary synonyms through the existing rename tool; the generator retains these extra rules. V09/V10 also cover PHP comments. Scalar identifiers are described as identifiers, without adding ActorRef behavior. Golden rename input metadata is excluded; Golden actuals remain scanned. Scanner/test/sensitivity code is scanned.

Validation: JSON generator --check exit 0; GlossaryTest 2 passed; complete sensitivity exit 0; Composer check exit 0 (lint, PHPStan, Rector, 610 passed / 4 PostgreSQL-only skips / 3950 assertions). Node 24.12.0 / pnpm 12.6.0 recursive typecheck, tests and build pass. Isolation is the established APP_ENV=testing SQLite :memory: package/root harness; no server database was touched. Existing DB-GUARD sensitivity skip is preserved and visible.

Self-check: shipped PHP source/config executable token comparisons differ only in two CLI option help descriptions (RepairCommand, RedriveCommand); option identifiers and behavior are unchanged. Client changes are descriptions/comments and mock display text, not exports or wire shapes. Matching MySQL known-RED test descriptions change with their tests; counts/owners are unchanged. No baseline suppression is added. Plan-lint has zero new findings and the same three foreign baseline findings as admission.

All final logs are retained here. Sensitivity initially needed rg in the disposable PHP 8.4 container; copying the existing static rg binary repaired the environment and the complete rerun passed. No product workaround was added.
