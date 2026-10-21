---
title: Voice messages
description: The axiomasoft/chatom-voice-message package — a voice_message extension node over an audio attachment, with a server-authoritative ffprobe/ffmpeg duration + waveform probe bound over core's Null default.
outline: [2, 3]
---
<!-- Generated from packages/voice-message/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Voice messages

`axiomasoft/chatom-voice-message` adds a **voice message** to chatom: a render-only `voice_message` node that points at an audio attachment already carried by the message, enriched at upload with a **server-authoritative** duration and waveform. It is the audio analogue of the built-in `chatom.image` — same shape, same zero-new-storage design, but for audio.

The package ships **no migration and no child table**. The only genuinely new logic is a duration/waveform *probe* bound over core's Null default. Everything else — the node, the allowlist, the attachment — reuses existing machinery.

[[toc]]

## Installing the package

```bash
composer require axiomasoft/chatom-voice-message
npm install @axiomasoft/chatom @axiomasoft/chatom-voice-message
```

The npm package provides `/vue` and `/react` renderers and their `/style.css` exports. The server package requires `symfony/process` and `ext-fileinfo`; Composer installs its PHP dependencies. Files use core's `MessageFileSource` SPI. Install `axiomasoft/chatom-attachments` for the supplied upload implementation, or provide your own file source.

The `Chatom\VoiceMessage\VoiceMessageServiceProvider` is auto-discovered. On `register()` it:

1. **Registers the `chatom.voice-message` plugin** (`VoiceMessagePlugin`). Its `NodeDefinition` is what makes the document allowlist accept a `chatom.voice-message` node; it also contributes the probe and waveform config sections and the `voice-message.ffprobe` doctor slice.
2. **Registers the real probe** — `FfprobeMediaProbe` for `MediaKind::Voice` through `PluginRegistrar::mediaProbe()`, so a voice-message upload gains a measured `duration_ms`.

::: tip ffmpeg / ffprobe on the host
The probe shells out to `ffprobe` and `ffmpeg`. They must be on the server's `PATH` for the probe to measure a duration — see the [failure split](#required-vs-best-effort) below for exactly what happens when they are missing.
:::

## The `chatom.voice-message` extension-node

The kind is declared by `VoiceMessageNode::definition()`, a `NodeDefinition` registered with `PluginRegistrar::node()`:

| Field | Value | Meaning |
| --- | --- | --- |
| `version` | `1` | |
| `codec` | `VoiceMessageCodec` | decodes the data into `VoiceMessageData`, which validates the node's `attachmentIndex` |
| `handler` | none | render-only — no action round-trip |
| `storage` | `NodeStorage::External` | the node points at an existing attachment; carries no state of its own |
| `reference` | `ReferencePolicy::Snapshot` | a self-contained node in the document |
| `kind` | `NodeKind::Block` | its own line |

With `chatom.voice-message` disabled in `chatom.plugins.disabled`, a stored voice-message node reads as `status: unknown` (`reason: unregistered`) and attachments keep working.

