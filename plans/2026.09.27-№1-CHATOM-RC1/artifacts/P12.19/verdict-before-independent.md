# Scoped stabilization review P12.19 — 2026-10-09

verdict: findings:2

Initial candidate HEAD: `621ea8af467d8440bfadc5a072e0b836f4ba7689`. Repaired worktree hash: `9d18e8c30b45e93555d8ccf33ac32b80df66824466c3ea98b75981a50a5c4177`.

Scope: public companion declarations/dependency edges, Vue/React registries and factories, public testkit, hybrid realtime/GET and signed cursor surfaces; evidence and limits in [whole-work audit](../audit-work-2026-10-09.md).

| ID | Severity | Classification | Location | Owning item | Outcome |
| --- | --- | --- | --- | --- | --- |
| A04 | major | release-blocking on initial candidate | packages/core/js/core/hydration.ts | P12.16 | Fixed; self-check/regressions, no independent post-fix approval |
| A05 | minor | optional bounded consistency repair | packages/core/js/core/hydration.ts | P12.16 | Fixed; node/reaction regressions |

V1: API manifest/classification plus contracts/AsyncAPI exit0. V2: all core client contexts (315 tests) and all owning client typechecks exit0. V3: this verdict exists. Commands/logs in whole-work audit checks.json.

Formal item start was refused by Task: codex/gpt-6 is implementation, item requires frontier/high. This carrier preserves findings and repairs; it is not a route-certified GREEN approval or a recorded terminal item outcome. P12.19 remains todo.
