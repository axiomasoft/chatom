<?php

declare(strict_types=1);

namespace Chatom\Attachments\Enums;

use Chatom\Attributes\Spi;

/**
 * Media kind of an attachment. The file itself is stored via StorageDriver;
 * only metadata (including this type) is persisted.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
enum AttachmentType: string
{
    case Image = 'image';
    case Document = 'document';
    case Voice = 'voice';
    case Video = 'video';
}
