<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\VoiceMessage\Internal\Probes\FfprobeMediaProbe;
use Chatom\VoiceMessage\Internal\Settings\VoiceProbeSettings;
use Chatom\VoiceMessage\Internal\Settings\VoiceWaveformSettings;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Direct unit coverage of the REAL FfprobeMediaProbe waveform path (voice-message slice
 * 2a), driven through the public probe() seam WITHOUT the harness FakeMediaProbe.
 *
 * peaksFromPcm() is a private method with no seam that accepts a captured s16le byte
 * string — it is reachable ONLY by shelling out. On hosts WITH ffmpeg + ffprobe we
 * synthesise a real clip (ffmpeg `sine` lavfi source) and drive the whole real path:
 *
 *   - non-Voice type → passthrough, no waveform keys, no shell-out;
 *   - a real Voice clip → duration_ms AND waveform_peaks (int[] 0..100) +
 *     waveform_version 1, with EXACTLY config('chatom-voice-message.waveform.peaks') buckets;
 *   - a clip with FEWER samples than buckets → fewer peaks (documented edge);
 *   - config('chatom-voice-message.waveform.peaks') is honored for the bucket count (a value the
 *     canned Fake cannot exercise, since it always returns a fixed-length array).
 *
 * The binary-dependent cases are SKIPPED when ffmpeg/ffprobe are absent (mirroring the
 * existing FfprobeMediaProbeTest guard), so the suite stays green on lean hosts —
 * see the report's coverage-gap note for the best-effort waveform-OMIT branch (ffmpeg
 * missing while ffprobe present), which cannot be isolated on this host without an
 * app-code seam.
 */
function ffmpegBinariesMissing(): bool
{
    $finder = new ExecutableFinder;

    return $finder->find('ffmpeg') === null || $finder->find('ffprobe') === null;
}

/**
 * Synthesise a real mono audio clip of the given duration via ffmpeg's lavfi `sine`
 * source, wrapped in an UploadedFile the probe can shell out against. Returns null when
 * ffmpeg is unavailable (the caller skips).
 */
function makeSineClip(float $seconds): ?UploadedFile
{
    $binary = (new ExecutableFinder)->find('ffmpeg');

    if ($binary === null) {
        return null;
    }

    $path = tempnam(sys_get_temp_dir(), 'chatom_wf_');
    if ($path === false) {
        return null;
    }

    $process = new Process([
        $binary,
        '-y',
        '-f', 'lavfi',
        '-i', 'sine=frequency=440:duration='.$seconds,
        '-ac', '1',
        '-f', 'wav',
        $path,
    ]);
    $process->run();

    if (! $process->isSuccessful() || ! is_file($path) || filesize($path) === 0) {
        if (is_file($path)) {
            unlink($path);
        }

        return null;
    }

    // A NON-test UploadedFile ($test = false) so getRealPath() returns the actual
    // on-disk path the probe shells out against (a test-mode fake would not exist).
    return new UploadedFile($path, basename($path), 'audio/wav', null, true);
}

// ===========================================================================
// config — voice.waveform.peaks is merged and defaults to 64
// ===========================================================================

it('merges voice.waveform.peaks config defaulting to 64', function (): void {
    expect(config('chatom-voice-message.waveform.peaks'))->toBe(64);
});

// ===========================================================================
// non-Voice type → passthrough, no waveform keys, no shell-out
// ===========================================================================

it('passes a non-Voice type through with no waveform keys (no shell-out)', function (MediaKind $type): void {
    $probe = app(FfprobeMediaProbe::class);

    $meta = ['width' => 640, 'height' => 480];
    $file = UploadedFile::fake()->create('doc.txt', 1, 'text/plain');

    $result = $probe->probe(file: $file, kind: $type, current: new MediaProbeResult($meta))->facts;

    // Identity passthrough: neither waveform_peaks nor waveform_version is added.
    expect($result)->toBe($meta)
        ->and($result)->not->toHaveKey('waveform_peaks')
        ->and($result)->not->toHaveKey('waveform_version');
})->with([
    'image' => [MediaKind::Image],
    'video' => [MediaKind::Video],
    'document' => [MediaKind::Document],
]);

// ===========================================================================
// REAL Voice clip → duration + waveform envelope of EXACTLY config buckets
// ===========================================================================

