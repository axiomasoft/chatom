# P10.5 implementation and validation

CE v1 dispatch uses the wire type and validates context plus known consumed data before deduplication or channel-position mutation. Unknown families reach a typed `unknownEvents` store entry, a bounded last envelope and `onUnknownEvent`; they never move a known projection. Deduplication keys source + id. Malformed frames report `onNotice("malformed", payload)` without throwing. Thin channel/viewer facts request authoritative recovery. Echo feature-detects `listenToAll`, normalizes dots/namespaces, falls back to all generated types, and honours explicit event overrides.

Shared PHP/generated event fixtures drive sequential-position, gap/snapshot replacement, duplicate-id, unknown-event and reconnect contract tests. Unknown events buffered during recovery are retained without starting another snapshot. Agent rows and their default badges use the wire origin or the agent ActorRef type in both Vue and React, including the widget's Vue renderer. No origin is computed or sent by clients.

Added ESLint 10 with strictTypeChecked + stylisticTypeChecked, Vue flat/recommended and React Hooks recommended. Fixed existing package code and tests, retained targeted documented exceptions for optional Vue display metadata and existing component identities from registries. No rules are weakened globally. Test helpers moved to excluded __tests__ paths. Receiver-independent callback contracts use function properties. React caches its external-store snapshots outside render and resets media/image state by source. All exported names/kinds are frozen for every JS and asset subpath, including wildcard CSS and testkit. D27/D30 retain ESM-only packages and implemented framework subpaths.

All six published packages pass publint, attw esm-only and npm pack --dry-run; the pack gate rejects test/source files and unexpected files outside dist. All 25 runtime/CSS entry budgets measure their already-built publication files with level-9 gzip, using the small-lib preset with rolldown disabled (these are publication artifact budgets; separately installed peer libraries are excluded). Formula: ceil(gzip bytes × 1.10 / 500) × 500. Numbers below are final built bytes on this candidate, not guessed limits.

Validation: scripts/check-clients.sh exit 0 includes generation freshness, AsyncAPI, builds, pnpm -r lint (0 errors/warnings), pnpm -r typecheck, pnpm -r test, pnpm lint:packages, npm pack --dry-run and pnpm size. Workspace tests: 330 passed. Final measured budgets were then synchronized and pnpm size passed again (size.log). PHP 8.4.1 composer test:typescript-consumer passed, with the packed recovery scenario updated from legacy keys to CE/ActorRef. Its generated receipt is retained. Removing the realtime default recorder made the unknown-event test fail (negative-control.log); exact original bytes were restored before later validation and packaging.

Isolated packed peer checks use Vue 3.3.0, React/React DOM 18.0.0 and real Laravel Echo 1.16.0, and pass framework agent rendering, package imports, and unknown-family forwarding through Echo's actual listenToAll. CSS imports are handled by a test-only Node loader. These are bounded runtime compatibility tests at the documented lower peer ranges; they do not claim exhaustive framework/connector matrices. Peer ranges remain unchanged. Current developer versions are covered by the complete workspace tests. The selected independent owner review is stored under artifacts/P10.5/owner-review/.

Typed lint configuration follows [typescript-eslint](https://typescript-eslint.io/getting-started/typed-linting/) and [eslint-plugin-vue](https://eslint.vuejs.org/user-guide/). File gzip options were checked against the installed size-limit 14.1.0 implementation and the [maintainer's documentation](https://github.com/ai/size-limit).

| Entry | gzip bytes | budget bytes |
| --- | ---: | ---: |
| @axiomasoft/chatom-attachments/vue | 911 | 1500 |
| @axiomasoft/chatom-attachments/react | 616 | 1000 |
| @axiomasoft/chatom-attachments/vue/style.css | 226 | 500 |
| @axiomasoft/chatom-attachments/react/style.css | 226 | 500 |
| @axiomasoft/chatom | 17060 | 19000 |
| @axiomasoft/chatom/vue | 17139 | 19000 |
| @axiomasoft/chatom/vue/style.css | 50 | 500 |
| @axiomasoft/chatom/vue/theme.css | 50 | 500 |
| @axiomasoft/chatom/vue/theme/chatom.css | 5521 | 6500 |
| @axiomasoft/chatom/vue/theme/tokens.css | 2474 | 3000 |
| @axiomasoft/chatom/react | 6933 | 8000 |
| @axiomasoft/chatom/widget | 78606 | 86500 |
| @axiomasoft/chatom/widget/chatom-widget.js | 61761 | 68000 |
| @axiomasoft/chatom-forum | 2518 | 3000 |
| @axiomasoft/chatom-forum/vue | 6855 | 8000 |
| @axiomasoft/chatom-forum/vue/style.css | 1430 | 2000 |
| @axiomasoft/chatom-poll/vue | 2137 | 2500 |
| @axiomasoft/chatom-poll/vue/style.css | 793 | 1000 |
| @axiomasoft/chatom-poll/react | 1306 | 1500 |
| @axiomasoft/chatom-poll/react/style.css | 793 | 1000 |
| @axiomasoft/chatom-testkit | 1402 | 2000 |
| @axiomasoft/chatom-voice-message/vue | 2418 | 3000 |
| @axiomasoft/chatom-voice-message/vue/style.css | 682 | 1000 |
| @axiomasoft/chatom-voice-message/react | 1743 | 2000 |
| @axiomasoft/chatom-voice-message/react/style.css | 682 | 1000 |
