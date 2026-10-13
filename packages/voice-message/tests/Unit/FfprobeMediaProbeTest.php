<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\VoiceMessage\Exceptions\MediaProbeUnavailableException;
use Chatom\VoiceMessage\Internal\Probes\FfprobeMediaProbe;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Direct unit coverage of the REAL FfprobeMediaProbe, WITHOUT
 * depending on a canned duration:
 *
 *   - a non-Voice type is a pure passthrough (returns $meta unchanged, never shells out);
 *   - a Voice file the real ffprobe cannot parse → MediaProbeUnavailableException
 *     (config-honesty: the probe NEVER fabricates a duration);
 *   - a Voice file when the ffprobe binary is unreachable on PATH → the same
 *     exception via the binary-missing branch.
 *
 * Guard cases use a marker binary; duration, corruption and bounded waveform
 * cases use the committed media fixtures and real binaries when available.
 */

// ===========================================================================
// 1. non-Voice type → pure passthrough, no shell-out
// ===========================================================================

function voiceProbeFile(string $name = 'valid.ogg'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'chatom-voice-');
    copy(dirname(__DIR__).'/Fixtures/media/'.$name, $path);
    test()->beforeApplicationDestroyed(static fn () => unlink($path));

    return new UploadedFile($path, $name, 'audio/ogg', null, true);
}

it('passes non-Voice types through untouched without probing', function (MediaKind $type): void {
    $probe = app(FfprobeMediaProbe::class);

    $meta = ['width' => 640, 'height' => 480];

    // A .txt temp file (never a valid media stream): were the probe to shell out on a
    // non-Voice type it would fail — a clean passthrough proves it does not.
    $file = UploadedFile::fake()->create('doc.txt', 1, 'text/plain');

    expect($probe->probe(file: $file, kind: $type, current: new MediaProbeResult($meta))->facts)->toBe($meta);
})->with([
    'image' => [MediaKind::Image],
    'video' => [MediaKind::Video],
    'document' => [MediaKind::Document],
]);

it('returns the meta array by identity for a non-Voice type (empty meta)', function (): void {
    $probe = app(FfprobeMediaProbe::class);

    $file = UploadedFile::fake()->image('p.jpg');

    expect($probe->probe(file: $file, kind: MediaKind::Image, current: new MediaProbeResult)->facts)->toBe([]);
});

it('rejects unsafe inputs before discovering or executing a binary', function (string $case, string $code): void {
    $file = voiceProbeFile();
    $path = $file->getPathname();
    $extra = null;

    if ($case === 'outside') {
        $extra = storage_path('voice-outside-'.bin2hex(random_bytes(4)).'.ogg');
        copy($path, $extra);
        $file = new UploadedFile($extra, 'outside.ogg', 'audio/ogg', null, true);
    } elseif ($case === 'symlink') {
        $extra = $path.'-link';
        symlink($path, $extra);
        $file = new UploadedFile($extra, 'link.ogg', 'audio/ogg', null, true);
    } elseif ($case === 'mime') {
        $file = voiceProbeFile('wrong-container.ogg');
    } elseif ($case === 'size') {
        ChatomConfig::set('chatom-voice-message.probe.max_bytes', 1);
    }
    $directory = sys_get_temp_dir().'/chatom-probe-guard-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $marker = $directory.'/called';
    foreach (['ffprobe', 'ffmpeg'] as $name) {
        file_put_contents($directory.'/'.$name, "#!/bin/sh\nprintf called > ".escapeshellarg($marker)."\n");
        chmod($directory.'/'.$name, 0755);
    }
    $old = getenv('PATH');

    try {
        putenv('PATH='.$directory);
        expect(fn () => app(FfprobeMediaProbe::class)->probe($file, MediaKind::Voice, new MediaProbeResult))
            ->toThrow(MediaProbeUnavailableException::class, $code);
        expect(file_exists($marker))->toBeFalse();
    } finally {
        putenv($old === false ? 'PATH' : 'PATH='.$old);

        if ($extra !== null) {
            unlink($extra);
        }
        (new Filesystem)->deleteDirectory($directory);
    }
})->with([
    ['outside', 'probe_path_outside_temp'], ['symlink', 'probe_not_regular_file'],
    ['mime', 'probe_mime_mismatch'], ['size', 'probe_input_too_large'],
]);

