<?php

declare(strict_types=1);

namespace Chatom\Voice\Probes;

use Chatom\Contracts\Attachments\AttachmentProbe;
use Chatom\Enums\Attachments\AttachmentType;
use Chatom\Voice\Exceptions\MediaProbeUnavailableException;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Server-authoritative duration probe for voice attachments (chatom/voice). It
 * shells out to `ffprobe` on the raw uploaded file and augments the metadata with
 * a measured `duration_ms` (plus the detected codec and mime), so the renderer can
 * show a bubble length the client could never have faked.
 *
 * Only AttachmentType::Voice is handled; any other type passes through untouched
 * (the probe is bound app-wide, so it must be inert for images/videos/documents).
 * Config-honesty: if ffprobe is absent or fails on a Voice file it THROWS a
 * MediaProbeUnavailableException — it never fabricates a duration.
 */
final class FfprobeAttachmentProbe implements AttachmentProbe
{
    /**
     * How long ffprobe may run on one file before it is considered failed.
     */
    private const TIMEOUT_SECONDS = 15.0;

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function enrich(UploadedFile $file, AttachmentType $type, array $meta): array
    {
        if ($type !== AttachmentType::Voice) {
            return $meta;
        }

        $probed = $this->probe(path: (string) $file->getRealPath());

        return [...$meta, ...$probed];
    }

    /**
     * Run ffprobe against the file and return the measured facts, or throw when the
     * binary is missing or the probe fails / yields no usable duration.
     *
     * @return array<string, mixed>
     */
    private function probe(string $path): array
    {
        $binary = (new ExecutableFinder)->find('ffprobe');

        if ($binary === null) {
            throw MediaProbeUnavailableException::binaryMissing();
        }

        $process = new Process([
            $binary,
            '-v', 'error',
            '-show_entries', 'format=duration:stream=codec_name',
            '-of', 'json',
            $path,
        ]);
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ExceptionInterface $exception) {
            throw MediaProbeUnavailableException::probeFailed(reason: $exception->getMessage());
        }

        if (! $process->isSuccessful()) {
            throw MediaProbeUnavailableException::probeFailed(
                reason: trim($process->getErrorOutput()) ?: 'non-zero exit',
            );
        }

        return $this->parse(output: $process->getOutput());
    }

    /**
     * Parse ffprobe's JSON into the metadata shape. A missing/non-numeric duration
     * is a probe failure — we do not guess.
     *
     * @return array<string, mixed>
     */
    private function parse(string $output): array
    {
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($output, associative: true);

        $format = is_array($decoded) && is_array($decoded['format'] ?? null) ? $decoded['format'] : [];
        $duration = $format['duration'] ?? null;

        if (! is_numeric($duration)) {
            throw MediaProbeUnavailableException::probeFailed(reason: 'no duration in ffprobe output');
        }

        $meta = ['duration_ms' => (int) round((float) $duration * 1000)];

        $codec = $this->firstCodec(decoded: is_array($decoded) ? $decoded : []);

        if ($codec !== null) {
            $meta['codec'] = $codec;
        }

        return $meta;
    }

    /**
     * The codec name of the first stream, when ffprobe reported one.
     *
     * @param  array<string, mixed>  $decoded
     */
    private function firstCodec(array $decoded): ?string
    {
        $streams = is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [];
        $first = is_array($streams[0] ?? null) ? $streams[0] : [];
        $codec = $first['codec_name'] ?? null;

        return is_string($codec) && $codec !== '' ? $codec : null;
    }
}
