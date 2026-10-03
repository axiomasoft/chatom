# P08 phase validation evidence

The last item runs the broad affected PHP checks once. Successful evidence from earlier phase items is reused where its inputs are unchanged.

- `composer check` and its `composer test`: `checks/composer-check-final.log`, actual exit 0. The root `phpunit.xml` includes both Golden and Arch suites; this run therefore covers the declared golden and architecture carriers as well. No separate repeat is needed for identical tests.
- `composer test:packages`: `checks/package-tests.log`, actual exit 0, all nine package suites and package dependency gates. Includes first-party contract tests.
- `bash scripts/check-clients.sh`: P08.7 `../P08.7-execution/completion.md` and `checks/clients.log`, exit 0. P08.8 adds its successful badge renderer tests/typecheck and docs build (`../P08.8-execution/completion.md`). P08.9 changes PHP core, PHP testkit and the standalone PHP example; it does not change TS/JS clients or their tooling.
- Legacy bridge residue scan: `checks/legacy-residue.log` is empty, absence confirmed; `checks/legacy-residue.exit` is 0. Reaches packages/tests/docs/scripts.
- All first-party plugin contracts and acme-badge contract harness: P08.7/P08.8 execution evidence, plus the current green root/package suites.
- Consumer matrix `cell-php84-l13-sqlite-acme-badge`: `../P08.8-execution/completion.md` and its final consumer-install log, exit 0. Current changes preserve the existing plugin schema/codec and acme-badge wire contracts; the new echo-bot standalone installation is independently green.
- `config:cache` and `chatom:optimize`: current root PluginGraphCacheTest/DefinitionsLoaderTest/PipelineDefinitionsCacheTest and current first-party PluginContractTestCase coverage; new AgentScenario additionally checks optimize and provider validation after cached definitions.

The phase contract heading required a deterministic format repair: the existing Russian heading was normalized to `Phase Contract` after the closure parser reported `no contract-phase block`. The contract contents and product evidence are unchanged; `phase-format-repair.txt` preserves the diagnostic.

No additional phase audit is authorized. The owner requested an independent Grok 4.7 review of this item; runtime phase assurance decides direct closure from green terminal items and the absence of a separately consented phase audit.