it('measures real audio and bounds a forged two-hour silence duration', function (string $fixture): void {
    $file = voiceProbeFile($fixture);
    $meta = app(FfprobeMediaProbe::class)->probe($file, MediaKind::Voice, new MediaProbeResult)->facts;
    expect($meta['duration_ms'])->toBeGreaterThan(0)
        ->and(count($meta['waveform_peaks'] ?? []))->toBeLessThanOrEqual(64);

    if ($fixture === 'long-silence.ogg') {
        expect($meta['duration_ms'])->toBeGreaterThanOrEqual(7200000);
    }
})->with(['valid.ogg', 'long-silence.ogg'])->skip(
    (new ExecutableFinder)->find('ffprobe') === null,
    'ffprobe is required to measure the committed media fixtures.',
);

it('removes the input path from a bounded process failure reason', function (): void {
    $file = voiceProbeFile('truncated.ogg');

    try {
        app(FfprobeMediaProbe::class)->probe($file, MediaKind::Voice, new MediaProbeResult);
        test()->fail('Corrupt audio unexpectedly passed the probe.');
    } catch (MediaProbeUnavailableException $exception) {
        expect($exception->getMessage())->not->toContain($file->getRealPath());
    }
})->skip((new ExecutableFinder)->find('ffprobe') === null, 'ffprobe is required for the corrupt-container branch.');

// ===========================================================================
// 2. Voice type the real ffprobe cannot parse → throws (never fabricates)
// ===========================================================================

it('throws MediaProbeUnavailableException when ffprobe fails on an unparsable Voice file', function (): void {
    $probe = app(FfprobeMediaProbe::class);

    // A fake "audio" file carries no real audio stream, so the real ffprobe exits
    // non-zero (or reports no duration) — either way an honest failure, never a
    // fabricated duration.
    $file = voiceProbeFile('truncated.ogg');

    expect(fn () => $probe->probe(file: $file, kind: MediaKind::Voice, current: new MediaProbeResult))
        ->toThrow(MediaProbeUnavailableException::class);
})->skip(
    (new ExecutableFinder)->find('ffprobe') === null,
    'ffprobe binary not available — the probe-fails branch needs the real binary present.',
);

// ===========================================================================
// 3. Voice type with the ffprobe binary unreachable on PATH → throws
// ===========================================================================

it('throws MediaProbeUnavailableException when the ffprobe binary is not on PATH', function (): void {
    $probe = app(FfprobeMediaProbe::class);

    $file = voiceProbeFile();

    // Blank the PATH so Symfony's ExecutableFinder cannot locate ffprobe, driving the
    // binary-missing branch deterministically regardless of the host. Restored after.
    $originalPath = getenv('PATH');

    try {
        putenv('PATH=');

        expect(fn () => $probe->probe(file: $file, kind: MediaKind::Voice, current: new MediaProbeResult))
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
        $file = voiceProbeFile();

        expect(fn () => (app(FfprobeMediaProbe::class))->probe($file, MediaKind::Voice, new MediaProbeResult))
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
        $file = voiceProbeFile();

        expect(fn () => (app(FfprobeMediaProbe::class))->probe($file, MediaKind::Voice, new MediaProbeResult))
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
        $file = voiceProbeFile();
        $meta = (app(FfprobeMediaProbe::class))->probe($file, MediaKind::Voice, new MediaProbeResult)->facts;

        expect($meta['duration_ms'])->toBe(1000)
            ->and($meta)->not->toHaveKey('waveform_peaks');
    } finally {
        putenv($originalPath === false ? 'PATH' : 'PATH='.$originalPath);
        @unlink($ffprobe);
        @unlink($ffmpeg);
        @rmdir($directory);
    }
});
