# P08.1 — Completion Notes

**Result:** closed-deviations · run `eb3bdeea2dc8ff66b7e5f60a7cb3ff7ecf4bdafe26da186ace9e85c603677422` · executor
`claude-code/claude-opus-5-5/high` · 2026-10-02.

## Delivered

- Plugin SPI: `Plugins\Contracts\Plugin`, `PluginManifest`, `Plugins::add()`, `PluginRegistrar` (§Ex-1), exceptions
  `InvalidPluginException` / `InvalidPluginGraphException` with the §Ex-2 codes (`ErrorCode::InvalidPlugin`, `InvalidPluginGraph`).
- `Plugins\Internal\{PluginGraphCompiler,CompiledPluginGraph,PluginContributions,LegacyBridge}`; the graph is a promoted field of
  `RuntimeDefinitions`, part of the definitions fingerprint and of the `chatom:optimize` cache (FORMAT 4); a cached graph loads
  without instantiating a plugin (`DefinitionsCache::graphKey()`); core and audit schema components are built-in contributions.
- `chatom.plugins.disabled` (`PluginsSection`, config schema regenerated).
- Plugin operations: public `Operations\Pipeline\OperationDefinition`, `Operations\Contracts\{Operations,ReceiptPolicy}`,
  `Operations\Data\{OperationResult,ReceiptRequest,ReceiptResource,ReceiptReplay}`; the core envelope (receipts, space transaction,
  `core.record-outbox`, `core.dispatch-events`) and `PIPELINE_UNAUTHORIZED_OPERATION`.
- `Storage\Contracts\DriverFactory`; `ChatManager` resolves graph drivers before `extend()`; default drivers only at the core fallback.
- `Capabilities\Data\CapabilityDefinition`; capability APIs accept `Capability|string`.
- Rector rename of the five `Plugins\Legacy` seams (`artifacts/P08.1-execution/rename-map.php`); `HealthCheck::code()`.
- Every core consumer reads `PluginContributions`; `LegacyRegistration` records into `LegacyBridge` (`legacy.<sha8>` pseudo-plugins);
  `spaceTables` removed; routes/commands/rebuilders/event families from the graph in `ChatomServiceProvider`.
- Docs: `docs/advanced/plugins.md` (SPI reference), `docs/architecture/core-boundary.md` §«Временные швы», pipelines/structure/
  layering/configuration mentions, CHANGELOG; residue owners P08.1 → P08.3 (D-P08-05).

## Validation

`validation.md` (all GREEN, logs in `checks/`). review: claude-code/claude-opus-5-5 GREEN (`review.md`, 2 rounds).

## Known Deviations

- D06: `D-P08-X1` public `ReceiptPolicy` on public VOs, `X2` `OperationResult`, `X3` config-writing legacy seams keep writing host
  config, `X4` `channelType(string $key, …)`, `X5` `MessagePurgeMember` (glossary M01).
- Validation E20: the literal `grep -rn "Plugins\\\\Legacy" packages tests` also matches `Chatom\Plugins\LegacyRegistration`
  (kept until P08.5 by Scope Excluded); the removed namespace `Chatom\Plugins\Legacy\` has 0 hits (`checks/greps.log`).
- Independent review ran on `chatom-reviewer`/opus in a clean context (plan.md §2 fallback for an opus executor); the
  execution-sheet pool model `codex/gpt-6.1-sol` was not used.
- Plugins have no public outbox-intent API before the event-family envelope (P10.1); the `ops.touch` fixture uses the core
  collector from the test namespace.
- Executed without the D02/D05 gate (PLAN2 closure) by owner instruction in this session («пока просто игнорируй … делай задачу
  свою»); PLAN2 was archived by another agent during the run.

## Pending Work (open review minors, owners)

- Stages aimed at operations of a disabled optional plugin fail the compile → P08.4.
- `PluginRegistrar` constructor/`declarations()` on the SPI surface → P08.8.
- Plugin route-name collision and route-file namespace checks → P08.3.
- Fresh-app boot from cached config in `PluginGraphCacheTest`; graph key hashes only the plugin class file → P08.8.
- `Plugins\Internal` reads `ConfigurationCompiler::DRIVER_FALLBACKS` (shared constant) → P08.5.
