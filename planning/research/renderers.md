# Renderers dossier — chatom (questions 12-13)

Research date: 2026-06-30. Engine: Perplexity (advanced web+social on both).
Project frame: chatom message body = ProseMirror/TipTap-compatible JSON (chatom-owned node schema) + PlainTextRenderer. Typed extension framework = custom NODES inside the document; per-engine renderer registry. Vue renderer done; React tracer-bullet; Flutter not started. Working poll extension (vote round-trip, live tallies, per-viewer projection). Frontend monorepo: clients/{client (framework-agnostic TS),vue,react,widget,poll,playground}.

---

## PART A — Cross-platform rendering (Q12)

### Executive summary
1. **Schema-first, renderer-second.** The canonical JSON AST (chatom-owned node schema) is the source of truth; React/Flutter/Vue each implement the SAME registry interface over that AST. Do NOT let TipTap, super_editor, or AppFlowy become the source of truth — they're adapters, not the contract. chatom already does this (chatom-owned schema + per-engine registry) — the research validates the existing direction.
2. **One `node.type → component` registry contract shared by all three engines**, centered on node.type (never engine-prefixed). Registry entry exposes metadata + render hooks, NOT a bare framework component: `kind(block|inline|atom|container)`, `capabilities(selectable|interactive|async-hydrated|subscribes-realtime)`, `validate(node)`, `selectData(node,store)`, `renderView(...)`, `renderEditor(...)` (authoring only), `renderFallback(...)`.
3. **React: custom JSON node-walker + registry as the PRODUCTION renderer**; use TipTap React *static* renderer only as a compat layer for boring prose nodes / SSR. TipTap static rendering does NOT auto-render node views — custom nodes need explicit nodeMapping, and Editor-instance lifecycle/plugins don't run statically. So custom typed nodes ALWAYS go through chatom's registry. Keep TipTap editor extensions in the authoring stack only.
4. **Flutter: custom widget-tree builder over the canonical JSON AST as the read renderer** (best parity with React/Vue when the source is ProseMirror-style JSON, not Quill Delta / AppFlowy blocks). Use super_editor only later for native EDITING (its ordered ComponentBuilder chain — first builder that returns a widget wins — matches "resolve by node type, else fall through", so it's a good adapter target). flutter_quill (embed-centric) and AppFlowy (pulls you into its block ecosystem) are NOT the canonical abstraction.
5. **ONE entity-oriented client SDK (@chatom/client) for REST + realtime, renderer-agnostic.** Renderers NEVER call REST directly — they call the SDK (votePoll, toggleReaction, subscribeEntity). Interactive nodes carry a stable entity ref (pollRef/instanceId) + layout attrs + optional offline snapshot; live data/tallies/permissions come from the SDK. Do NOT store mutable vote totals as canonical document content (TipTap static rendering can't populate runtime attrs anyway) — store the ref + cached presentation snapshot; the widget asks the SDK for current state and subscribes to updates. This is where the per-viewer projection (projection dossier) plugs in.
6. **One semantic design-token dictionary → per-platform adapters.** Tokens like `color.surface.default`, `space.200`, `content.poll.optionGap`, plus tokenized interactive states (idle/pressed/selected/voted/disabled/live-updating). Web adapters emit CSS vars / TS objects; Flutter emits ThemeExtensions / generated Dart. Registry entry receives a normalized theme object so all three use the same semantic names — no per-engine ad-hoc style constants.

### Recommended package layering FOR chatom
Maps onto the existing clients/ monorepo:
```
clients/client        → @chatom/client : SDK (REST+realtime) + render-core (traversal, fallback, node resolution, event contracts) + schema types + migrations + theme tokens
clients/vue           → thin Vue adapter (registry → Vue components)        [DONE]
clients/react         → thin React adapter (node-walker + registry)         [tracer-bullet → productionize]
clients/flutter (new) → thin Flutter adapter (custom widget-tree builder)
clients/poll          → poll extension: schema + entity binding + 3 renderer entries + SDK commands
clients/widget        → embeddable consumer of @chatom/client
```
Architectural statement: **one canonical AST, one registry contract, one SDK, three thin renderer adapters.**

### Custom node model (two layers)
- Structural: `{ type, attrs, content, marks, version }`.
- Entity binding: `{ entityRef, snapshot?, actions, permissions }`.
- Examples: `poll: attrs={pollRef, layout, showResultsMode}`; `map: attrs={mapRef, height, interactionMode, initialViewport}`; `image: attrs={assetRef, alt, aspectRatio, caption?, focalPoint?}`.

### Concrete rules (enforce)
- node.type globally stable, never engine-prefixed.
- Every custom node has attrsSchema, version, fallbackText, entityBindings, capabilities.
- Renderers never call REST — only the SDK. Renderers never infer business meaning beyond layout.
- Unknown node → stable fallback block, never a crash.
- Migrations run before rendering. Realtime patches target entity refs / node ids, not component instances.
- Editor-specific (TipTap) extensions live in editor/authoring packages only.

### Phased vertical slices
1. **Extract render-core + registry contract into @chatom/client** (traversal, fallback policy, node resolution, event/theme contracts) from the existing Vue impl. Vue adapter becomes thin. (Foundation.)
2. **Productionize React adapter as a custom node-walker over the shared registry** (not TipTap-static-as-primary); render boring nodes + poll node; SDK-driven vote. Certify vs Vue (Part B). (Depends on 1.)
3. **Flutter adapter: custom widget-tree builder** over the AST; render boring nodes + poll widget (tap-to-vote via SDK). (Depends on 1.)
4. **Semantic design-token dictionary + per-platform adapters** (web CSS vars/TS, Flutter ThemeExtensions); registry receives normalized theme. (Depends on 1; pairs with 2,3.)
5. **map + image render-only nodes across all three** (no interaction → simplest parity proof). (Depends on 2,3.)
6. **(Later) super_editor-hosted Flutter editing** if native authoring is needed; custom nodes still via registry. (Depends on 3.)

### Open questions (genuine forks)
1. **React renderer: custom node-walker primary (recommended) vs TipTap React static renderer primary?** Walker = full parity + no Editor-instance coupling; TipTap-static = less code for prose but custom nodes still need explicit mapping and runtime attrs aren't populated. Sets the React architecture.
2. **Flutter read renderer: custom widget-tree builder (recommended) vs adopting super_editor/AppFlowy as the base now?** Custom builder = best parity with JSON AST; adopting an editor framework now risks coupling to its document assumptions. Decide before slice 3.
3. **Does the SDK store an offline presentation snapshot in the node, or always hydrate from server?** Snapshot enables offline/instant render but adds staleness/migration surface. Recommendation = small snapshot + SDK hydrate/subscribe. Confirm offline requirements.

---

## PART B — Conformance / golden testing (Q13)

### Executive summary
1. **Build it as CONTRACT testing, not three separate UI suites.** One shared conformance spec + one language-neutral fixture corpus + thin per-engine adapters that "render this JSON doc, run these actions, emit normalized observations." Certify against a single normalized output model: semantic render tree + a11y/semantics tree + interaction transcript. Engine-local snapshots/goldens are DIAGNOSTICS, never the cross-engine contract.
2. **Vue is the reference PRODUCER, frozen into reviewed fixtures — NOT a live oracle every run.** Vue (in an "approve" mode) emits canonical expected outputs → human-review → commit. React & Flutter must match committed artifacts in CI; Vue must ALSO keep matching them (so the reference can't drift silently). Avoids "a Vue regression instantly redefines truth."
3. **Language-neutral fixtures (JSON/YAML), one case per file, explicit phases:** canonical `document`, `voteAction`, `script` (select/submit/serverAck), and `expect.initial` + `expect.afterScript` checkpoints pointing at sibling expected files (`*.semantic.json`, `*.a11y.json`) + `meta.json` tags (core/poll/a11y/rtl/dark). Deterministic: no random ids/clocks/network/locale drift.
4. **Three normalized outputs per engine per fixture:** (a) semantic render tree (renderer-neutral meaning: role/name/text/state/children + stable `nodeId`, NOT DOM paths); (b) accessibility/semantics tree (web: axe + normalized role/name/state; Flutter: SemanticsTester / containsSemantics); (c) interaction transcript (each action → observed state + emitted extension payload + server round-trip). Compare NORMALIZED artifacts, never raw HTML vs HTML vs Flutter pixels.
5. **The poll vote round-trip is the flagship certification.** Fixture specifies UI actions + emitted `poll.vote` payload + replayed serverAck; assert after each step: selectedOptionIds, disabled/enabled during submit, emitted payload, rendered totals after ack, accessible checked/selected semantics, idempotency on rerender. React/Flutter certified when they produce the same normalized output + same event payloads as the committed Vue-derived fixture. (Ties to the per-viewer "voted" projection.)
6. **Matrix CI**: validate-fixtures (JSON-Schema) → vue-contract → react-contract → flutter-contract → aggregate-report; upload normalized diffs + DOM snapshots + Flutter golden diffs on failure. PRs may NOT regenerate reference fixtures without a labeled "approve fixtures" workflow.

### Per-engine harnesses
- **Vue**: Vue Test Utils mount → serializer walks wrapper → normalized semantic tree; jest-axe/axe on `wrapper.element`; small reviewed snapshots only for stable fragments.
- **React**: React Testing Library + `userEvent.setup()` (user-centric); jest-axe on container; normalized tree must equal fixture; run the shared interaction script → compare transcript/state; narrow snapshots only as debug aids.
- **Flutter**: split visual vs semantic — widget tests (behavior + semantics via SemanticsTester/containsSemantics) emit normalized trees; golden tests (`flutter test --update-goldens`) for layout regression with fixed fonts/device/theme/locale/pixelRatio (one golden per state, e.g. `poll_initial_light.png`, `poll_after_vote_light.png`).

### Snapshot/golden strategy
Snapshots & goldens = engine-local regression sensors only. Cross-engine certification = normalized textual artifacts. Web snapshots: small subtrees, stable serializers, strip volatile ids, no full-document snapshots. Flutter goldens: pin all rendering inputs, update only on intentional change.

### Repository layout (maps to chatom monorepo)
```
/spec/schema  /spec/fixtures/poll/basic-single-choice.fixture.yaml + expected/*.json + meta.json
/spec/{semantics,a11y,interactions,equivalence}.md   (input/observation/equivalence contracts, versioned with fixtures)
clients/conformance (shared-testkit): fixture-loader, normalizer-core, interaction-runner, diff-reporter
clients/vue/tests/conformance   clients/react/tests/conformance   clients/flutter/test/conformance
```
Put normalization (fixture parse, equivalence rules, diff format) in ONE shared package; only render/a11y extraction adapters are engine-specific. "strict" mode for core nodes, permissive for layout-only wrappers.

### Minimal certification checklist (per core + poll fixture)
fixture parses → initial semantic tree matches → initial a11y tree matches → scripted interactions execute → emitted poll payload matches → post-ack semantic + a11y trees match → engine snapshots/goldens pass → no axe violations (web).

### Phased vertical slices
1. **Spec v1 + fixture format + shared-testkit (loader/normalizer/diff) + first core fixture (paragraph/text/heading).** (Foundation.)
2. **Vue reference harness "approve" mode → commit expected semantic+a11y artifacts for core fixtures; Vue self-certifies in CI.** (Depends on 1.)
3. **React conformance harness certifies React vs committed fixtures (core nodes) + jest-axe.** (Depends on 2.)
4. **Poll round-trip fixture (select/submit/serverAck) + poll contract; Vue produces, React certifies (payload + totals + semantics).** (Depends on 2,3; pairs with renderers Part A slice 2 & projection.)
5. **Flutter conformance harness (widget/semantics) certifies core + poll; add goldens.** (Depends on 2; after Part A slice 3.)
6. **Matrix CI + aggregate-report + "approve fixtures" gated workflow.** (Depends on 3,4,5.)

### Open questions (genuine forks)
1. **Fixture format: JSON or YAML?** YAML = human-review friendly; JSON = trivial validation/diff. Recommendation = YAML for fixture inputs + JSON for expected artifacts (machine-generated). Confirm.
2. **a11y certification depth for Flutter:** full semantics-tree parity with web role/name/state, or Flutter-native semantics assertions only? Web ARIA roles vs Flutter SemanticsFlag don't map 1:1. Recommendation = normalize both to a shared role/name/state vocabulary; accept a documented mapping table. Confirm appetite.
3. **Golden images in-repo vs artifact storage?** Goldens bloat the repo; storing externally complicates diffing. Recommendation = in-repo for component-level goldens, fail-artifact upload for diffs. Confirm.

### Risks
- Treating snapshots/goldens as the cross-engine contract → false certification (engine-specific by nature). Mitigation: normalized artifacts are the contract.
- Vue-as-live-oracle → transitive failures when Vue changes. Mitigation: freeze reviewed fixtures; Vue self-certifies.
- Non-deterministic fixtures (ids/clocks/locale) → flaky diffs. Mitigation: deterministic fixtures, stripped volatile attrs.
- Web↔Flutter a11y mapping mismatch. Mitigation: shared role/name/state vocabulary + documented mapping.

## Citations (deduped)
- Rendering: tiptap.dev/docs/editor/api/utilities/static-renderer ; github.com/superlistapp/super_editor/wiki/How-to:-custom-UI-component ; ProseMirror schema/node-spec docs ; flutter_quill custom embeds ; AppFlowy editor custom blocks
- Conformance: coreui.io/answers/how-to-snapshot-test-vue-components/ ; dev.to/kanta13jp1/flutter-golden-tests-catch-ui-regressions-with-snapshot-testing-2c15 ; testing-library.com/docs/user-event/intro/ ; flutter_test SemanticsTester/containsSemantics docs ; jest-axe
