# P08.9 — execution evidence

Executor: `codex/gpt-6.1-sol/high`; admitted owner invocation: `$ task:plan-run 2026.09.27-№1-CHATOM-RC1 P08.9`.

## Implementation

Agent SPI registration and validation, immutable after-commit trigger stage, four built-in trigger policies, unique queued handler jobs, bounded agent-origin chains and loop metric. Reply send/draft use existing membership/pipeline/receipt authorization; revise uses optimistic edits and is confined to the reply's own message ids. Queued triggers retain the original typed identities, message and space. Deterministic reply receipts suppress repeated sends.

Standalone `examples/echo-bot` owns `bots`, exercises `users.id=1` beside `bots.id=1`, and shares the reusable `AgentScenario` with root tests. Configuration compilation validates agent providers even with cached definitions. Public API/pipeline references and golden pipeline snapshots were regenerated. `docs/advanced/agents.md` is linked from the sidebar.

## Validation

Actual runtime: PHP 8.4.1. `PHP84` in the plan denotes the PHP 8.4 runtime, supplied by `php8.4`/the Composer interpreter here.

| Carrier | Actual evidence | Result |
|:--|:--|:--|
| Agent/affected tests | `checks/affected-tests.log` | exit 0; 19 passed, 107 assertions (Agents + glossary/config architecture + pipeline tests) |
| Standalone install | `checks/example-install.log` | exit 0; `COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install -q --no-interaction --no-progress` |
| Standalone tests | `checks/example-tests-final.log` | exit 0; 10 passed, 38 assertions |
| Composer check | `checks/composer-check-final.log` | exit 0; lint, PHPStan, Rector, generators/claims and root test suite green |
| Root Composer test | same `composer check` execution, its `composer test` child | 1062 passed, 37 skipped, 5182 assertions |
| Package test suites | `checks/package-tests.log` | exit 0; 9 suites, 1231 passed, 33 skipped; package dependency scans green |
| API manifest | `checks/api-manifest.log` | exit 0; 3 passed, 23 assertions |

Each log has an adjacent `.exit` with the actual exit. The earlier failed `checks/composer-check.log` is retained as repair history; glossary text, testkit config access and golden snapshots were repaired before the final successful check. Conditional infrastructure skips do not claim PostgreSQL/MySQL execution.

## Limits

The commit/dispatch gap is documented: no durable agent inbox is added. Retry body/order must be deterministic; changing intermediate edits and external handler effects have no exactly-once guarantee. Draft is an ordinary send, not native streaming. Typed text mentions do not change the document/wire schema owned by P10.1.

## Independent review

Owner-selected `xai/grok-4.7`, high effort, fresh context, read-only packet and no tools. Packet: `grok-review-packet.md`; raw result: `grok-review.json`. review: xai/grok-4.7 GREEN

The first CLI attempt ended at the turn cap without a verdict (exit 1); its raw output is retained in `grok-review-attempt1.json`. The same independent context resumed with supplemental queue/persistence sources and produced the final review. Actual reported model: `grok-4.7-build`, selected through `grok-4.7`; provenance is preserved in `grok-verdict.json`. No product files were changed by the reviewer.

## Closure

write-site: pre_mutation: allow · pre_final: allow

P08.9 is closed-green. All nine P08 items are GREEN; the runtime phase assurance and close gate allow direct close. P08 is closed-green inline, with `phases/P08/P08.closed.md`, a phase terminal journal pair and `phase-validation.md`. No additional phase audit was admitted. The Phase Contract heading was normalized after an actual closure-parser diagnostic; contents were preserved.

Authorized scope P08.9 and its eligible phase closure is complete. The next design is a recommendation and is not executed. Foreign worktree/index changes remain preserved.
