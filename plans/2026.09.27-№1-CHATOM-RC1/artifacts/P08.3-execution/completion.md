# P08.3 — Completion Notes

**Result:** closed-green · all four Validation carriers green (receipts in `validation-receipts.json`); independent review deferred by D08.
Run `a512239c02f5e9cd1c58e870ac529237dfab690079030ca70b1cd17e8128240e` · executor `claude-code/claude-sonnet-5-5/high` · 2026-10-03.

## Delivered

- `chatom.attachments` is a plugin: `AttachmentsPlugin` (config, schema component, `attachments` capability with `CAP-ATT-001`, default model,
  space entity scaffold, message contributor, purge member, 2 stages, node `chatom.image` via `ImageNode`/`ImageCodec`, `flysystem` driver via
  `FlysystemDriverFactory` (default), routes, `chatom:attachments:sweep`). `AttachmentsServiceProvider`: `mergeConfigFrom` + `Plugins::add` + container
  wiring + `publishes`; no `LegacyRegistration`, `ChatManager::extend`, `loadRoutesFrom` or `commands`.
- `chatom.voice-message` is a plugin (`requires: chatom.attachments`): `VoiceMessagePlugin`, `VoiceMessageNode`/`VoiceMessageCodec`, `FfprobeHealthCheck`.
- Core is attachments-free: `Capability::Attachments`, space/channel-type/diagnostics/compiler/HTTP residue removed; `tests/Arch/core-companion-residue.json`
  has no `PLAN3.P08.3` entries. Space features are an open map; `ChannelTypeDefinition::$features`; diagnostics read `CapabilityDefinition`.
- Tests: `AttachmentsPluginTest`, `VoiceMessagePluginTest` (compile, `PLUGIN_REQUIRES_DISABLED`, voice-message disabled → stored node reads `unknown`);
  `LegacyAttachmentRegistrationTest` replaced. Docs: `features/{attachments,voice-message}`, `advanced/plugins`, `guide/configuration`.

## Known Deviations

1. `NodeStorage::External` instead of `Attachment` (D07 X7, already accepted).
2. SPI additions (pre-1.0, same RC): `PluginRegistrar::model(key, class)` (the default `chatom.models.<key>`; `spaceEntity()` only names the scaffold base model)
   and `CapabilityDefinition::$remediation`. Needed so core carries no attachments text and the plugin owns its default model.
3. `chatom-attachments.models` is gone; the model is overridden through `chatom.models.attachment` like every other entity.
4. Core-only install: a send with an `attachments` field no longer answers `attachments_disabled` (core cannot know the field); `AbsentContributionTest` rewritten.
5. Purge veto moved into `MessageService::purge()` (every member's `blocksPurge` before any `purge`), reason `purge_blocked`
   (was `attachment_purge_blocked`, thrown by the attachments member); the member no longer reads the member list.
6. Channel type config key `attachments` → `features` map (`chatom.channel_types.<type>.features.attachments`); forum's definition updated minimally.
7. `SpaceViewMapper` lists plugin capability ids; spaces built by hand (outside the compiler) must set `->feature('attachments')` explicitly.
8. Health-check slice code is `voice-message.ffprobe` (glossary G09 forbids the bare word `voice`); finding severity `warning`.
9. The three classes under `Chatom\Attachments\Legacy\Internal` keep their location and `@internal` mark (still referenced by `LegacyBridgeTest`); only the
   `LegacyRegistration` use inside `AttachmentPurgeMember` was removed. Spec grep `LegacyRegistration|ChatManager` hits `ChatManager` only for driver
   resolution (`SweepAttachmentsCommand`, `AttachmentService`, purge member) — none is `ChatManager::extend`.
10. Providers keep a public `CONFIG_SECTIONS` constant (= the plugin's) because `generate-config-schema.php` and two Arch tests discover sections through it.
11. `CompileContext::$providedFeatures` is now unused; left in place to avoid an SPI change in this item.

## Review

`review: deferred (D08)`. The owner chose to close without the roadmap's fresh `codex/gpt-6.1-sol/xhigh` review; D08 moved it out of `Validation`
into a separate owner-requested session. Findings from that session return as a P08.3 fix branch.

## Validation (current evidence in `checks/`)

`E15`–`E18.log` are the declared carriers run verbatim (exit 0 each); the other logs are the per-gate detail (root 1032 passed, golden 84 passed, packages green).
