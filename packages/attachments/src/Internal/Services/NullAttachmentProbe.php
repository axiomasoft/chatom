<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Services;

use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Attachments\Enums\AttachmentType;
use Illuminate\Http\UploadedFile;

/**
 * Identity default for the {@see AttachmentProbe} seam: it enriches nothing and
 * returns the metadata untouched. Core binds this so the upload path stays
 * byte-identical out of the box — no probe binary is required, no value is
 * fabricated (config-honesty). A companion package that can measure real facts
 * (e.g. axiomasoft/chatom-voice-message's ffprobe duration) binds its own probe over this default.
 */
final class NullAttachmentProbe implements AttachmentProbe
{
    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function enrich(UploadedFile $file, AttachmentType $type, array $meta): array
    {
        return $meta;
    }
}
