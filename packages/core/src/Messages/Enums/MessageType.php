<?php

declare(strict_types=1);

namespace Chatom\Messages\Enums;

/**
 * The kind (genus) of a message — its role in the conversation, not its media.
 *
 * Media classification (image/video/voice/document) lives on Attachment via
 * AttachmentType; a single message may carry several attachments of any media
 * type regardless of its MessageType.
 */
enum MessageType: string
{
    case Regular = 'regular';
    case System = 'system';
    case Ephemeral = 'ephemeral';
    case Error = 'error';
    case Deleted = 'deleted';
}
