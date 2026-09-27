<?php

declare(strict_types=1);

namespace Chatom\Enums\Messages;

/**
 * The kind (genus) of a message — its role in the conversation, not its media.
 *
 * Media classification (image/video/voice/document) lives on companion metadata; a single message may carry several media values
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
