<?php

declare(strict_types=1);

namespace Chatom\Enums\Attachments;

/**
 * Media kind of an attachment. The file itself is stored via StorageDriver;
 * only metadata (including this type) is persisted.
 */
enum AttachmentType: string
{
    case Image = 'image';
    case Document = 'document';
    case Voice = 'voice';
    case Video = 'video';
}
