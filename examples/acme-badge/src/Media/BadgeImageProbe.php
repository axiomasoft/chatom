<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Media;

use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Illuminate\Http\UploadedFile;

/** Measures uploaded badge images; a file it cannot measure is rejected, never guessed. */
final readonly class BadgeImageProbe implements MediaProbe
{
    public function probe(UploadedFile $upload, MediaKind $mediaKind, MediaProbeResult $sofar): MediaProbeResult
    {
        $size = @getimagesize($upload->getRealPath() ?: '');

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw BadgeImageRejected::unreadable($mediaKind);
        }

        return $sofar->with('width', $size[0])->with('height', $size[1])->with('acme_probe', 'badge-image');
    }
}
