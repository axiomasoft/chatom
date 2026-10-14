# P2.2 + P2.3: code written, nothing run, items not started in plan.py

Owner instruction (2026-10-13): write the code of all items first; runs, fixes and closing the items in a new session.
State: P2.1 committed (8518f6a1), still `in_progress` (V4 + grok re-review round 2 pending). P2.2/P2.3 code is an
uncommitted working tree; `plan.py start` was NOT called for them. No test, phpstan, pint or generator was run on it.

## Next session, in order
1. P2.1: wait for / read `artifacts/review/P2.1-grok-r2.jsonl` (+ `.exit`); run V4 (`CHATOM_TEST_PACKAGES=forum composer test:packages`); finish P2.1.
2. `plan.py start` P2.2, then P2.3 (route check). Run: `pint`, `phpstan`, `php scripts/generate-api-manifest.php`
   (core, attachments, voice-message, testkit, forum php-api.json are stale), regenerate wire/TS/OpenAPI from schema
   (`pnpm generate:wire`), `php scripts/docs/generate-commands-reference.php` if needed, then the item checks.
3. Commit P2.2 and P2.3 separately (`plan.py commit`, extra `--path` for files outside task_files; log them).

## P2.2 files (message files slot)
core: Storage/{Enums/MediaKind,Data/FileReference,Contracts/MessageFileSource}, Capability::Attachments (+CapabilityCompiler),
PluginRegistrar::messageFiles, PluginGraphCompiler/CompiledPluginGraph (`messageFiles`), PluginContributions::messageFileSource,
MessageView::$attachments (nullable), MessageViewMapper (one `files()` call per space+page), MessageResource,
SendMessageRequest::prepareForValidation (CapabilityAbsentException), json-schema attachment.json (+`index`), TS `Attachment.index?`
and `FileReference` alias. attachments: AttachmentFileSource, plugin `messageFiles`, relation removed from provider /
PersistAttachments / PurgeMember / search driver; AttachmentMessageContribution hooks now return []. search: DatabaseSearchDriver no longer takes Capabilities.
tests: Fixtures/Files/*, Integration/Composition/{MessageFilesSlotTest,MessageFilesAcmeProviderTest,MessageFilesAbsentTest}.

## P2.3 files (media probes)
core: Storage/{Data/MediaProbeResult,Contracts/MediaProbe,Internal/MediaProbes}, PluginRegistrar::mediaProbe, graph `mediaProbes`,
PluginContributions::mediaProbes, ChatomServiceProvider binds MediaProbes. attachments: AttachmentProbe/AttachmentType/NullAttachmentProbe
deleted, AttachmentData/Attachment/Settings/Section/Service use MediaKind, AttachmentService calls MediaProbes, Testing/StagedAttachment moved
from testkit. voice-message: FfprobeMediaProbe, FakeMediaProbe, plugin registers `mediaProbe(Voice)`, provider no longer binds a probe, `requires` dropped.
tests: Integration/Composition/MediaProbeSlotTest, Fixtures/Files/RecordingMediaProbe; harness `tests/TestCase.php` and voice `TestCase` bind MediaProbes with FakeMediaProbe.

## Known follow-ups (found while writing, not fixed)
- AttachmentService imports `Chatom\Storage\Internal\MediaProbes` (core Internal from a module) — arch gate may flag it; decide: allowlist or a public facade.
- `MessageView::$attachments` is `?list` (null = capability off) to keep the wire key absent exactly as before; contracts#files says `list<FileReference>`.
- `MediaProbeResult::$facts` docblock is `array<string, mixed>` (voice adds `waveform_peaks` list); contracts say `scalar|null`.
- Tests that still use removed API and need rewriting: packages/voice-message/tests/Unit/{FfprobeAttachmentProbeTest,FfprobeWaveformTest}
  (`enrich()` -> `probe(file, kind, current)`; rename file to FfprobeMediaProbeTest), Feature/VoiceAttachmentProbeSeamTest (NullAttachmentProbe / AttachmentProbe binding),
  Feature/VoiceMessagePluginTest:53 (expects PLUGIN_REQUIRES_DISABLED for voice), packages/attachments/tests/Feature/{AttachmentUploadTest:479 custom AttachmentProbe,
  AttachmentResolvedSpacePathTest NullAttachmentProbe}, tests/Integration/{SendMessageAttachmentsTest (->attachments relation at 162,237,639,828),
  DefaultSpaceModelsTest:452, AttachmentPurgeLifecycleTest}, packages/voice-message/tests/Feature/VoiceWaveformReadBackTest:123 (`->load('attachments')`),
  tests/Arch/glossary-forbidden.json + mutation-zones.json (deleted/renamed files), packages/testkit tests that import StagedAttachment.
- Docs to update: docs/advanced/plugins.md:596 (voice requires), packages/voice-message/docs, packages/attachments/docs, docs/reference/* mentions of AttachmentType/AttachmentProbe, tests/Consumers/Docs/claim-manifest.json:134.
- Unchecked assumptions: `Capability::Attachments` core state is Absent without provider (CapabilityCompiler); acme fixture plugin disables forum/voice/attachments via `chatom.plugins.disabled` (forum still `requires` attachments); the 'attachments' CapabilityDefinition from a plugin may now collide with the core enum case in `ConfigurationCompiler` (line ~97 lists enum values as known ids) — check.

## Review round 1 (grok-4.7, read-only, no runs): artifacts/review/P2.2-P2.3-grok-r1-verdict.md
- Fixed: same plugin registering two `messageFiles` / two probes of one kind is now a compile error (PluginGraphCompiler). Needs a unit test in MessageFilesSlotTest / MediaProbeSlotTest.
- OPEN, needs an owner/agent decision (new D#): (1) the `attachments` capability is default-on for every space, so a prefixed space with no own attachment model uploads into the default `chatom_attachments` table (pre-existing; forum was fixed in P2.1 with an explicit `attachments=false`). Proper fix: compile-time Misconfigured/Disabled for an own-table space whose attachment model is the global default (the first attempt in AttachmentsCapabilityEvaluator broke ForumContextPeerSpace 'board' in packages/forum tests — design needed).
  (2) `FileReference::$index` must be the position in the sent `attachments[]` (voice `attachmentIndex` points at it) but finalize stores no position; the read orders by created_at,id = upload order. Needs a persisted position (schema/identity decision) or a different rule.
- P2.1 round 2 review (artifacts/review/P2.1-grok-r2.jsonl) was still running when this was written.

## P2.1 round 2 (grok-4.7): artifacts/review/P2.1-grok-r2-verdict.md
- 1 finding (a `chatom-forum.models` class that uses HasChatomSpace but declares another/no space compiles and writes to the default table). Fixed in the working tree (UNCOMMITTED, no run): ForumSection checks the declared `$chatomSpace` equals the forum space; test added in packages/forum/tests/Feature/ForumSpaceModelsConfigTest.php.
  Commit it as the P2.1 `--role fix` commit after running that test. The review budget (two rounds + one correction) is used: no third round without a new owner request.
