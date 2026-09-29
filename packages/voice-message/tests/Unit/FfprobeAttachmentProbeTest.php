<?php

declare(strict_types=1);

use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\VoiceMessage\Exceptions\MediaProbeUnavailableException;
use Chatom\VoiceMessage\Internal\Probes\FfprobeAttachmentProbe;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Direct unit coverage of the REAL FfprobeAttachmentProbe (voice slice 1), WITHOUT
 * depending on a canned duration:
 *
 *   - a non-Voice type is a pure passthrough (returns $meta unchanged, never shells out);
 *   - a Voice file the real ffprobe cannot parse → MediaProbeUnavailableException
 *     (config-honesty: the probe NEVER fabricates a duration);
 *   - a Voice file when the ffprobe binary is unreachable on PATH → the same
 *     exception via the binary-missing branch.
 *
 * These paths are exercised against the genuine implementation (not the harness's
 * FakeAttachmentProbe). The happy-path JSON PARSING of a real ffprobe -print_format
 * json -show_format sample is NOT covered here: the parse() step is a private method
 * with no seam that accepts a captured JSON string without shelling out, and this
 * suite runs with no guaranteed real audio fixture. See the report's coverage gap.
 */

// ===========================================================================
// 1. non-Voice type → pure passthrough, no shell-out
// ===========================================================================

it('passes non-Voice types through untouched without probing', function (AttachmentType $type): void {
    $probe = app(FfprobeAttachmentProbe::class);

    $meta = ['width' => 640, 'height' => 480];

    // A .txt temp file (never a valid media stream): were the probe to shell out on a
    // non-Voice type it would fail — a clean passthrough proves it does not.
    $file = UploadedFile::fake()->create('doc.txt', 1, 'text/plain');

    expect($probe->enrich(file: $file, type: $type, meta: $meta))->toBe($meta);
})->with([
    'image' => [AttachmentType::Image],
    'video' => [AttachmentType::Video],
    'document' => [AttachmentType::Document],
]);

it('returns the meta array by identity for a non-Voice type (empty meta)', function (): void {
    $probe = app(FfprobeAttachmentProbe::class);

    $file = UploadedFile::fake()->image('p.jpg');

    expect($probe->enrich(file: $file, type: AttachmentType::Image, meta: []))->toBe([]);
});

// ===========================================================================
// 2. Voice type the real ffprobe cannot parse → throws (never fabricates)
// ===========================================================================

it('throws MediaProbeUnavailableException when ffprobe fails on an unparsable Voice file', function (): void {
    $probe = app(FfprobeAttachmentProbe::class);

    // A fake "audio" file carries no real audio stream, so the real ffprobe exits
    // non-zero (or reports no duration) — either way an honest failure, never a
    // fabricated duration.
    $file = UploadedFile::fake()->create('note.ogg', 4, 'audio/ogg');

    expect(fn () => $probe->enrich(file: $file, type: AttachmentType::Voice, meta: []))
        ->toThrow(MediaProbeUnavailableException::class);
})->skip(
    (new ExecutableFinder)->find('ffprobe') === null,
    'ffprobe binary not available — the probe-fails branch needs the real binary present.',
);

// ===========================================================================
// 3. Voice type with the ffprobe binary unreachable on PATH → throws
// ===========================================================================

it('throws MediaProbeUnavailableException when the ffprobe binary is not on PATH', function (): void {
    $probe = app(FfprobeAttachmentProbe::class);

    $file = UploadedFile::fake()->create('note.ogg', 4, 'audio/ogg');

    // Blank the PATH so Symfony's ExecutableFinder cannot locate ffprobe, driving the
    // binary-missing branch deterministically regardless of the host. Restored after.
    $originalPath = getenv('PATH');

    try {
        putenv('PATH=');

        expect(fn () => $probe->enrich(file: $file, type: AttachmentType::Voice, meta: []))
            ->toThrow(MediaProbeUnavailableException::class);
    } finally {
        putenv($originalPath === false ? 'PATH' : 'PATH='.$originalPath);
    }
});

it('rejects oversized ffprobe output before decoding it', function (): void {
    $directory = sys_get_temp_dir().'/chatom-probe-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $binary = $directory.'/ffprobe';
    file_put_contents($binary, "#!/bin/sh\n/usr/bin/head -c 70000 /dev/zero\n");
    chmod($binary, 0755);
    $originalPath = getenv('PATH');

    try {
        putenv('PATH='.$directory.':'.$originalPath);
        $file = UploadedFile::fake()->create('note.ogg', 1, 'audio/ogg');

        expect(fn () => (app(FfprobeAttachmentProbe::class))->enrich($file, AttachmentType::Voice, []))
            ->toThrow(MediaProbeUnavailableException::class, 'probe output exceeded its byte limit');
    } finally {
        putenv($originalPath === false ? 'PATH' : 'PATH='.$originalPath);
        @unlink($binary);
        @rmdir($directory);
    }
});

it('fails a stalled ffprobe at the configured bounded timeout', function (): void {
    $directory = sys_get_temp_dir().'/chatom-probe-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $binary = $directory.'/ffprobe';
    file_put_contents($binary, "#!/bin/sh\nsleep 2\n");
    chmod($binary, 0755);
    $originalPath = getenv('PATH');
    ChatomConfig::set('chatom-voice-message.probe.timeout_seconds', 0.1);

    try {
        putenv('PATH='.$directory.':'.$originalPath);
        $file = UploadedFile::fake()->create('note.ogg', 1, 'audio/ogg');

        expect(fn () => (app(FfprobeAttachmentProbe::class))->enrich($file, AttachmentType::Voice, []))
            ->toThrow(MediaProbeUnavailableException::class);
    } finally {
        putenv($originalPath === false ? 'PATH' : 'PATH='.$originalPath);
        @unlink($binary);
        @rmdir($directory);
    }
});

it('keeps the measured duration but omits an oversized waveform', function (): void {
    $directory = sys_get_temp_dir().'/chatom-probe-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $ffprobe = $directory.'/ffprobe';
    $ffmpeg = $directory.'/ffmpeg';
    file_put_contents($ffprobe, "#!/bin/sh\nprintf '{\"format\":{\"duration\":\"1.0\"}}'\n");
    file_put_contents($ffmpeg, "#!/bin/sh\n/usr/bin/head -c 50000 /dev/zero\n");
    chmod($ffprobe, 0755);
    chmod($ffmpeg, 0755);
    $originalPath = getenv('PATH');
    ChatomConfig::set('chatom-voice-message.waveform.max_seconds', 1);

    try {
        putenv('PATH='.$directory.':'.$originalPath);
        $file = UploadedFile::fake()->create('note.ogg', 1, 'audio/ogg');
        $meta = (app(FfprobeAttachmentProbe::class))->enrich($file, AttachmentType::Voice, []);

        expect($meta['duration_ms'])->toBe(1000)
            ->and($meta)->not->toHaveKey('waveform_peaks');
    } finally {
        putenv($originalPath === false ? 'PATH' : 'PATH='.$originalPath);
        @unlink($ffprobe);
        @unlink($ffmpeg);
        @rmdir($directory);
    }
});
