# P08.2 — Completion Notes

**Result:** closed-green · run `ad12ff0d789a4a3c8845a93520c4e64bd1bb04e8613e4550ffec3faa50a07bdf` · executor
`claude-code/claude-sonnet-5-5/xhigh` · 2026-10-02.

## Delivered

- Node SPI: `Documents\{NodeDefinition,Contracts\NodeCodec,Contracts\NodeUpgrader,Enums\{NodeKind,NodeStorage,ReferencePolicy},Exceptions\NodePayloadException}`
  and `PluginRegistrar::node()`; `PluginGraphCompiler` checks `NODE_UPGRADE_CHAIN`, `NODE_CHILD_STATE`, `NODE_HANDLER`, duplicate slug (also inside one
  plugin and against the built-in `chatom.link-card`), codec/upgrader usability; the graph carries `nodes`, `nodeOwners`, `schemaOwners`, `nodePayloads`
  (cache FORMAT 5); `assertNodeSchemas()` proves the schema component id after the components are built.
- `Documents\Internal\{NodeRegistry,LinkCardCodec,LegacyNodeDefinition,Data\NodeStanding,Services\NodeVersioning}` replace `ExtensionRegistry` in every
  consumer; the §Ex-7 policy: send (current only), edit (upgrade through the chain and persist, newer rejected, unknown only unchanged — compared modulo
  key order), read (lazy upgrade, `status`/`reason` on `ResolvedExtension`, opaque unknown nodes), actions only on `status: ok` nodes.
- `chatom:nodes:upgrade {--node=} {--space=*} {--chunk=500} {--dry-run}` (optimistic `UPDATE … WHERE id=? AND revision=?`, size bound, exit 1 on invalid).
- Removed: `ExtensionTypeDefinition`, `ExtensionRegistry`, `ExtensionPresets`, `NodesSection`, config key `nodes`, residue entry `PLAN3.P08.2`;
  `chatom:make-extension` now scaffolds a codec and prints a `NodeDefinition` registration.
- Legacy bridge: `LegacyRegistration::extension()` records a `NodeDefinition` (+ payload class) in the `LegacyBridge`; poll, voice-message and image keep
  registering through it until P08.3/P08.4.
- Contracts/docs: `php-api.json`, config schema, `json-schema/extension.json`, golden `chatom.messages.index.success`, TS `MessageExtension.status/reason`
  (optional), `docs/advanced/plugins.md` §Nodes, `docs/reference/commands.md`, per-viewer-projection/poll/voice-message/layering/lifecycle docs, CHANGELOG.

## Validation

`validation.md` (all GREEN, logs in `checks/`). review: claude-code/claude-opus-5-5 GREEN (`review.md`, 2 rounds, 4 findings fixed).

## Known Deviations

- D07: `X7` `NodeStorage::External` instead of `Attachment` (the residue gate forbids any new core mention and any inventory growth) — **P08.3 uses
  `External`**; `X8` `schemaComponent` is the component id, verified after the components are built; `X9` bridge translation in `Internal\LegacyNodeDefinition`,
  `ViewerProjection` takes no `NodeRegistry` (R5); `X10` `ResolvedExtension.status/reason` wire addition; `X11` `ChildState` stays at version 1 without
  upgraders (found by the review).
- Validation E16: the literal grep still matches the unrelated frontend TypeScript type `ExtensionRegistry` (renderer map); PHP, tests and docs are empty. P08.6 replaces it.
- Independent review ran on `chatom-reviewer`/opus (plan.md §2 fallback), not on the pool model `codex/gpt-6.1-sol`.
- Environment: the Testbench skeleton `vendor/orchestra/testbench-core/laravel/config/chatom.php` (stale published config, gitignored) had the removed `nodes`
  key deleted so app tests boot; the pre-edit copy is outside the repository.

## Pending Work

- Upgrading rows of `ChildState` nodes (needed before a child-state node can leave version 1) — P10+ candidate.
- `NodeStorage::External`: P08.3 text mentions `NodeStorage::Attachment`; use `External`.
- Frontend `ExtensionRegistry` type and use of `status: 'unknown'` by clients — P08.6 / P10.5.
- Open P08.1 minors keep their owners (see `artifacts/P08.1-execution/completion.md`).
