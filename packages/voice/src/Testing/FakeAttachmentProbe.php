<?php

declare(strict_types=1);

namespace Chatom\Voice\Testing;

use Chatom\Contracts\Attachments\AttachmentProbe;
use Chatom\Enums\Attachments\AttachmentType;
use Illuminate\Http\UploadedFile;

/**
 * Deterministic stand-in for {@see FfprobeAttachmentProbe} so the suite exercises
 * the voice slice WITHOUT an ffprobe binary. The test harness binds this over the
 * core AttachmentProbe: for a Voice upload it returns a fixed `duration_ms`
 * (18342), for any other type it passes the metadata through untouched — matching
 * the real probe's contract exactly, only with a canned measurement.
 *
 * Lives in src/ (not tests/) on purpose: the root test harness must be able to
 * bind it without depending on the package's own dev autoload.
 */
final class FakeAttachmentProbe implements AttachmentProbe
{
    /**
     * The canned duration a faked Voice probe reports, in milliseconds.
     */
    public const DURATION_MS = 18342;

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function enrich(UploadedFile $file, AttachmentType $type, array $meta): array
    {
        if ($type !== AttachmentType::Voice) {
            return $meta;
        }

        return [...$meta, 'duration_ms' => self::DURATION_MS];
    }
}
