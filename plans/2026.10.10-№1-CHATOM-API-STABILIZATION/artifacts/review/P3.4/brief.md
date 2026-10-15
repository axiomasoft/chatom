# Read-only code review: chatom item P3.4 (analysis only)

Review the diff of commits 23f5942e and 4f48abe3 (`git show --stat 23f5942e`, `git show 23f5942e -- <path>`) in /home/vostrikov/projects/packages/chatom.

Item: move packages/{broadcasting,presence,search} into packages/core/src/{Broadcasting,Presence,Search} (FQCN unchanged);
`*Plugin` closed to `Chatom\<Zone>\Internal\<Zone>Plugin`; `*ServiceProvider` retired; ChatomServiceProvider always registers
the three plugins; new `Chatom\Http\Enums\EndpointGroup` + `chatom.route.endpoints` (default []) gating routes in
packages/core/routes/endpoints/{presence,typing,search}.php; `chatom-broadcasting.max_payload_bytes` -> `chatom.broadcasting.max_payload_bytes`;
tests moved to packages/core/tests/{Broadcasting,Presence,Search}; generated contracts/manifests/fixtures updated.
The plan item is plans/2026.10.10-№1-CHATOM-API-STABILIZATION/phases/P3/P3.4.json (scope, rules, guidance); decisions D8, D9, D31 are in plans/.../decisions/.

HARD CONSTRAINT: this is a code ANALYSIS only. Do NOT run long jobs: no scripts/t, no pest/phpunit suites, no phpstan, no pint, no composer install/update,
no docker, no generators (scripts/generate-*, build-contracts). Only read files and use cheap commands (git show/diff/log, grep, rg, sed, php -l, jq).
Do not write or modify any file.

Focus, in this order:
1. Correctness of ChatomServiceProvider changes: Plugins::add timing vs RuntimeDefinitions resolution, route registration with cached routes, endpoint group handling, boot order.
2. Config/identity: RouteSection/RouteSettings (`endpoints`), BroadcastingSection key change, env name, config schema, stale `config:cache` behaviour, unknown group handling.
3. Behavioural regressions for existing hosts: default presence=cache / search=database now always applied (plugin `default: true`), plugin ids, driver names, stage ordering, outbox consumer registration, disabled-plugin path (`chatom.plugins.disabled`).
4. Leaks of the removed packages: stale references (docs, scripts, CI, composer, fixtures), FQCN or autoload duplicates, tests that silently stopped covering something (moved tests, deleted BootTest/MigrationTest, changed expectations).
5. Public API surface: RouteSettings constructor change, EndpointGroup [Api], php-api.json/transition-map rows, anything that contradicts type-map/upgrade-map in the plan knowledge files.
6. Anything risky in the generated artifacts (openapi component renaming to core__*, TS types, config-schema).

Output: a numbered list of findings, most severe first. For each: file:line, one-sentence defect, the concrete failure scenario, and either a cheap command output proving it
or the label "plausible (no repro, long run needed)". End with a one-line verdict. Do not pad with style nits.
