# Voice dossier — chatom (questions 8-9)

Research date: 2026-06-30. Engine: Perplexity (deep on Q8; advanced web on Q9).
Project frame: Laravel + Vue chat. Attachment table has `meta` jsonb. `AttachmentType::Voice` enum already exists. Typed extension-node framework (custom NODES in the ProseMirror/TipTap JSON document; stateful extensions also get a typed child table). StorageDriver contract, transactional Outbox, queued pipeline pipes.

---

## Executive summary

1. **Model: voice message = a typed extension node `voice_message` in the document, backed by exactly one `Attachment(type=Voice/audio)`.** Both, not either/or. The attachment is the file-backed source of truth (storage/MIME/duration/waveform in `meta` jsonb); the node carries chat-semantic behavior (bubble render, played/unplayed state, gesture rules, transcript actions). `AttachmentType::Voice` already exists — good. This mirrors chatom's existing pattern (poll = node + typed child table; here node + attachment).
2. **Record in the browser with MediaRecorder + runtime MIME probing (`isTypeSupported`).** Prefer `audio/webm;codecs=opus` → `audio/ogg;codecs=opus` → `audio/mp4;codecs=mp4a.40.2` only as a tested fallback. Mono, 24–32 kbps Opus for speech (~180–240 KB/min; target well under 500 KB/min). Don't hard-code one container — support varies by browser.
3. **Never trust the client for duration/waveform/codec/duration/filename.** Server probes with ffprobe/ffmpeg, derives canonical duration, validates size+length caps, then stores canonical metadata in `Attachment.meta`. Live waveform during recording = Web Audio AnalyserNode (UI feedback only); **persisted** waveform = decode-once peak extraction server-side (deterministic, compact).
4. **Pipeline split: synchronous = accept-the-blob only; async = everything CPU-heavy/billed/retryable.** Sync: auth/quota, hard byte guard, store raw via StorageDriver, create attachment row status=uploaded, probe media → trusted duration/mime/size, emit Outbox `voice_message.uploaded`. Async (queued pipes advancing status uploaded→validated→normalized→transcribed→moderated→ready): ffmpeg normalize to Opus, waveform extraction, STT transcription, moderation, search indexing.
5. **Transcription (Whisper/cloud STT) stored alongside audio** for full-text search + a11y. Index normalized transcript text into SearchDriver; keep full structured transcript JSON (segment timestamps) in object storage / side table referenced from `Attachment.meta`, so it's versionable and re-runnable. Whisper API ≈ $0.006/min, 25 MB/request limit → another reason to cap voice-note length short.
6. **Upload: single multipart for short capped notes (default); resumable/chunked only when needed** (flaky mobile, longer clips, direct-to-S3). Laravel supports temporary upload URLs (s3/local) for direct-to-object-storage. Playback via byte-range requests (object stores support natively; if proxying through Laravel for auth, preserve Range/Accept-Ranges/Content-Range/Content-Length/Content-Type).

---

## Analog teardown (product patterns)

- **WhatsApp**: press-and-hold record; **slide-to-cancel**; preview-before-send with timestamp seeking; **played vs unplayed** distinguished by mic-indicator color; transcripts feature. Slide-to-cancel is a learned pattern.
- **Slack clips**: playback-speed control, captions/transcripts, **5-minute max** clip length (good upper bound to separate "voice note" from "long async update").
- **iMessage**: review/append/cancel, optional auto-expiration after 2 min, Keep action → retention is a product decision.
- **Signal/Telegram**: same core kit — press-hold, lock-to-record (slide up), scrubbable waveform, 1x/1.5x/2x speed.
- **Table-stakes UX**: press-and-hold start, slide-left cancel, slide-up lock (then pause/resume/send/cancel), preview-before-send (safer) or auto-send (faster), scrubbable waveform, 1x/1.5x/2x speed, resume, played/unplayed state, warn at 80–90% of cap + auto-stop at max.

---

