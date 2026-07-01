# chatom — next roadmap (post message-extensions)

Status date: 2026-06-30. Branch: `feat/message-extensions` (HEAD `cb77193`, 28 commits off `feat/core-scaffold`).
Foundation ready: JSON-document message body (ProseMirror/TipTap-compatible) + derived plaintext, typed extension framework (poll dogfood, vote round-trip + live tallies), threads columns (`parent_id`/`thread_root_id`/`reply_count`/`quoted_message_id`), reactions, per-panel storage, BroadcastDriver/Outbox/webhooks, cursor pagination. Packages: `packages/{core,poll}`, `clients/{client,vue,react,widget,poll,playground}`.

This roadmap is **research-backed** (Perplexity, 13 queries, 0 fallbacks). Full findings: `planning/research/{forum,voice,projection,renderers}.md`. Detailed forum spec: `planning/forum-package-plan.md`.

## Decisions locked (owner, 2026-06-30)
- **Forum threading:** flat-first (Flarum/Discourse). Nested mode optional/deferred.
- **Core-table changes:** minimal — `channels.title` (nullable), `channels.locked_at`, and a `hidden/pending` value on `messages.status`. Everything else forum-package tables. Keep the hot `messages` table narrow.
- **Forum tier:** lean v1 — explicit RBAC (MemberRole×ChannelAction) + a thin trust band; PostgreSQL FTS only; **no** federation prep, **no** auto-promotion trust, **no** Meili/Manticore (all opt-in later).
- **Voice:** lean voice-notes (2–5 min cap, single multipart upload, server ffprobe + ~100 waveform peaks, scrubbable 1x/1.5x/2x player). No default transcription.
- **Auto-defaulted (no objection):** per-extension `projectForViewer()` added to the **core** extension-handler contract; React = custom node-walker, Flutter = custom widget-tree builder over one shared registry + one `@chatom/client` SDK; live e2e = same playground with `?transport=live`, small live suite in main CI (workers:1); conformance = Vue frozen reference, YAML fixtures + JSON expected artifacts; votes = dedicated `forum_message_votes` table (not emoji reactions).

## Process (every slice)
impl → tests-to-green → **review gate** (chatom-reviewer / php:laravel-reviewer, read-only) → fix findings. Backend: `/usr/bin/php8.4`, Pest + PHPStan L6 + Pint. Frontend: vitest + (later) Playwright. One branch per phase off `feat/message-extensions`.

> Perplexity note: `perplexity-web` is a **single shared browser** — call it strictly **serially**, never via parallel agents (parallel collides on the profile `SingletonLock`). If it hangs at a blank page: `pkill -f "perplexity-web-mcp/.playwright/profile"`.

## Phases & slices (dependency-aware)

