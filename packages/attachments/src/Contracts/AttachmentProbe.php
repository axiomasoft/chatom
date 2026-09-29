<?php

declare(strict_types=1);

namespace Chatom\Attachments\Contracts;

use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Attributes\Spi;
use Illuminate\Http\UploadedFile;

/**
 * Server-authoritative enrichment seam for an upload's metadata. Some attachment
 * kinds carry facts the client must never be trusted for — a voice message's
 * duration above all. Rather than trust a client-supplied value, the upload path
 * runs the raw file past a probe that MAY augment the metadata array (e.g. an
 * ffprobe-derived `duration_ms` for an audio file).
 *
 * The default core binding is {@see NullAttachmentProbe}, an identity pass-through
 * that returns the metadata unchanged — so core behaviour is byte-identical unless
 * a companion package (e.g. axiomasoft/chatom-voice-message) binds a real probe over it. Never
 * fabricate a value: an implementation that cannot probe honestly must throw, not
 * invent a number.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface AttachmentProbe
{
    /**
     * Return the (possibly augmented) metadata for an uploaded file of the given
     * type. Implementations must leave $meta untouched for types they do not
     * handle, and must never guess a value they cannot measure.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function enrich(UploadedFile $file, AttachmentType $type, array $meta): array;
}