## Recommended design FOR chatom

### Data model (both: node + attachment)
- **Attachment** (`type = Voice`): canonical file artifact. `meta` jsonb holds: `duration_ms`, `sample_rate`, `channels`, `bitrate_kbps`, `codec`, `container`, `mime_detected`, `size_bytes`, `waveform_peaks` (small int array), `waveform_version`, `normalized_mime`, `transcript` `{status, ref}`, `moderation` `{status}`, pipeline timestamps. Server is the source of truth for ALL of these.
- **`voice_message` extension node** in the document: references the one attachment id; carries `kind:"voice_message"` for rendering/business logic; played-state analytics, transcript actions, composer behavior. Do NOT make it node-only (loses first-class stored file clarity); do NOT make it attachment-only (loses chat-semantic node rendering).

Example `Attachment.meta`:
```json
{ "kind":"voice_message","duration_ms":18342,"waveform_peaks":[12,18,25,21,9,6,14],
  "waveform_version":1,"channels":1,"sample_rate":48000,"bitrate_kbps":24,
  "codec":"opus","container":"webm","normalized_mime":"audio/ogg",
  "transcript":{"status":"ready","ref":"voice-messages/.../transcript-v1.json"},
  "moderation":{"status":"ok"} }
```

### Recording (Vue)
- MediaRecorder; probe via `MediaRecorder.isTypeSupported()`; order webm/opus → ogg/opus → mp4/aac fallback. Mono, 24–32 kbps Opus. Live waveform via AnalyserNode (display only). Gestures: press-hold start, slide-left cancel (threshold), slide-up lock → pause/resume/send/cancel.
- Waveform bar counts: 40–64 bars compact bubble; 80–120 bars expanded scrubbable player; **100 bars** as a single default everywhere. Store min/max or absolute peak envelope per bucket, NOT raw samples. Scrub = map pointer → normalized duration → seek timestamp.
- Limits: quick voice note 2–5 min hard cap; warn at 80–90%, auto-stop at max.

### Backend pipeline (reuse StorageDriver / Outbox / queued pipes)
**Synchronous (accept blob, return id fast):**
1. Auth + quota + request-level hard byte guard.
2. Store raw object via **StorageDriver** (streamed; Flysystem putFile/store).
3. Create `attachments` row `status=uploaded`.
4. ffprobe the media → populate trusted `meta.duration_ms`, `meta.mime_detected`, `meta.size_bytes`; reject early if invalid / over caps.
5. Emit **Outbox** event `voice_message.uploaded`.

