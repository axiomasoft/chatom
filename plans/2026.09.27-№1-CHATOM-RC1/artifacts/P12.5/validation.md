# P12.5 validation

Date: 2026-10-08. Source revision: `b7c9a2b705f9a2db3218516c81a425d5df8fcb56` plus the scoped files/digests in `candidate-files.json`. Node 24.12.0; pnpm 12.6.0; Knip 6.40.0; Vitest/coverage-v8 2.1.9; Istanbul 3.2.2.

| Check | Actual command | Exit |
| --- | --- | --- |
| V1 | `pnpm lint && pnpm typecheck && pnpm lint:packages` | 0 |
| V2 | `pnpm exec knip --config knip.config.ts` | 0 |
| V3 | `pnpm build && node scripts/js-quality.mjs public-types` | 0 |
| V4 | `node scripts/js-quality.mjs coverage` | 0 |
| V5 | `node --test tests/Quality/js-quality.test.mjs && bash scripts/check-clients.sh && pnpm size` | 0 |

Each check has a timestamped JSON evidence carrier and hashed raw log alongside this report. V5 includes all public-types/finalizer/coverage/Knip negative controls through js-quality.test.mjs, existing wire generation and AsyncAPI checks, all client and application/example tests, publint/attw, packed consumers and size gates. No PHP code changed; Composer checks are outside this affected JS scope.

| Owner | Runtime files | Lines/statements | Functions | Branches | Floors l/s/f/b |
| --- | ---: | ---: | ---: | ---: | --- |
| core | 103 | 95.26% | 96.65% | 87.78% | 90/90/90/85 |
| attachments | 4 | 99.05% | 100% | 82.35% | 80/80/80/75 |
| voice-message | 4 | 99.57% | 100% | 96.4% | 80/80/80/75 |
| poll | 4 | 96.96% | 100% | 91.11% | 80/80/80/75 |
| forum | 19 | 93.94% | 91.02% | 76.76% | 80/80/80/75 |
| testkit | 1 | 98.12% | 88.88% | 89.65% | 80/80/80/75 |

Coverage merges Istanbul maps across 12 contexts; all executable owned sources, including uncovered modules, enter the inventory. Type-only declarations and recursive type-only re-export barrels are proved through TypeScript AST; generated wire declarations, tests, fixtures and the widget demo application do not inflate runtime coverage. Exact counters are compared with floors without rounded passes. Missing contexts/sources, foreign sources, stale source/test/config fingerprints, mixed runs and entirely untested modules fail. Collection reuses only unchanged verified package evidence. `coverage-inputs.json` retains per-context source/test/config and report hashes; `coverage-summary.json` retains merged counters.

Public-types checks cover six packages and 25 emitted declaration entrypoints, including generated wire types, callback/array/generic/mapped/inferred any, protected contracts and re-exports. Dependency framework implementations remain opaque; explicit owned type arguments and inferred borrowed callbacks remain checked. Private erased implementation fields are not consumer contracts. Runtime assertions parse all Vue script blocks and reject parenthesized double assertions through unknown.

Defect/exception inventory:

- Vue declaration generator emits untyped callback results and TypeEl. The finalizer corrects only compiler-owned slots to VNode[], emits to void and opaque root to unknown; arbitrary consumer any remains rejected. Public generated wire files were not edited by hand.
- React component registry no longer exposes ComponentType<any>; contravariant JSXElementConstructor<never> storage retains arbitrary function/class prop acceptance and closed keys, proved by emitted-declaration consumer fixtures.
- Widget Echo interop now validates private/leaveChannel/optional disconnect before construction. Invalid injected objects produce TypeError without chat-ready; valid Echo subscribes and disconnects on removal. Both paths have owning regression tests.
- Realtime payload handling uses existing guards rather than unsafe double assertions. Valid object payloads and unknown event behavior remain intact; malformed frames and optional payload fields are exercised.
- Knip roots include npm entries, schema-generated declarations/fixtures, compile-only wire probes, all Vite/Vitest configs and app/example entries. Only widget index duplicate aliases are exempted from duplicates: named ChatomWidget and default must retain identical public identity. No blanket ignores, lowered floors or public export deletion.
- Knip found redundant private forwarders and unused test/mock exports; npm entry surfaces remain unchanged and clientSurface/packed consumers passed. App mock changes are justified by Knip affected graph; additional checker/finalizer files are logged scope extensions.
- Initial fixture/type/lint mistakes during added tests were corrected. Existing forum taxonomy test emits a Vue lifecycle warning but passes. No independent review, release, remote write or PHP benchmark/feature edits were performed.

Task runtime adaptation: installed plan.py replaces the stale plan-work.py Codex projection. Oversized generated context was logged; required P12.5 sections were read per repository targeted-read instruction. Units U1-U4 were integrated and accepted, with no review loop. Explicit commit path patterns compensate for the runtime matcher not expanding brace globs. Generated unit context briefs are ignored; canonical unit state and validation evidence remain versioned.