This is the same block as `chatom.image`, but for audio. See [the extension framework](/concepts/per-viewer-projection#the-extension-framework) for what each field means.

### The `voice_message` node

`VoiceMessageData` is a hand-rolled `final readonly` DTO — the package stays `illuminate/*`-only. The node holds only the index into the message's `attachments[]`:

```json
// a voice_message node in a message message-document
{ "type": "extension", "attrs": { "ext": "chatom.voice-message", "instanceId": "v1", "version": 1, "data": { "attachmentIndex": 0 } } }
```

| Field | Rules | Notes |
| --- | --- | --- |
| `attachmentIndex` | `required, integer, min:0` | The index into `attachments[]`. Bound-checked against the actual list at attach time (the same check `chatom.image` relies on). |

**Duration is deliberately not part of the node.** The renderer reads it from the referenced attachment's `meta.duration_ms`, which the upload path filled from the server-authoritative probe — never a client-supplied value.

## The server-authoritative probe

Voice-note duration and waveform are facts a client must never be trusted for (a client could fake a "10:00" bubble on a 3-second clip). chatom exposes a core seam — the `MediaProbe` — that the upload path runs the raw file past, and `axiomasoft/chatom-voice-message` registers a real implementation for `MediaKind::Voice`.

### The `MediaProbe` seam

`Chatom\Storage\Contracts\MediaProbe` is a core contract — the server-authoritative probing seam for an upload. A plugin registers one probe per `MediaKind` with `PluginRegistrar::mediaProbe()`; a second probe of the same kind is a compile error and the last never wins.

```php
namespace Chatom\Storage\Contracts;

interface MediaProbe
{
    public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult;
}
```

| Implementation | Package | Behaviour |
| --- | --- | --- |
| no probe registered (default) | core | The upload keeps the facts it has. Core stays byte-identical out of the box; no binary required, no value fabricated. |
| `FfprobeMediaProbe` | `axiomasoft/chatom-voice-message` | Measures a real `duration_ms` (+ codec) and best-effort waveform for `MediaKind::Voice`. |

::: warning Never fabricate a value
The contract's rule: an implementation that cannot probe honestly must **throw**, not invent a number. A probe is called for its own kind only.
:::

### `FfprobeMediaProbe`

Registered for **`MediaKind::Voice` only** — the probe of any other kind is not this class (so it is inert for images/videos/documents). For a voice-message file it:

Before either binary runs, the probe requires a regular file inside the system temporary
or configured PHP upload temporary directory, rejects a symlink, verifies `audio/*` with
`finfo`, and enforces `probe.max_bytes` (25 MiB by default). Direct PHP callers must
provide a temporary upload, too. Guard failures use fixed `probe_*` reasons. Binary
failure reasons replace the input path with `<input>` and retain at most 200 bytes.
`chatom:doctor` runs each binary’s `-version` with a two-second timeout; unavailable
ffmpeg produces a warning because waveform extraction is best-effort.

**1. Measures the duration (`ffprobe`) — required.**

```
ffprobe -v error -protocol_whitelist file -show_entries format=duration:stream=codec_name -of json file:<realpath>
```

`duration_ms = round(format.duration × 1000)`; the first stream's `codec_name` rides along as `codec`.

**2. Distils a waveform (`ffmpeg`) — best-effort.**

```
ffmpeg -nostdin -protocol_whitelist file -i file:<realpath> -ac 1 -ar 8000 -t <max_seconds> -f s16le -
```

The decoded mono signed-16-bit LE PCM is downsampled into `waveform.peaks` buckets, each the normalized (**0..100**) peak absolute amplitude within it, emitted as `{ waveform_peaks: int[], waveform_version: 1 }`.

The enriched attachment metadata therefore looks like:

```json
{
  "duration_ms": 4200,
  "codec": "opus",
  "waveform_peaks": [3, 18, 42, 61, 55, 30, 12, 4],
  "waveform_version": 1
}
```

::: tip Little-endian, host-independent
The PCM is read with `unpack('v*')` — unsigned 16-bit **little-endian** explicitly, matching `ffmpeg -f s16le`. (`'s*'` would be host byte order and silently byte-swap peaks on a big-endian host.) The unsigned value is mapped back to its signed magnitude before taking the per-bucket peak.
:::

### Required vs best-effort {#required-vs-best-effort}

The probe splits its two facts **honestly**, so a missing binary degrades predictably rather than fabricating:

| Fact | Policy | On failure |
| --- | --- | --- |
| **Duration** | **Required** | If `ffprobe` is absent or fails (or yields no numeric duration), the probe throws `MediaProbeUnavailableException` and the **upload aborts**. A duration is never guessed. |
| **Waveform** | **Best-effort** | If `ffmpeg` is absent or the decode/peak step fails, `waveform_peaks`/`waveform_version` are simply omitted and the upload proceeds with the duration alone. Fake/zero peaks are never emitted. |

::: warning Synchronous extraction — size-cap your voice notes
Waveform extraction runs **synchronously at upload**. `ffmpeg` decodes faster than realtime, so the `-t <max_seconds>` cap is load-bearing: without it a small, highly-compressed but hours-long upload would emit an unbounded PCM stream that OOMs the upload worker. Peaks cover at most the first `max_seconds` of an over-long clip (acceptable degradation); the 15-second per-invocation wall-clock timeout is a backstop. Async/queued extraction is a deferred slice.
:::

## Configuration

```php
// config/chatom-voice-message.php
'probe' => [
    'timeout_seconds' => 15,
    'max_bytes' => 25 * 1024 * 1024,
],
'waveform' => [
    'peaks' => 64,        // buckets the clip is distilled into (one 0..100 amplitude each)
    'max_seconds' => 300, // hard cap (ffmpeg -t) on how much audio is decoded for the envelope
],
```

- **`waveform.peaks`** — a modest, fixed bucket count keeps the meta compact and the client render trivial. A clip with *fewer* samples than buckets yields fewer peaks (one per available sample), never padded zeros — the renderer treats the array length as the bar count.
- **`waveform.max_seconds`** — set it at or above your longest allowed voice note (a 2–5 min cap is a sensible target).

## Binding your own probe

Only one probe exists per kind, so a second `MediaKind::Voice` probe from another plugin fails the plugin graph. To fake the probe in tests, bind the core `MediaProbe` contract:

```php
// In a test — answer uploads with the deterministic probe instead of shelling out.
$this->app->instance(MediaProbe::class, new FakeMediaProbe);
```

`axiomasoft/chatom-voice-message` ships `Chatom\VoiceMessage\Testing\FakeMediaProbe` for exactly this — a deterministic probe that returns canned duration/waveform without spawning `ffprobe`/`ffmpeg`.

## See also

- [Attachments API](/packages/attachments/attachments) — the upload round trip and the `MediaKind` MIME mapping (`audio/*` → `voice`).
- [Per-viewer projection](/concepts/per-viewer-projection#the-extension-framework) — the extension framework and storage modes `chatom.voice-message` plugs into (`chatom.voice-message` is a render-only `storage:attachment` kind; a stateful `storage:child_table` kind like `chatom.poll` sits at the other end of the same axis).
- [Extending chatom](/advanced/extending) — custom pipes, drivers and per-space overrides.

## Query to index

This package owns no tables.