### Phase 1 — Forum package (`packages/forum`, `Chatom\Forum\`, `clients/forum`)
See `planning/forum-package-plan.md`. Slices: 0 scaffold → 1 forum_topic type + `forum_topics` + create/read → 2 taxonomy (categories+tags, category-first ACL) → 3 votes + per-viewer myVote (reuses projection hook) → 4 ranking (hot/top + daily rollups, queued recompute) → 5 accepted answer → 6 read-tracking + subscriptions + notifications → 7 moderation (pipeline pipes + flags + audit + thin trust band) → 8 PG-FTS search → 9 SEO/SSR topic pages → 10 (optional, deferred) nested mode.
**Reorder note:** land the small read-path projection hook (Phase 3 slice 1) *before* forum slice 3, since votes reuse it (also closes plan OQ#4).

### Phase 2 — Voice messages
See `planning/research/voice.md`. Slices: 1 `voice_message` node + `Attachment(type=Voice)` + sync upload + ffprobe validation → 2 async waveform pipe + scrubbable player + speeds + played-state → 3 normalize (ffmpeg→Opus) + byte-range streaming → 4 (deferred) transcription → 5 (deferred) moderation → 6 (deferred) resumable upload.

> **Slice-1 status (landed, honestly scoped):** the `chatom.voice` node + core `AttachmentProbe` seam (Null default) + ffprobe duration probe are DONE and reviewed (suite 1359 green). The probe surfaces `meta.duration_ms` at the **upload** response only. **Review-discovered core gap (MAJOR, pre-existing, shared with `chatom.image`):** the send pipeline never persists `attachments[]` rows and `MessageResource` never exposes them, so a read-back message cannot resolve its attachment's `duration_ms` → the "render a bubble with duration" acceptance is NOT reachable end-to-end yet. Fix is core plumbing (persist attachment rows in the send boundary from `SendMessageData->attachments[]` linked by `message_id`; expose `attachments[]` via `AttachmentResource` on `MessageResource`) — the `attachments` table already exists (no migration). This is now **Phase 2 slice 1b (core: persist & expose message attachments)** and blocks both voice and image end-to-end; do it before voice slice 2 (waveform), which also needs a durable per-message attachment. Tamper-resistance of the probed `duration_ms` (client re-echoes upload meta at send) is a further follow-up: re-probe from storage or sign the upload meta.

> **Slice-2a status (landed, backend only):** `FfprobeAttachmentProbe` now also distils a compact **waveform peak envelope** for Voice uploads via a second shell-out (`ffmpeg -i <file> -ac 1 -ar 8000 -f s16le -`, Symfony Process, ARRAY args), downsampled to `config('voice.waveform.peaks', 64)` buckets — each the normalized 0..100 PEAK absolute amplitude — surfaced as `meta.waveform_peaks` (int[]) + `meta.waveform_version = 1` alongside `duration_ms`. It rides through `PersistAttachments`/`AttachmentResource` unchanged (slice 1b), so the slice-2b Vue player can render a scrubbable waveform on read-back. **Required-vs-best-effort split:** duration stays REQUIRED (missing/failed ffprobe still throws `MediaProbeUnavailableException`); the waveform is BEST-EFFORT — a missing ffmpeg or a failed decode/peak step OMITS the peaks (never fabricates/zero-fills, never throws) so an upload whose duration probed fine still succeeds. `FakeAttachmentProbe` gains canned 64-peak data (+version) for a hermetic suite; new `packages/voice/config/voice.php` (`waveform.peaks`) merged config-cache-safe in `VoiceServiceProvider`; `VoiceData`/node UNCHANGED (peaks live in attachment meta, not the node). **Documented tradeoff:** extraction runs SYNCHRONOUSLY at upload — acceptable for short capped voice notes to unblock the visible player fastest. Research §4 prefers async/queued extraction; that is DEFERRED to **slice 3** together with normalization (ffmpeg→Opus) and a StorageDriver read seam (so a queued job can re-read the stored file).

### Phase 3 — Per-viewer projection + live non-mock e2e
See `planning/research/projection.md`. Projection slices: 1 ViewerProjection hook + own_reactions + poll-voted on READ path (nested `viewer_state` Resource; closes OQ#4) → 2 per-extension `projectForViewer` contract (core) → 3 read/unread cursor projection → 4 capabilities projection → 5 realtime viewer-scoped events + optimistic reconcile. Live-e2e slices: 1 worker-scoped Laravel+Reverb+queue+playground fixture (per-worker `_test` DB) → 2 chatom-actor test guard + Echo authorizer → 3 `window.__chatTest` bus + first A-sends/B-receives test → 4 toOthers()/after-commit/reconnect tests → 5 CI job (workers:1, artifacts).

### Phase 4 — Playground live poll verification
Run playground (`vite :5173`) against the live backend; drive poll voting via Playwright MCP (single + multiselect + foreign live update); screenshots light/dark. Needs `npx playwright install chromium` once (owner's box if sandboxed).

### Phase 5 — Slice 8: React + Flutter renderers + conformance
See `planning/research/renderers.md`. Render slices: 1 extract render-core + registry contract into `@chatom/client` (Vue adapter becomes thin) → 2 productionize React custom walker + poll node (SDK-driven vote) → 3 Flutter (`clients/flutter`) custom widget-tree builder + poll widget → 4 semantic design-token dictionary + per-platform adapters → 5 map/image render-only across all three → 6 (later) super_editor Flutter editing. Conformance slices: 1 spec + YAML fixture format + shared-testkit + first core fixture → 2 Vue reference "approve" mode → 3 React cert → 4 poll round-trip fixture (flagship) → 5 Flutter cert + goldens → 6 matrix CI + "approve fixtures" gate.

### Phase 6 — Follow-ups + PR
- ✅ DONE (e75d348 + d5eb867): Generator double-vendor-prefix bug — `MakeExtensionCommand` now collapses the vendor segment when it equals the framework vendor (`chatom.poll` → `chatom_poll_extensions`, matching the shipped poll package; third-party `acme.foo` → `chatom_acme_foo_extensions`). Covered by 6 tests (collapse + ground-truth parity + third-party + `--force` prune + `--source` weave present/absent).
- ✅ DONE (e75d348): `--source` woven into the payload stub as an `@see` FQCN reference; `--force` prunes the prior child-table migration (double-anchored `_create_<table>_table` match — verified it cannot over-delete a sibling like `chatom_poll_votes`); `ExtensionActionController` stale docblock corrected.
- ✅ DONE (e75d348): Dead code — removed `tests/Support/Poll/PollTestCase.php` (extended by nobody); `DocumentValidator` redundant `has()`+try/catch removed and `reject()` `: void`→`: never` (invariant verified: after `has()` proves registration, `get()` cannot throw).
- ✅ DONE (8c02d09): Doc drift — `ui-sdk-plan.md` pnpm→npm workspaces. (Stray root PNGs are Playwright screenshot artifacts, untracked, harmless; `rm` sandbox-blocked.)
- ✅ ALREADY CORRECT: `ExtensionTypeDefinition::guard()` already verifies handler/payload/model class-strings implement their interfaces via `is_a(..., allow_string: true)` (covered in `ExtensionTypeDefinitionTest`). No change needed.
- ⏳ DEFERRED: Idempotency shared cache store (redis/database) for multi-worker + warn-once on array/null driver — separate infra concern, not a quick follow-up.
- ⏳ OWNER: push branch, open PR (left to the owner — no push in these runs).

### Phase 7 — Remaining tail
Release/tagging, VitePress docs for forum + voice + projection, OQ cleanup (`message_rejected` surface reason as distinct code; search-hydration re-scope for external drivers; AttachmentService path from resolved panel).

## Deferred (explicitly out of v1)
Forum: nested mode, federation/ActivityPub, auto-promotion trust levels, Meili/Manticore. Voice: transcription, audio moderation, long "clip" type, resumable upload. Renderers: super_editor native editing.
