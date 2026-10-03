# P08.7 completion

GREEN. Six abstract PHPUnit-compatible contract suites ship in `Chatom\Testkit\Contracts`, with provider/factory hooks and no required companions. All eight first-party plugins adopt the plugin suite; image, voice-message, poll and core link-card adopt the node suite. Real poll actions cover replay/authorization and viewer projections; forum.create-topic covers an authenticated actor denied by the creator role, including an unchanged whole-database snapshot. Smoke fixtures also exercise a real v1→v2 upgrade and a successful stage fact.

All ten audit checks have negative controls in ContractSensitivityTest. Twelve subprocess cases check exit 1 and the relevant diagnostic, including LeakyPlugin namespace drift and BrokenCodecNode payload loss. Both handler and operation authorization are controlled, and the stage suite has a broken-fact control. Fixtures live outside the normal test directories.

The generated `nodes.json` manifests cover core and all eight plugin owners. The generator boots all first-party providers, reads their compiled graph and supports --check in composer check. JS testkit loads only the chosen Vue/React test peers, renders the normal content walker, supplies missing/future node standing, provides fresh wire fixtures and compares both directions of node versions. Interactive tests can inject a fake chat; the default refuses network calls. Six JS tests cover both adapters and all first-party factories. Plugin documentation and the generated API reference were updated.

## Validation

- `composer check`: exit 0, Pint/PHPStan/Rector and generated gates green; 1046 passed, 37 environment-specific skips, 5118 assertions. PHPStan now includes the new testkit contracts. See `checks/composer-check.log`.
- Full package suites: attachments 187, broadcasting 16, core 503, forum 251, poll 23, presence 77, search 29, voice-message 59, webhooks 86 passed (1231 total, 33 environment-specific skips). The first package runner stopped at the testkit dependency gate; an explicit phpunit/phpunit requirement repaired it. Previously successful full suites were retained; the remaining two full suites and dependency gates resumed. `CHATOM_TEST_SUITE=Contract composer test:packages` then exited 0, with every package's dependency gate green and 53 contracts passing. See initial/resume/package-contract logs and the explicit provenance in `check-results.json`.
- PostgreSQL: all eight first-party Contract suites passed (49 tests), with zero full schema doctor findings for two independent bigint/UUIDv7 spaces. The own ephemeral database/container were preflighted and removed. SQLite's full-definition/identity limitations remain explicit in the harness and docs. See `checks/postgres-contracts.log`.
- Testkit sensitivity and positive smoke: 17 passed, including all 12 intentionally broken subprocess suites. The final root run repeats these checks against final PHP sources. See `checks/contract-sensitivity.log` and `checks/composer-check.log`.
- `scripts/check-clients.sh`: exit 0, all builds/typechecks/tests, including six testkit tests; `pnpm -r lint:package`: exit 0 for all packages. See client and package-lint logs.
- `generate-node-manifest.php --check` is green inside composer check; nine owner manifests generated. `git diff --check` is clean.

## Ancillary fixes and limits

The PostgreSQL poll contract exposed an existing core extension-action bug: a receipt delivery intent exceeded varchar(64), differed from the actual outbox event ID and could collide across node actions. ApplyNodeAction and NodeActionReceipts now use the same `extension.updated:<operation UUID>` ID. A real poll contract asserts bounded matching receipt/outbox IDs and distinct IDs for separate writes. Schema and wire shapes are unchanged.

Contract testsuite discovery was added to each package phpunit.xml. The config-cache contract gets one exact-file exception in the raw-config architecture gate because it snapshots/reloads the isolated test repository. The glossary gate preserves only the existing attachment wire discriminator `type: "voice"` in two new React lines; new API properties use the canonical `nodes` term. CSS, npm ownership and testkit framework peers follow the first-party packaging conventions from P08.6.

Heavy independent review is deferred per the owner. Future review should assess reusable contract fixture coverage, the documented SQLite proof boundary, and client renderer/interaction lifecycle behavior. P08.8/P08.9 remain outside this authorized workset.
