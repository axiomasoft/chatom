<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Media;

use Chatom\Storage\Enums\MediaKind;
use RuntimeException;

/** The owner exception of BadgeImageProbe: the upload is not a measurable image. */
final class BadgeImageRejected extends RuntimeException
{
    public static function unreadable(MediaKind $kind): self
    {
        return new self("acme.badge-media: the {$kind->value} upload is not a readable image.");
    }
}