**Asynchronous (queued pipes, advance status):**
- `NormalizePipe` — ffmpeg → Opus/Ogg derivative (predictable downstream profile).
- `WaveformPipe` — decode normalized audio → extract ~100 peaks → `meta.waveform_peaks` + version.
- `TranscribePipe` — STT (Whisper API or self-hosted whisper.cpp) → store structured transcript JSON sidecar in object storage + searchable text; set `meta.transcript`.
- `ModeratePipe` — transcript-based moderation async (don't block upload unless strict pre-publication safety); escalate to audio-level/human review only for flagged/high-risk.
- `IndexPipe` — index normalized transcript text into **SearchDriver**.
- Mark attachment `ready` only after required gates pass.
Status machine: `uploaded → validated → normalized → transcribed → moderated → ready`.

### Storage layout (S3 via StorageDriver, scoped disks)
- Scope one disk/prefix for **raw uploads**, another for **normalized derivatives** (cleaner permissions, no path mixing).
- Deterministic machine-owned keys (no user filenames; safe chars; ≤1024 bytes; flat case-sensitive keyspace):
  `voice-messages/{tenant_or_panel}/{yyyy}/{mm}/{attachment_ulid}/original.{ext}` + siblings `normalized.opus`, `waveform-v1.json`, `transcript-v1.json`, `moderation-v1.json`.
- Keep original (forensics/reprocessing) + serve normalized derivative (playback consistency).

### Streaming
- Prefer signed URLs / direct object serving (object stores support byte-range natively → seeking + partial fetch). If proxying through Laravel for authorization, preserve Range/Accept-Ranges/Content-Range/Content-Length/Content-Type or seeking breaks.

### Upload mode
- Default: single multipart for short capped notes (simpler, easy to make transactional with the Attachment row).
- Resumable/chunked + direct-to-S3 (temporary upload URLs) only when: flaky mobile, longer clips, or files exceeding the request budget. Flow: initiate session in Laravel → upload parts to object storage → finalize in Laravel → start queued pipeline.

---

## Phased vertical slices (tracer bullets)

1. **`voice_message` node + Attachment(type=Voice) wiring + sync upload (single multipart) + ffprobe duration validation.** Renders a non-scrubbable bubble with duration. End-to-end thinnest path. (Reuses StorageDriver, existing AttachmentType::Voice, extension-node framework.)
2. **Waveform: async WaveformPipe → meta.waveform_peaks; Vue scrubbable waveform + 1x/1.5x/2x + played/unplayed state.** (Depends on 1.)
3. **Normalization: async NormalizePipe (ffmpeg→Opus) + byte-range streaming via signed URLs.** (Depends on 1.)
4. **Transcription: async TranscribePipe (Whisper) + transcript sidecar + SearchDriver indexing + a11y captions.** (Depends on 3.)
5. **Moderation: async ModeratePipe on transcript + soft-visibility-to-sender until ready.** (Depends on 4.)
6. **Resumable/chunked + direct-to-S3 upload (temporary upload URLs)** for longer clips / flaky networks. (Depends on 1; only if product needs it.)

---

## Open questions for the owner (genuine forks only)

1. **Voice-note length cap & "long clip" split:** single 2–5 min voice-note pipeline, or a separate richer "clip" message type for longer async updates (Slack's 5-min model)? Affects upload mode (single vs chunked) and STT cost envelope.
2. **Transcription: managed Whisper API vs self-hosted whisper.cpp?** Managed = low ops, ~$0.006/min, data leaves infra; self-hosted = privacy/offline/predictable high-volume cost. Forks the TranscribePipe impl and the STT-by-default decision (transcribe every note vs on-demand).
3. **Pre-publication moderation strictness:** accept-then-moderate (default, voice visible to sender immediately) vs strict pre-publication block (regulated deployments). Forks the status gate before `ready`.
4. **Keep original upload alongside normalized, or normalized-only?** Original enables reprocessing/forensics but doubles storage. Recommendation = keep original (cheap, future model upgrades), but confirm storage budget.

## Risks
- Trusting client duration/waveform → spoofed/wrong UI + STT cost abuse. Mitigation: server ffprobe + caps, server-side waveform.
- Synchronous ffmpeg/STT in the upload request → slow UX, timeouts. Mitigation: only accept-blob is sync; heavy work queued.
- Broken seeking when proxying audio. Mitigation: preserve Range headers, or use signed object URLs.
- Container/codec assumptions → recording fails on some browsers. Mitigation: runtime isTypeSupported probing + fallback chain.
- Whisper 25 MB/request + per-minute cost. Mitigation: short caps; chunk only if needed.

## Citations (deduped)
- slack.com/features/clips ; slack.com/help/articles/4406235165587 ; faq.whatsapp.com/1044960269529733 ; faq.whatsapp.com/657157755756612 ; faq.whatsapp.com/241617298315321 ; support.apple.com/en-ie/guide/iphone/iph2e42d3117/ios
- developer.mozilla.org/.../MediaRecorder/isTypeSupported_static ; developer.mozilla.org/.../MediaRecorder/mimeType
- laravel.com/docs/13.x/filesystem ; tokenmix.ai/blog/whisper-api-pricing ; diyai.io/ai-tools/speech-to-text/openai-whisper-api-pricing-2026 ; linkstartai.com/en/agents/openai-whisper