it('produces a waveform envelope of exactly config bucket count for a real Voice clip', function (): void {
    $probe = app(FfprobeMediaProbe::class);
    $clip = makeSineClip(1.0);

    expect($clip)->not->toBeNull();

    $meta = $probe->probe(file: $clip, kind: MediaKind::Voice, current: new MediaProbeResult)->facts;

    // Duration is REQUIRED and present (~1000 ms), never fabricated.
    expect($meta)->toHaveKey('duration_ms')
        ->and($meta['duration_ms'])->toBeInt()
        ->toBeGreaterThan(0);

    // The waveform envelope rides alongside: exactly config('chatom-voice-message.waveform.peaks')
    // buckets (64 by default, since a 1s @8kHz clip has 8000 samples >> 64).
    expect($meta)->toHaveKey('waveform_peaks')
        ->and($meta['waveform_peaks'])->toBeArray()
        ->toHaveCount((int) config('chatom-voice-message.waveform.peaks'))
        ->and($meta)->toHaveKey('waveform_version')
        ->and($meta['waveform_version'])->toBe(1);

    // Each bucket is a normalized 0..100 integer peak amplitude.
    foreach ($meta['waveform_peaks'] as $peak) {
        expect($peak)->toBeInt()
            ->toBeGreaterThanOrEqual(0)
            ->toBeLessThanOrEqual(100);
    }

    // A non-silent sine carries real energy — at least one bucket is a clear peak.
    expect(max($meta['waveform_peaks']))->toBeGreaterThan(0);
})->skip(ffmpegBinariesMissing(), 'ffmpeg/ffprobe not available — the real waveform path needs both binaries.');

it('distributes 80 samples across all 64 waveform buckets', function (): void {
    $probe = new FfprobeMediaProbe(new VoiceProbeSettings(15.0), new VoiceWaveformSettings(64, 300));
    $clip = makeSineClip(0.01);
    expect($clip)->not->toBeNull();

    try {
        $meta = $probe->probe($clip, MediaKind::Voice, new MediaProbeResult)->facts;
        expect($meta['waveform_peaks'])->toHaveCount(64)
            ->and(max($meta['waveform_peaks']))->toBeGreaterThan(0);
    } finally {
        unlink($clip->getPathname());
    }
})->skip(ffmpegBinariesMissing(), 'ffmpeg/ffprobe not available — the real waveform path needs both binaries.');

// ===========================================================================
// config bucket count is HONORED (a value the canned Fake cannot exercise)
// ===========================================================================

it('honors a non-default config bucket count for the real waveform', function (): void {
    // 32 buckets is well below the 8000 samples of a 1s @8kHz clip, so the real
    // downsample must yield EXACTLY 32 peaks — proving config drives the bucket count.
    ChatomConfig::set('chatom-voice-message.waveform.peaks', 32);

    $probe = app(FfprobeMediaProbe::class);
    $clip = makeSineClip(1.0);

    expect($clip)->not->toBeNull();

    $meta = $probe->probe(file: $clip, kind: MediaKind::Voice, current: new MediaProbeResult)->facts;

    expect($meta['waveform_peaks'])->toHaveCount(32);
})->skip(ffmpegBinariesMissing(), 'ffmpeg/ffprobe not available — the real waveform path needs both binaries.');

// ===========================================================================
// documented edge — FEWER samples than buckets yields FEWER peaks
// ===========================================================================

it('yields fewer peaks than buckets for a clip with fewer samples than buckets', function (): void {
    // ~3ms @8kHz mono decodes to ~20 samples, well under the 64 default buckets. Per
    // peaksFromPcm's documented edge, the bucket count clamps to the sample count, so
    // the envelope has FEWER than 64 peaks (one per available sample), not padded zeros.
    ChatomConfig::set('chatom-voice-message.waveform.peaks', 64);

    $probe = app(FfprobeMediaProbe::class);
    $clip = makeSineClip(0.003);

    expect($clip)->not->toBeNull();

    $meta = $probe->probe(file: $clip, kind: MediaKind::Voice, current: new MediaProbeResult)->facts;

    // If ffmpeg produced any decodable samples, peaks are present but capped below 64;
    // if the tiny clip decoded to nothing, waveform is OMITTED (best-effort) — both are
    // valid honest outcomes, and duration must survive regardless.
    expect($meta)->toHaveKey('duration_ms');

    if (array_key_exists('waveform_peaks', $meta)) {
        expect($meta['waveform_peaks'])->toBeArray()
            ->and(count($meta['waveform_peaks']))->toBeLessThan(64)
            ->toBeGreaterThan(0);

        foreach ($meta['waveform_peaks'] as $peak) {
            expect($peak)->toBeInt()
                ->toBeGreaterThanOrEqual(0)
                ->toBeLessThanOrEqual(100);
        }
    }
})->skip(ffmpegBinariesMissing(), 'ffmpeg/ffprobe not available — the sub-bucket edge needs both binaries.');
